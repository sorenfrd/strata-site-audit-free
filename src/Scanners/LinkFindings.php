<?php
/**
 * Findings from crawl results and redirect rules.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Redirect\RedirectSources;
use Strata\Analysis\HttpProbe;
use Strata\Analysis\LinkPlaces;
use Strata\Analysis\UrlNormalizer;
use Strata\Domain\Finding;
use Strata\Domain\Redirect;
use Strata\Domain\ScanContext;

/**
 * Turns link rows and redirect rules into findings.
 */
class LinkFindings {
	const SCANNER         = 'links';
	const ASSET_ELEMENTS  = array( 'img', 'script', 'link', 'iframe', 'style', 'video', 'audio' );
	const MAX_RULE_PROBES = 200;
	const MAX_FOUND_ON    = 50;

	/**
	 * A builder setting (its path, such as `image` or `background_overlay_image`) that holds media: the URL is a
	 * file the page loads, not a page it links to. A setting with "link" or "href" in its name is a link.
	 */
	const MEDIA_SETTING = '/image|img|photo|poster|logo|icon|svg|video|audio|hosted_url|external_url|gallery|carousel|background|media|file|lottie/i';

	/** @var RedirectSources */
	private $sources;
	/** @var HttpProbe */
	private $probe;
	/** @var FoundOn */
	private $found_on;

	/**
	 * Template post ids the builder scan found unused, read once per run.
	 *
	 * @var array<int,bool>|null
	 */
	private $unused_templates = null;

	/**
	 * @param RedirectSources $sources Redirect sources.
	 * @param HttpProbe       $probe   Probe.
	 */
	public function __construct( RedirectSources $sources, HttpProbe $probe ) {
		$this->sources  = $sources;
		$this->probe    = $probe;
		$this->found_on = new FoundOn();
	}

	/**
	 * Generates the link and redirect findings for the scan, from the link rows after $after_id. Stops at the
	 * context deadline and returns the id of the last row it handled, so the next call resumes after it. It
	 * handles at least one row (or, in the second phase, one rule) while ScanContext::must_progress() is true.
	 *
	 * The cursor has two phases in the one integer the runner keeps. From 0 up it is the id of the last link
	 * row handled. Once all rows are done the redirect rules are checked, one request each, and the cursor is
	 * then -(n + 1) for n rules checked so far, so -1 is the start of the rules. The rules checked are always
	 * the same list (the enabled rules that are not patterns, at most MAX_RULE_PROBES), read afresh by each call.
	 * The findings about the rules together (a rule never reached, a rule listed twice) come with the call that
	 * finishes, and then it returns null. A call run again from the same cursor reports the same findings, which
	 * the findings table keeps once.
	 *
	 * @param ScanContext $ctx      Context.
	 * @param int         $after_id Cursor of an earlier call; 0 to start.
	 * @return int|null Cursor to resume from, or null when finished.
	 */
	/**
	 * Says once when the crawl stopped at its page limit with addresses of the site still not asked for. Before
	 * this a crawl that hit its limit said nothing, and what it had not read looked like it was fine.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function limit_note( ScanContext $ctx ): void {
		$limit = $ctx->features()->crawl_limit( (int) $ctx->settings()->get( 'crawl_limit' ) );
		$left  = (int) $ctx->links()->query(
			$ctx->scan_id(),
			array(
				'status_class' => 'unchecked',
				'internal'     => true,
			),
			1,
			1
		)['total'];
		if ( $left <= 0 || $ctx->links()->count_internal_probed( $ctx->scan_id() ) < $limit ) {
			return;
		}
		$ctx->report(
			new Finding(
				self::SCANNER,
				'crawl-limit-reached',
				'info',
				/* translators: %s: number of pages, such as 500. */
				sprintf( __( 'The crawl stopped at its limit of %s pages', 'strata-site-audit' ), number_format_i18n( $limit ) ),
				array(
					'key'         => 'crawl-limit',
					'limit'       => $limit,
					'not_checked' => $left,
				)
			)
		);
	}

	public function generate( ScanContext $ctx, int $after_id = 0 ): ?int {
		// Read again for each call: one instance may serve several scans.
		$this->unused_templates = null;

		$redirects = array_values(
			array_filter(
				$this->sources->redirects(),
				static function ( Redirect $r ) {
					return $r->enabled;
				}
			)
		);
		$https     = 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		$handled = 0;
		if ( $after_id < 0 ) {
			return $this->rule_step( $ctx, $redirects, -$after_id - 1, 0 );
		}
		if ( 0 === $after_id ) {
			$this->limit_note( $ctx );
		}
		foreach ( $ctx->links()->all( $ctx->scan_id(), $after_id ) as $row ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx, $handled ) ) {
				return $after_id;
			}
			$after_id = (int) $row['id'];
			++$handled;
			$this->broken( $ctx, $row );
			$this->redirects_of( $ctx, $row, $redirects );
			if ( $https && 0 === strpos( (string) $row['url'], 'http://' ) ) {
				$host     = (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST );
				$is_asset = false; // Loaded by the page (an image, a script, a builder background), not only linked to.
				foreach ( (array) $row['found_on'] as $place ) {
					$is_asset = $is_asset || self::asset_place( (array) $place );
				}
				$same_host = $host === $home_host;
				if ( $same_host || $is_asset ) {
					$ctx->report(
						new Finding(
							self::SCANNER,
							'http-link-on-https',
							'notice',
							/* translators: %s: URL. */
							sprintf( __( 'Insecure http:// reference on an https site: %s', 'strata-site-audit' ), $row['url'] ),
							array(
								'key'        => self::stable_key( (string) $row['url'] ),
								'url'        => (string) $row['url'],
								'found_on'   => array_slice( $row['found_on'], 0, self::MAX_FOUND_ON ),
								// Seen in a crawled page's HTML, or only in stored builder data.
								'confidence' => self::crawled( (array) $row['found_on'] ) ? \Strata\Analysis\Confidence::CONFIRMED : \Strata\Analysis\Confidence::STORED,
							),
							null,
							null,
							$this->found_on->reach( $row['found_on'] )
						)
					);
				}
			}
		}
		return $this->rule_step( $ctx, $redirects, 0, $handled );
	}

	/**
	 * Whether the batch deadline has passed.
	 *
	 * @param ScanContext $ctx     Context.
	 * @param int         $handled Rows handled so far in this call.
	 */
	protected function out_of_time( ScanContext $ctx, int $handled ): bool {
		unset( $handled );
		$deadline = $ctx->deadline();
		return null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * Whether any found-on entry came from a crawled page's HTML rather than from stored builder data.
	 *
	 * @param array<int,mixed> $places Found-on entries.
	 */
	public static function crawled( array $places ): bool {
		foreach ( $places as $place ) {
			$place = (array) $place;
			if ( 'builder' !== ( $place['attr'] ?? '' ) && false === strpos( (string) ( $place['element'] ?? '' ), ':' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The identity of an http:// reference across scans: its address without the cache-busting `ver` and `v`
	 * query parameters WordPress and Elementor stamp on stylesheets and scripts (a cache clear changes the
	 * stamp, not the file). Any other query stays, since it can name another page (/?p=123).
	 *
	 * @param string $url The address as referenced.
	 */
	public static function stable_key( string $url ): string {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$name = strtolower( (string) strtok( $pair, '=' ) );
			if ( '' !== $pair && 'ver' !== $name && 'v' !== $name ) {
				$pairs[] = $pair;
			}
		}
		$cut = (string) substr( $url, 0, (int) strpos( $url, '?' ) );
		$end = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
		return $cut . ( array() === $pairs ? '' : '?' . implode( '&', $pairs ) ) . ( '' === $end ? '' : '#' . $end );
	}

	/**
	 * Whether a found-on entry loads the URL as a file: an img, script, stylesheet, frame or CSS reference in
	 * HTML, or a builder media setting (an image widget's image, a background image, a hosted video).
	 *
	 * @param array<string,mixed> $place Found-on entry.
	 */
	public static function asset_place( array $place ): bool {
		$element = (string) ( $place['element'] ?? '' );
		if ( in_array( $element, self::ASSET_ELEMENTS, true ) ) {
			return true;
		}
		if ( 'builder' !== ( $place['attr'] ?? '' ) && false === strpos( $element, ':' ) ) {
			return false;
		}
		$setting = (string) ( $place['context'] ?? '' );
		if ( '' === $setting || preg_match( '/link|href/i', $setting ) ) {
			return false;
		}
		return 1 === preg_match( self::MEDIA_SETTING, $setting );
	}

	/**
	 * Whether a broken URL is a missing file rather than a missing page: its address names a file (an image,
	 * a PDF, a script), or every place it was found loads it as a file.
	 *
	 * @param string                         $url   URL.
	 * @param array<int,array<string,mixed>> $found Found-on entries.
	 */
	public static function is_file( string $url, array $found ): bool {
		if ( UrlNormalizer::is_file_url( $url ) ) {
			return true;
		}
		foreach ( $found as $f ) {
			if ( ! self::asset_place( (array) $f ) ) {
				return false;
			}
		}
		return array() !== $found;
	}

	/**
	 * What Strata saw when it checked a URL in this scan, such as "HEAD 405 → GET 404", or null when it kept no
	 * record (a scan from an older build).
	 *
	 * @param ScanContext $ctx Context.
	 * @param string      $url URL.
	 */
	private function checked( ScanContext $ctx, string $url ): ?string {
		$record = $ctx->assets()->find( $ctx->scan_id(), LinksScanner::CHECK_KIND, $url );
		$seen   = null === $record ? '' : (string) ( $record->meta['checked'] ?? '' );
		return '' === $seen ? null : $seen;
	}

	/**
	 * Broken link or asset. Only an HTTP answer that says the URL is missing or failing counts: a busy answer
	 * (429, 502, 503, 504) or no answer at all (a timeout, a refused connection) says nothing about whether it
	 * exists, so the URL is reported as unchecked instead.
	 *
	 * @param ScanContext         $ctx Context.
	 * @param array<string,mixed> $row Link row.
	 */
	private function broken( ScanContext $ctx, array $row ): void {
		if ( ! $row['internal'] || null === $row['status'] || ( 0 !== $row['status'] && $row['status'] < 400 ) || 'Redirect loop' === $row['error'] ) {
			return;
		}
		// 401 and 403 mean the page exists but is protected, or a firewall turned Strata away: not missing.
		if ( 0 === (int) $row['status'] || HttpProbe::busy( (int) $row['status'] ) || in_array( (int) $row['status'], array( 401, 403 ), true ) ) {
			$this->unchecked( $ctx, $row );
			return;
		}
		$found    = $this->found_on->with_post_ids( $row['found_on'] );
		$page     = ! self::is_file( (string) $row['url'], $found );
		$has_post = array() !== array_filter( array_column( $found, 'post_id' ) );
		$status   = (int) $row['status'];
		$label    = (string) $status;
		$evidence = array(
			'key'      => (string) $row['url'],
			'url'      => (string) $row['url'],
			'status'   => $status,
			'error'    => $row['error'],
			'found_on' => array_slice( $found, 0, self::MAX_FOUND_ON ),
		);
		$checked  = $this->checked( $ctx, (string) $row['url'] );
		if ( null !== $checked ) {
			$evidence['checked'] = $checked;
		}
		if ( $this->found_on->more( $found, (int) ( $row['found_count'] ?? 0 ) ) ) {
			$evidence['more_places'] = true;
		}
		// Found only where no visitor goes (a draft, a private page, a template nothing uses): worth fixing
		// before it goes live, not a broken page today.
		$hidden = $this->only_unpublished( $ctx, $found );
		if ( $hidden ) {
			$evidence['unpublished_only'] = true;
		}
		$where = $hidden ? ' ' . __( '(only in a draft, a private page or an unpublished template)', 'strata-site-audit' ) : '';
		$ctx->report(
			new Finding(
				self::SCANNER,
				$page ? 'broken-internal-link' : 'broken-asset',
				$page && ! $hidden ? 'critical' : 'warning',
				( $page
					? ( array() !== (array) $row['hops']
						/* translators: 1: URL path, 2: status. */
						? sprintf( __( 'Link to %1$s redirects to a missing page (%2$s)', 'strata-site-audit' ), $this->path( (string) $row['url'] ), $label )
						/* translators: 1: URL path, 2: status. */
						: sprintf( __( 'Broken link to %1$s (%2$s)', 'strata-site-audit' ), $this->path( (string) $row['url'] ), $label ) )
					/* translators: 1: URL path, 2: status. */
					: sprintf( __( 'Missing file %1$s (%2$s)', 'strata-site-audit' ), $this->path( (string) $row['url'] ), $label ) ) . $where,
				$evidence,
				null,
				$this->fix_type( $page, $has_post, (string) $row['url'] ),
				$this->found_on->reach( $found, (int) ( $row['found_count'] ?? 0 ) )
			)
		);
	}

	/**
	 * The fix a broken link is offered. Replace link needs a post to look in and an address Strata can search for
	 * (LinkPlaces::searchable()): an address it cannot search for gets no fix, because the fix would refuse it.
	 *
	 * @param bool   $page     Whether the URL is a page, not a file.
	 * @param bool   $has_post Whether the link was found in a post.
	 * @param string $url      The broken address.
	 */
	private function fix_type( bool $page, bool $has_post, string $url ): ?string {
		if ( ! $page ) {
			return null;
		}
		if ( ! $has_post ) {
			return 'create-redirect';
		}
		return LinkPlaces::searchable( $url ) ? 'replace-link' : null;
	}

	/**
	 * Whether every place a URL was found is a post no visitor sees: not published (a draft, pending, scheduled,
	 * private or trashed post) or a template the builder scan found unused. A place without a post (a page the
	 * crawl loaded) is live.
	 *
	 * @param ScanContext                    $ctx   Context.
	 * @param array<int,array<string,mixed>> $found Found-on entries with post ids.
	 */
	private function only_unpublished( ScanContext $ctx, array $found ): bool {
		if ( array() === $found ) {
			return false;
		}
		foreach ( $found as $f ) {
			$id = (int) ( $f['post_id'] ?? 0 );
			if ( $id <= 0 ) {
				return false;
			}
			$status = get_post_status( $id );
			if ( 'publish' === $status && ! isset( $this->unused_templates( $ctx )[ $id ] ) ) {
				return false;
			}
			if ( false === $status ) {
				return false; // Gone: Strata cannot say where it was.
			}
		}
		return true;
	}

	/**
	 * Template ids with an unused-template finding in the builder scan this scan reads.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array<int,bool>
	 */
	private function unused_templates( ScanContext $ctx ): array {
		if ( null === $this->unused_templates ) {
			$this->unused_templates = array();
			$found                  = $ctx->findings()->query(
				array(
					'scan_id' => $ctx->scan_for( 'builder-inventory' ),
					'rule'    => 'unused-template',
				),
				1,
				5000
			)['items'];
			foreach ( $found as $f ) {
				$this->unused_templates[ (int) ( $f->evidence['template_id'] ?? 0 ) ] = true;
			}
		}
		return $this->unused_templates;
	}

	/**
	 * A URL the host kept refusing as busy, never answered, or refused with 401 or 403 (protected, or a firewall),
	 * so neither it nor, for a page, the links on it were checked.
	 *
	 * @param ScanContext         $ctx Context.
	 * @param array<string,mixed> $row Link row.
	 */
	private function unchecked( ScanContext $ctx, array $row ): void {
		$found    = $this->found_on->with_post_ids( $row['found_on'] );
		$status   = (int) $row['status'];
		$evidence = array(
			'key'      => (string) $row['url'],
			'url'      => (string) $row['url'],
			'status'   => $status,
			'found_on' => array_slice( $found, 0, self::MAX_FOUND_ON ),
		);
		if ( 0 === $status && null !== $row['error'] && '' !== (string) $row['error'] ) {
			$evidence['error'] = (string) $row['error'];
		}
		$checked = $this->checked( $ctx, (string) $row['url'] );
		if ( null !== $checked ) {
			$evidence['checked'] = $checked;
		}
		$ctx->report(
			new Finding(
				self::SCANNER,
				'link-unchecked',
				'warning',
				0 === $status
					/* translators: %s: URL path. */
					? sprintf( __( 'Could not check %s: the server did not answer', 'strata-site-audit' ), $this->path( (string) $row['url'] ) )
					: ( in_array( $status, array( 401, 403 ), true )
					/* translators: 1: URL path, 2: status. */
					? sprintf( __( 'Could not check %1$s: access denied (%2$s)', 'strata-site-audit' ), $this->path( (string) $row['url'] ), (string) $status )
					/* translators: 1: URL path, 2: status. */
					: sprintf( __( 'Could not check %1$s: the server kept saying it was busy (%2$s)', 'strata-site-audit' ), $this->path( (string) $row['url'] ), (string) $status ) ),
				$evidence,
				null,
				null,
				$this->found_on->reach( $found, (int) ( $row['found_count'] ?? 0 ) )
			)
		);
	}

	/**
	 * Chains and loops seen while crawling.
	 *
	 * @param ScanContext         $ctx       Context.
	 * @param array<string,mixed> $row       Link row.
	 * @param Redirect[]          $redirects Rules.
	 */
	private function redirects_of( ScanContext $ctx, array $row, array $redirects ): void {
		if ( ! $row['internal'] ) {
			return;
		}
		$hops = (array) $row['hops'];
		if ( 'Redirect loop' === $row['error'] ) {
			$ctx->report(
				new Finding(
					self::SCANNER,
					'redirect-loop',
					'critical',
					/* translators: %s: URL path. */
					sprintf( __( 'Redirect loop at %s', 'strata-site-audit' ), $this->path( (string) $row['url'] ) ),
					array(
						'key'      => (string) $row['url'],
						'url'      => (string) $row['url'],
						'hops'     => $hops,
						'found_on' => array_slice( $row['found_on'], 0, self::MAX_FOUND_ON ),
					),
					null,
					null,
					$this->found_on->reach( $row['found_on'] )
				)
			);
			return;
		}
		if ( count( $hops ) < 2 ) {
			return;
		}
		$rule     = $this->rule_for( (string) $hops[0]['url'], $redirects );
		$writable = null !== $rule && null !== $this->sources->get( $rule->source ) && $this->sources->get( $rule->source )->writable();
		$ctx->report(
			new Finding(
				self::SCANNER,
				'redirect-chain',
				'notice',
				/* translators: 1: URL path, 2: number of hops. */
				sprintf( __( '%1$s redirects %2$d times before it arrives', 'strata-site-audit' ), $this->path( (string) $row['url'] ), count( $hops ) ),
				array(
					'key'       => (string) $row['url'],
					'url'       => (string) $row['url'],
					'hops'      => $hops,
					'final_url' => (string) $row['final_url'],
					'rule'      => null === $rule ? null : array(
						'source'    => $rule->source,
						'native_id' => $rule->native_id,
					),
					'found_on'  => array_slice( $row['found_on'], 0, self::MAX_FOUND_ON ),
				),
				null,
				// Not for a link with a query string: where the redirects pass the query on, the address the
				// crawl ended on carries it, and it would be written into the rule for every visitor.
				$writable && ! $rule->regex && '' === (string) wp_parse_url( (string) $hops[0]['url'], PHP_URL_QUERY ) ? 'collapse-chain' : null,
				$this->found_on->reach( $row['found_on'] )
			)
		);
	}

	/**
	 * Checks the redirect rules from the n-th one, until the batch deadline. Each check is a paced request (see
	 * HttpProbe::probe_batch()). Returns the cursor of the next rule, or null once every rule is checked and the
	 * findings about the rules together are reported.
	 *
	 * @param ScanContext $ctx       Context.
	 * @param Redirect[]  $redirects Enabled rules.
	 * @param int         $done      Rules already checked by earlier calls.
	 * @param int         $handled   Units of work this call has done so far (link rows).
	 * @return int|null
	 */
	private function rule_step( ScanContext $ctx, array $redirects, int $done, int $handled ): ?int {
		$probed = array_slice(
			array_values(
				array_filter(
					$redirects,
					static function ( Redirect $r ) {
						return ! $r->regex;
					}
				)
			),
			0,
			self::MAX_RULE_PROBES
		);
		$total  = count( $probed );
		for ( $i = $done; $i < $total; $i++ ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx, $handled ) ) {
				return -( $i + 1 );
			}
			$url = preg_match( '#^https?://#i', $probed[ $i ]->from ) ? $probed[ $i ]->from : home_url( $probed[ $i ]->from );
			$res = $this->probe->probe_batch( array( $url => true ), $ctx->deadline(), 0 === $handled && $ctx->must_progress() );
			if ( ! isset( $res[ $url ] ) ) {
				return -( $i + 1 ); // The probe would have started past the deadline.
			}
			++$handled;
			$this->check_rule( $ctx, $probed[ $i ], $res[ $url ] );
		}
		$this->rule_groups( $ctx, $redirects );
		return null;
	}

	/**
	 * Findings from the answer to one rule's address.
	 *
	 * @param ScanContext         $ctx Context.
	 * @param Redirect            $r   Rule.
	 * @param array<string,mixed> $res Probe result for the rule's address.
	 */
	private function check_rule( ScanContext $ctx, Redirect $r, array $res ): void {
		$from     = self::key( $r->from );
		$rule_key = $r->source . ':' . $r->native_id;

		// A page at the address shadows the rule only when the address really serves that page: the redirect
		// plugin (or Strata's own handler) often answers first, and a rule for one query string leaves the
		// plain address alone. So it is reported only when the check above got the page itself back.
		$post_id = '' === (string) wp_parse_url( $r->from, PHP_URL_QUERY ) ? url_to_postid( home_url( $r->from ) ) : 0;
		if ( $post_id > 0 && 200 === (int) $res['status'] && array() === (array) $res['hops'] && 'publish' === get_post_status( $post_id ) && self::key( (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ) ) === $from ) {
			$ctx->report(
				new Finding(
					self::SCANNER,
					'redirect-shadowed',
					'notice',
					/* translators: %s: path. */
					sprintf( __( 'Redirect from %s never runs: the published page at that address is served instead', 'strata-site-audit' ), $r->from ),
					array(
						'key'      => $rule_key,
						'from'     => $r->from,
						'to'       => $r->to,
						'source'   => $r->source,
						'post_id'  => $post_id,
						'edit_url' => $r->edit_url,
					)
				)
			);
		}

		// 401 and 403 are a protected page or a firewall, and 999 is the answer some sites give anything that is
		// no browser: the page may well load for a visitor, so the rule is not called broken.
		if ( ( 0 === $res['status'] || $res['status'] >= 400 ) && ! HttpProbe::transient( $res['status'], $res['error'] ) && ! in_array( (int) $res['status'], array( 401, 403, 999 ), true ) ) {
			if ( array() === $res['hops'] ) {
				return;
			}
			$ctx->report(
				new Finding(
					self::SCANNER,
					'redirect-to-404',
					'critical',
					/* translators: 1: from path, 2: status. */
					sprintf( __( 'Redirect from %1$s ends on a broken page (%2$s)', 'strata-site-audit' ), $r->from, 0 === $res['status'] ? __( 'no response', 'strata-site-audit' ) : (string) $res['status'] ),
					array(
						'key'          => $rule_key,
						'from'         => $r->from,
						'to'           => $r->to,
						'source'       => $r->source,
						'final_url'    => $res['final_url'],
						'final_status' => $res['status'],
						'edit_url'     => $r->edit_url,
					)
				)
			);
		}
	}

	/**
	 * Findings about rules read together: one address with several rules. No request is made for them.
	 *
	 * @param ScanContext $ctx       Context.
	 * @param Redirect[]  $redirects Enabled rules.
	 */
	private function rule_groups( ScanContext $ctx, array $redirects ): void {
		$by_from = array();
		foreach ( $redirects as $r ) {
			if ( $r->regex ) {
				continue;
			}
			$query = (string) wp_parse_url( $r->from, PHP_URL_QUERY );
			// Rules for /shop and /shop?ref=old match different requests: they are not duplicates.
			$from  = self::key( $r->from );
			$group = '' === $query ? $from : $from . '?' . $query;

			$by_from[ $group ][] = $r;
		}

		foreach ( $by_from as $from => $rules ) {
			$sources = array_unique(
				array_map(
					static function ( Redirect $r ) {
						return $r->source;
					},
					$rules
				)
			);
			if ( count( $sources ) < 2 ) {
				if ( count( $rules ) > 1 ) {
					foreach ( array_slice( $rules, 1 ) as $dup ) {
						$ctx->report(
							new Finding(
								self::SCANNER,
								'redirect-shadowed',
								'notice',
								/* translators: %s: path. */
								sprintf( __( 'Redirect from %s never runs because an earlier rule matches first', 'strata-site-audit' ), $dup->from ),
								array(
									'key'        => $dup->source . ':' . $dup->native_id,
									'from'       => $dup->from,
									'to'         => $dup->to,
									'source'     => $dup->source,
									// Read from the stored rules; no request was made for it.
									'confidence' => \Strata\Analysis\Confidence::STORED,
								)
							)
						);
					}
				}
				continue;
			}
			$ctx->report(
				new Finding(
					self::SCANNER,
					'duplicate-redirect',
					'warning',
					/* translators: %s: path. */
					sprintf( __( '%s is redirected by more than one plugin', 'strata-site-audit' ), $rules[0]->from ),
					array(
						'key'   => 'dup:' . $from,
						'from'  => $rules[0]->from,
						'rules' => array_map(
							static function ( Redirect $r ) {
								return array(
									'source'    => $r->source,
									'native_id' => $r->native_id,
									'to'        => $r->to,
									'edit_url'  => $r->edit_url,
								);
							},
							$rules
						),
					)
				)
			);
		}
	}

	/**
	 * Rule whose source matches a URL.
	 *
	 * @param string     $url       URL.
	 * @param Redirect[] $redirects Rules.
	 */
	private function rule_for( string $url, array $redirects ): ?Redirect {
		$path  = self::key( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		foreach ( $redirects as $r ) {
			// A switched-off rule redirects nothing, so it is never the rule behind a hop. A plain rule is for
			// an address with its query string: `/shop/?ref=old` is another rule than `/shop/`.
			if ( $r->enabled && ! $r->regex && self::key( $r->from ) === $path && (string) wp_parse_url( $r->from, PHP_URL_QUERY ) === $query ) {
				return $r;
			}
		}
		foreach ( $redirects as $r ) {
			if ( $r->enabled && $r->regex && '' !== $r->from ) {
				$re = '@' . str_replace( '@', '\@', $r->from ) . '@';
				// Rank Math compares its patterns with the path without its leading slash (old-blog/post).
				$subject = 'rank-math' === $r->source ? ltrim( $path, '/' ) : $path;
				if ( @preg_match( $re, $subject ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- user-supplied patterns may be invalid.
					return $r;
				}
			}
		}
		return null;
	}

	/**
	 * Comparable form of a redirect source path.
	 *
	 * @param string $from Path or URL.
	 */
	private static function key( string $from ): string {
		$path = (string) wp_parse_url( $from, PHP_URL_PATH );
		$path = strtolower( '/' . trim( rawurldecode( $path ), '/' ) );
		return $path;
	}

	/**
	 * Path for titles.
	 *
	 * @param string $url URL.
	 */
	private function path( string $url ): string {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) ) {
			return $url;
		}
		return ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}
}
