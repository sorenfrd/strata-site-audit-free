<?php
/**
 * Page checks: search engine visibility, titles and unlabelled controls on the crawled pages.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\ResumableFinalize;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;
use Strata\Domain\WorkItem;

/**
 * Turns what the link crawl recorded about each page (PageFacts) into grouped findings, and checks whether
 * the whole site asks search engines to stay away. Requests nothing itself: it runs after the crawl, in a
 * resumable finalize whose cursor is phase * STRIDE + position.
 */
class PagesScanner implements Scanner, ResumableFinalize {
	const ID           = 'pages';
	const STRIDE       = 1000000000000;
	const MAX_FINDINGS = 200;
	const CHUNK        = 200;

	const PHASE_PAGES  = 0;
	const PHASE_ISSUES = 1;
	const PHASE_TITLES = 2;
	const PHASE_SITE   = 3;

	/** Rules reported from page_issue assets, in the order phase 1 walks them. */
	const ISSUE_RULES = array( 'page-noindex', 'canonical-other-host', 'title-missing', 'html-lang-missing', 'link-no-text', 'button-no-text', 'field-no-label' );
	/** Most issues read per query in phase 1. */
	const ISSUES_PER_READ = 50;

	/** Host endings of local and hosting staging addresses. */
	const STAGING_SUFFIXES = array( '.local', '.test', '.localhost', '.wpengine.com', '.wpenginepowered.com', '.kinsta.cloud', '.flywheelsites.com', '.pantheonsite.io', '.cloudwaysapps.com' );
	/** Host labels that name a staging copy. */
	const STAGING_WORDS = array( 'staging', 'stage', 'dev', 'test' );

	/**
	 * Scanner id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Modules this one reads from.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return \Strata\Engine\ModuleCatalog::requires( self::ID );
	}

	/**
	 * Nothing to queue: the crawl collects the pages.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array<int,array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		unset( $ctx );
		return array();
	}

	/**
	 * Never called: discover() queues nothing.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
		unset( $item, $ctx );
	}

	/**
	 * Findings, all in one call: the steps run without a deadline. ScanRunner calls finalize_step() instead.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$deadline = $ctx->deadline();
		$ctx->set_deadline( null );
		try {
			$cursor = 0;
			do {
				$cursor = $this->finalize_step( $ctx, $cursor );
			} while ( null !== $cursor );
		} finally {
			$ctx->set_deadline( $deadline );
		}
	}

	/**
	 * One finalize step, until the batch deadline.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor phase * STRIDE + position; 0 to start.
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int {
		$cursor = max( 0, $cursor );
		$phase  = intdiv( $cursor, self::STRIDE );
		if ( $phase < self::PHASE_SITE && 'ok' !== ( $ctx->source_statuses()['loopback'] ?? 'ok' ) ) {
			// The crawl could not load the site's pages: nothing it recorded can be trusted as complete.
			$phase = self::PHASE_SITE;
		}
		$handled = 0;
		while ( $phase < self::PHASE_SITE ) {
			$position = $cursor - $phase * self::STRIDE;
			if ( self::PHASE_PAGES === $phase ) {
				$next = $this->pages_phase( $ctx, $position, $handled );
			} elseif ( self::PHASE_ISSUES === $phase ) {
				$next = $this->issues_phase( $ctx, $position, $handled );
			} else {
				$next = $this->titles_phase( $ctx, $position, $handled );
			}
			if ( null !== $next ) {
				return $phase * self::STRIDE + $next;
			}
			++$phase;
			$cursor = $phase * self::STRIDE;
		}
		$this->site_check( $ctx );
		return null;
	}

	/**
	 * Rows read per chunk. Its own method so tests can lower it.
	 */
	protected function chunk(): int {
		return self::CHUNK;
	}

	/**
	 * Whether the step must stop: past the deadline, and either something was done in this step or the
	 * runner does not insist on progress.
	 *
	 * @param ScanContext $ctx     Context.
	 * @param int         $handled Chunks handled in this step.
	 */
	private function must_stop( ScanContext $ctx, int $handled ): bool {
		$deadline = $ctx->deadline();
		return ( $handled > 0 || ! $ctx->must_progress() ) && null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * Phase 0: writes each page's page-level faults as usages of page_issue assets, so phase 1 reports them
	 * with the element faults. Usages are INSERT IGNORE, so a step that runs again adds nothing.
	 *
	 * @param ScanContext $ctx      Context.
	 * @param int         $position Last page asset id handled.
	 * @param int         $handled  Chunks handled in this step.
	 * @return int|null Where to carry on, or null when the phase is done.
	 */
	private function pages_phase( ScanContext $ctx, int $position, int &$handled ): ?int {
		$assets    = $ctx->assets();
		$scan      = $ctx->scan_id();
		$is_public = '0' !== (string) get_option( 'blog_public' );
		$home      = self::own_hosts();
		$memo      = array();
		while ( true ) {
			if ( $this->must_stop( $ctx, $handled ) ) {
				return $position;
			}
			++$handled;
			$pages = $assets->page_by_kind( $scan, PageFacts::KIND, $position, $this->chunk() );
			if ( array() === $pages ) {
				return null;
			}
			$usages = array();
			foreach ( $pages as $page ) {
				foreach ( self::page_faults( $page->meta, $is_public, $home, self::address( $page ) ) as $key ) {
					if ( ! isset( $memo[ $key ] ) ) {
						$rule         = (string) strstr( $key, '|', true );
						$memo[ $key ] = $assets->find_or_add(
							$scan,
							new Asset(
								PageFacts::ISSUE_KIND,
								LinksScanner::ID,
								$key,
								'',
								array(
									'rule'        => $rule,
									'sample'      => '',
									'template_id' => 0,
									'widget'      => '',
									'node_id'     => '',
								)
							)
						);
					}
					if ( $memo[ $key ] > 0 ) {
						$usages[] = new Usage( $memo[ $key ], 'page', (int) $page->id );
					}
				}
				$position = (int) $page->id;
			}
			$assets->add_usages( $scan, $usages );
		}
	}

	/**
	 * The page-level faults of one page, as page_issue keys.
	 *
	 * @param array<string,mixed> $meta   Page meta (PageFacts).
	 * @param bool                $is_public Whether the site lets search engines in (blog_public).
	 * @param array<string,bool>  $home   The site's own hosts without www (home and language domains).
	 * @param string              $url    Page address.
	 * @return string[]
	 */
	private static function page_faults( array $meta, bool $is_public, array $home, string $url ): array {
		$out = array();
		// With blog_public off, WordPress sends noindex on every page: the site check covers it.
		if ( $is_public && ! empty( $meta['noindex'] ) ) {
			if ( ! empty( $meta['home'] ) ) {
				$out[] = 'page-noindex|home';
			} elseif ( (int) ( $meta['post_id'] ?? 0 ) > 0 && '' === (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
				// An address with a query (a reply link, a share or print view) is a variant of a page, and
				// WordPress and SEO plugins hide those on purpose.
				$out[] = 'page-noindex|pages';
			}
		}
		$canonical = (string) ( $meta['canonical'] ?? '' );
		if ( '' !== $canonical ) {
			$host = self::bare_host( (string) wp_parse_url( $canonical, PHP_URL_HOST ) );
			// A canonical on the host the page was loaded from, or on one of the site's language domains, is
			// this site.
			if ( '' !== $host && ! isset( $home[ $host ] ) && self::bare_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
				$out[] = 'canonical-other-host|' . $host;
			}
		}
		if ( '' === (string) ( $meta['hash'] ?? '' ) ) {
			$out[] = 'title-missing|site';
		}
		if ( '' === (string) ( $meta['lang'] ?? '' ) ) {
			$out[] = 'html-lang-missing|site';
		}
		return $out;
	}

	/**
	 * The site's own hosts, without www: the home host and every language domain WPML or Polylang serves.
	 *
	 * @return array<string,bool>
	 */
	private static function own_hosts(): array {
		$urls = array( home_url( '/' ) );
		try {
			$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own API filter.
			if ( ! is_array( $wpml ) && function_exists( 'icl_get_languages' ) ) {
				$wpml = icl_get_languages( 'skip_missing=0' );
			}
			foreach ( is_array( $wpml ) ? $wpml : array() as $lang ) {
				if ( is_array( $lang ) && ! empty( $lang['url'] ) ) {
					$urls[] = (string) $lang['url'];
				}
			}
			if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_home_url' ) ) {
				foreach ( (array) pll_languages_list() as $slug ) {
					$urls[] = (string) pll_home_url( (string) $slug );
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // A language plugin that fails here leaves the home host alone.
		}
		$out = array();
		foreach ( $urls as $url ) {
			$host = self::bare_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$out[ $host ] = true;
			}
		}
		return $out;
	}

	/**
	 * A host in lower case without one leading www.
	 *
	 * @param string $host Host.
	 */
	private static function bare_host( string $host ): string {
		$host = strtolower( $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Phase 1: one finding per page_issue asset, the most used first, at most MAX_FINDINGS per rule.
	 *
	 * @param ScanContext $ctx      Context.
	 * @param int         $position Rule index * MAX_FINDINGS + issues of that rule reported.
	 * @param int         $handled  Chunks handled in this step.
	 * @return int|null Where to carry on, or null when the phase is done.
	 */
	private function issues_phase( ScanContext $ctx, int $position, int &$handled ): ?int {
		$assets = $ctx->assets();
		$scan   = $ctx->scan_id();
		while ( true ) {
			$index  = intdiv( $position, self::MAX_FINDINGS );
			$offset = $position % self::MAX_FINDINGS;
			if ( $index >= count( self::ISSUE_RULES ) ) {
				return null;
			}
			if ( $this->must_stop( $ctx, $handled ) ) {
				return $position;
			}
			++$handled;
			$rule  = self::ISSUE_RULES[ $index ];
			$limit = min( self::ISSUES_PER_READ, $this->chunk(), self::MAX_FINDINGS - $offset );
			$used  = $assets->most_used( $scan, PageFacts::ISSUE_KIND, $rule . '|', $offset, $limit );
			$this->report_issues( $ctx, $rule, $used );
			$position = count( $used ) < $limit || $offset + count( $used ) >= self::MAX_FINDINGS ? ( $index + 1 ) * self::MAX_FINDINGS : $position + count( $used );
		}
	}

	/**
	 * Reports one finding per issue.
	 *
	 * @param ScanContext    $ctx  Context.
	 * @param string         $rule Rule.
	 * @param array<int,int> $used Usage count by issue asset id.
	 */
	private function report_issues( ScanContext $ctx, string $rule, array $used ): void {
		if ( array() === $used ) {
			return;
		}
		$assets = $ctx->assets();
		$firsts = array();
		$ids    = array();
		foreach ( array_keys( $used ) as $id ) {
			$firsts[ $id ] = $assets->first_usages( (int) $id, LinkFindings::MAX_FOUND_ON );
			foreach ( $firsts[ $id ] as $u ) {
				$ids[] = $u->object_id;
			}
		}
		$pages = array();
		foreach ( $assets->get_many( $ids ) as $page ) {
			$pages[ (int) $page->id ] = $page;
		}
		foreach ( $assets->get_many( array_keys( $used ) ) as $issue ) {
			$on = array();
			foreach ( $firsts[ (int) $issue->id ] ?? array() as $u ) {
				if ( isset( $pages[ $u->object_id ] ) ) {
					$on[] = $pages[ $u->object_id ];
				}
			}
			$finding = $this->issue_finding( $rule, $issue, $on, (int) $used[ (int) $issue->id ] );
			if ( null !== $finding ) {
				$ctx->report( $finding );
			}
		}
	}

	/**
	 * The finding for one issue.
	 *
	 * @param string  $rule  Rule.
	 * @param Asset   $issue page_issue asset.
	 * @param Asset[] $pages First pages it is on.
	 * @param int     $total Pages it is on.
	 */
	private function issue_finding( string $rule, Asset $issue, array $pages, int $total ): ?Finding {
		$key      = (string) substr( $issue->key, strlen( $rule ) + 1 );
		$element  = in_array( $rule, \Strata\Analysis\PageInspector::ELEMENT_RULES, true );
		$template = (int) ( $issue->meta['template_id'] ?? 0 );
		$widget   = (string) ( $issue->meta['widget'] ?? '' );
		$node     = (string) ( $issue->meta['node_id'] ?? '' );
		$found    = array();
		foreach ( $pages as $page ) {
			if ( $element ) {
				$entry = array(
					'url'     => self::address( $page ),
					'element' => $template > 0 ? 'elementor:' . $widget : array(
						'link-no-text'   => 'a',
						'button-no-text' => 'button',
						'field-no-label' => 'input',
					)[ $rule ],
					'node_id' => $node,
				);
				if ( $template > 0 ) {
					$entry['post_id'] = $template;
				}
			} else {
				$entry = array(
					'url'     => self::address( $page ),
					'element' => 'page',
				);
				if ( (int) ( $page->meta['post_id'] ?? 0 ) > 0 ) {
					$entry['post_id'] = (int) $page->meta['post_id'];
				}
			}
			$found[] = $entry;
		}
		if ( array() === $found ) {
			return null;
		}
		$evidence = array(
			'key'        => $key,
			'found_on'   => $found,
			'confidence' => 'confirmed',
		);
		if ( 1 === $total ) {
			$evidence['url'] = $found[0]['url'];
		}
		if ( $total > count( $found ) ) {
			$evidence['more_places'] = true;
			$evidence['found_count'] = $total;
		}
		$n        = number_format_i18n( $total );
		$severity = 'warning';
		switch ( $rule ) {
			case 'page-noindex':
				if ( 'home' === $key ) {
					$severity = 'critical';
					$title    = __( 'Home page asks search engines not to list it', 'strata-site-audit' );
				} else {
					$severity = 'info';
					/* translators: %s: number of pages. */
					$title = sprintf( _n( '%s page asks search engines not to list it', '%s pages ask search engines not to list them', $total, 'strata-site-audit' ), $n );
				}
				break;
			case 'canonical-other-host':
				$evidence['host'] = $key;
				$title            = 1 === $total
					/* translators: %s: the other site's host name. */
					? sprintf( __( 'A page names another site as its main address: %s', 'strata-site-audit' ), $key )
					/* translators: 1: the other site's host name, 2: number of pages (2 or more). */
					: sprintf( _n( 'Pages name another site as their main address: %1$s, on %2$s page', 'Pages name another site as their main address: %1$s, on %2$s pages', $total, 'strata-site-audit' ), $key, $n );
				break;
			case 'title-missing':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( '%s page has no title', '%s pages have no title', $total, 'strata-site-audit' ), $n );
				break;
			case 'html-lang-missing':
				$severity = 'notice';
				$title    = 1 === $total
					? __( 'A page does not say its language (no lang on the html tag)', 'strata-site-audit' )
					/* translators: %s: number of pages (2 or more). */
					: sprintf( _n( 'Pages do not say their language (no lang on the html tag), on %s page', 'Pages do not say their language (no lang on the html tag), on %s pages', $total, 'strata-site-audit' ), $n );
				break;
			default:
				$evidence['sample']      = (string) ( $issue->meta['sample'] ?? '' );
				$evidence['widget']      = $widget;
				$evidence['node_id']     = $node;
				$evidence['template_id'] = $template;
				if ( $template > 0 ) {
					$evidence['edit_url'] = admin_url( 'post.php?post=' . $template . '&action=elementor' );
				}
				$title = $this->element_title( $rule, $issue, $template, $widget, $total );
				if ( 'field-no-label' === $rule && '' !== $issue->label ) {
					$evidence['name'] = $issue->label;
				}
		}
		return new Finding( self::ID, $rule, $severity, $title, $evidence, null, null, $total );
	}

	/**
	 * Title of an element finding.
	 *
	 * @param string $rule     Rule.
	 * @param Asset  $issue    page_issue asset.
	 * @param int    $template Elementor template id, or 0.
	 * @param string $widget   Elementor widget type, or ''.
	 * @param int    $total    Pages the fault is on.
	 */
	private function element_title( string $rule, Asset $issue, int $template, string $widget, int $total ): string {
		$place = '';
		if ( $template > 0 ) {
			$name   = trim( (string) get_the_title( $template ) );
			$widget = '' === $widget ? '' : ucfirst( str_replace( array( '-', '_' ), ' ', $widget ) );
			if ( '' === $name ) {
				$place = '' === $widget
					/* translators: %d: Elementor template id. */
					? sprintf( __( ' in Elementor template %d', 'strata-site-audit' ), $template )
					/* translators: 1: Elementor template id, 2: widget type, such as "Icon". */
					: sprintf( __( ' in Elementor template %1$d (%2$s widget)', 'strata-site-audit' ), $template, $widget );
			} else {
				$place = '' === $widget
					/* translators: 1: Elementor template title, 2: its id. */
					? sprintf( __( ' in %1$s (Elementor template %2$d)', 'strata-site-audit' ), $name, $template )
					/* translators: 1: Elementor template title, 2: its id, 3: widget type, such as "Icon". */
					: sprintf( __( ' in %1$s (Elementor template %2$d, %3$s widget)', 'strata-site-audit' ), $name, $template, $widget );
			}
		}
		$n = number_format_i18n( $total );
		if ( 'link-no-text' === $rule ) {
			/* translators: 1: where it is, such as " in Header (Elementor template 812, Icon widget)", or nothing, 2: number of pages. */
			return sprintf( _n( 'Link with no text%1$s, on %2$s page', 'Link with no text%1$s, on %2$s pages', $total, 'strata-site-audit' ), $place, $n );
		}
		if ( 'button-no-text' === $rule ) {
			/* translators: 1: where it is, such as " in Header (Elementor template 812, Icon widget)", or nothing, 2: number of pages. */
			return sprintf( _n( 'Button with no text%1$s, on %2$s page', 'Button with no text%1$s, on %2$s pages', $total, 'strata-site-audit' ), $place, $n );
		}
		if ( '' !== $issue->label ) {
			/* translators: 1: the field's name attribute, 2: where it is, or nothing, 3: number of pages. */
			return sprintf( _n( 'Form field "%1$s" has no label%2$s, on %3$s page', 'Form field "%1$s" has no label%2$s, on %3$s pages', $total, 'strata-site-audit' ), $issue->label, $place, $n );
		}
		/* translators: 1: where it is, such as " in Contact (Elementor template 90, Form widget)", or nothing, 2: number of pages. */
		return sprintf( _n( 'Form field with no label%1$s, on %2$s page', 'Form field with no label%1$s, on %2$s pages', $total, 'strata-site-audit' ), $place, $n );
	}

	/**
	 * Phase 2: one finding per title shared by two or more singular pages, grouped in SQL.
	 *
	 * @param ScanContext $ctx      Context.
	 * @param int         $position Title groups read so far.
	 * @param int         $handled  Chunks handled in this step.
	 * @return int|null Where to carry on, or null when the phase is done.
	 */
	private function titles_phase( ScanContext $ctx, int $position, int &$handled ): ?int {
		$assets = $ctx->assets();
		$scan   = $ctx->scan_id();
		while ( true ) {
			if ( $this->must_stop( $ctx, $handled ) ) {
				return $position;
			}
			++$handled;
			$chunk  = $this->chunk();
			$hashes = $assets->shared_meta_hashes( $scan, PageFacts::KIND, $position, $chunk );
			if ( array() === $hashes ) {
				return null;
			}
			$groups = array();
			foreach ( $assets->by_meta_hashes( $scan, PageFacts::KIND, $hashes ) as $page ) {
				if ( self::title_counts( $page ) ) {
					$groups[ (string) $page->meta['hash'] ][] = $page;
				}
			}
			foreach ( $hashes as $hash ) {
				$pages = $groups[ $hash ] ?? array();
				if ( count( $pages ) >= 2 ) {
					$ctx->report( $this->duplicate_finding( $hash, $pages ) );
				}
			}
			$position += count( $hashes );
			if ( count( $hashes ) < $chunk ) {
				return null;
			}
		}
	}

	/**
	 * The full address of a page. The asset key is cut when the address is over 191 bytes, and only then is the
	 * address stored in the meta (PageFacts); otherwise the key is the address.
	 *
	 * @param Asset $page Page asset.
	 */
	private static function address( Asset $page ): string {
		$url = $page->meta['url'] ?? '';
		return is_string( $url ) && '' !== $url ? $url : $page->key;
	}

	/**
	 * Whether a page takes part in the duplicate title check: a singular page, not a later page of a paged
	 * list or of its comments, not a reply link, and not one that names another address as its main one.
	 *
	 * @param Asset $page Page asset.
	 */
	private static function title_counts( Asset $page ): bool {
		if ( (int) ( $page->meta['post_id'] ?? 0 ) <= 0 ) {
			return false;
		}
		$url   = self::address( $page );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( 1 === preg_match( '#/(page|comment-page-)/?\d+/?$#', $path ) ) {
			return false;
		}
		if ( '' !== $query ) {
			parse_str( $query, $args );
			if ( isset( $args['paged'] ) || isset( $args['replytocom'] ) || isset( $args['cpage'] ) ) {
				return false;
			}
		}
		$canonical = (string) ( $page->meta['canonical'] ?? '' );
		return '' === $canonical || $canonical === $url;
	}

	/**
	 * The finding for pages that share a title.
	 *
	 * @param string  $hash  md5 of the normalized title.
	 * @param Asset[] $pages Pages, two or more.
	 */
	private function duplicate_finding( string $hash, array $pages ): Finding {
		$found = array();
		foreach ( array_slice( $pages, 0, LinkFindings::MAX_FOUND_ON ) as $page ) {
			$entry   = array(
				'url'     => self::address( $page ),
				'element' => 'page',
				'post_id' => (int) $page->meta['post_id'],
			);
			$found[] = $entry;
		}
		$total    = count( $pages );
		$evidence = array(
			'key'        => $hash,
			'title'      => $pages[0]->label,
			'found_on'   => $found,
			'confidence' => 'confirmed',
		);
		if ( $total > count( $found ) ) {
			$evidence['more_places'] = true;
			$evidence['found_count'] = $total;
		}
		return new Finding(
			self::ID,
			'title-duplicate',
			'notice',
			/* translators: 1: number of pages, 2: the title they share. */
			sprintf( _n( '%1$s page shares the title "%2$s"', '%1$s pages share the title "%2$s"', $total, 'strata-site-audit' ), number_format_i18n( $total ), $pages[0]->label ),
			$evidence,
			null,
			null,
			$total
		);
	}

	/**
	 * Whether a host looks like a local or staging copy, where hiding the site from search engines is right.
	 *
	 * @param string $host Host.
	 */
	public static function looks_like_staging( string $host ): bool {
		$host = strtolower( trim( $host, " \t\n\r\0\x0B[]." ) );
		if ( '' === $host || 'localhost' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		foreach ( self::STAGING_SUFFIXES as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		foreach ( explode( '.', $host ) as $label ) {
			foreach ( self::STAGING_WORDS as $word ) {
				if ( $label === $word || 0 === strpos( $label, $word . '-' ) || substr( $label, -strlen( $word ) - 1 ) === '-' . $word ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The environment type WordPress reports. Its own method so tests can change it (WordPress caches it).
	 */
	protected function environment(): string {
		return wp_get_environment_type();
	}

	/**
	 * Reports a live-looking site that asks search engines to stay away.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function site_check( ScanContext $ctx ): void {
		if ( '0' !== (string) get_option( 'blog_public' ) || 'production' !== $this->environment() || self::looks_like_staging( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
			return;
		}
		$ctx->report(
			new Finding(
				self::ID,
				'search-engines-discouraged',
				'critical',
				__( 'Search engines are asked to stay away from the whole site', 'strata-site-audit' ),
				array(
					'key'      => 'site',
					'edit_url' => admin_url( 'options-reading.php' ),
				)
			)
		);
	}
}
