<?php
/**
 * Shortcodes left in content: every shortcode use in posts, templates and widgets.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only ID listing over core tables; batched by the scan runner.

use Strata\Analysis\HttpProbe;
use Strata\Analysis\LinkPlaces;
use Strata\Analysis\ShortcodeFinder;
use Strata\Contracts\ResumableDiscover;
use Strata\Contracts\ResumableFinalize;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;
use Strata\Domain\WorkItem;

/**
 * Records a `shortcode` asset per distinct tag and a usage per post or placed widget that holds it.
 */
class ShortcodesScanner implements Scanner, ResumableDiscover, ResumableFinalize {
	const ID             = 'shortcodes';
	const RULE           = 'leftover-shortcode';
	const POSTS_PER_ITEM = 50;

	/** Live pages requested per scan. Below 64, so the finalize cursor can carry the count. */
	const MAX_PROBES = 30;

	/** Query argument that keeps page caches from answering the live check. */
	const NOCACHE_ARG = 'strata-nocache';

	/** Shortcode assets read per page of the finalize walk. */
	const FINALIZE_CHUNK = 20;

	/** Characters kept of the first value a tag was seen in. */
	const SAMPLE_LENGTH = 120;

	/**
	 * Post types that hold content but are not viewable on their own.
	 */
	const EXTRA_TYPES = array( 'elementor_library', 'wp_block', 'wp_template', 'wp_template_part' );

	/**
	 * Post ids discover reads per query. Never below POSTS_PER_ITEM. For tests to lower.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int
	 */
	public static $discover_page = 5000;

	/**
	 * Page fetcher for the live check.
	 *
	 * @var HttpProbe
	 */
	protected $probe;

	/**
	 * Tag reader and data file.
	 *
	 * @var ShortcodeFinder
	 */
	protected $finder;

	/**
	 * Constructor.
	 *
	 * @param HttpProbe       $probe  Page fetcher.
	 * @param ShortcodeFinder $finder Tag reader.
	 */
	public function __construct( HttpProbe $probe, ShortcodeFinder $finder ) {
		$this->probe  = $probe;
		$this->finder = $finder;
	}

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
	 * Post types read: every viewable one, plus the builder and block template types, never revisions.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = array();
		foreach ( get_post_types() as $type ) {
			if ( is_post_type_viewable( $type ) ) {
				$types[] = $type;
			}
		}
		$types = array_diff( array_merge( $types, self::EXTRA_TYPES ), array( 'revision' ) );
		$types = array_values( array_unique( $types ) );
		sort( $types );
		return $types;
	}

	/**
	 * Every item in one call: the steps run without a deadline and queue what they find, and this takes those
	 * items back out of the queue and returns them, so a caller queues them as for any scanner. ScanRunner calls
	 * discover_step() instead.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		$deadline = $ctx->deadline();
		$ctx->set_deadline( null );
		try {
			$cursor = 0;
			do {
				$cursor = $this->discover_step( $ctx, $cursor )['cursor'];
			} while ( null !== $cursor );
		} finally {
			$ctx->set_deadline( $deadline );
		}
		$items = array();
		while ( true ) {
			$batch = $ctx->queue()->next_many( $ctx->scan_id(), self::ID, 500 );
			if ( array() === $batch ) {
				break;
			}
			foreach ( $batch as $item ) {
				$items[] = $item->payload;
				$ctx->queue()->delete( $item->id );
			}
		}
		return $items;
	}

	/**
	 * One discover step, until the batch deadline: the ids of the posts to read, a page of $discover_page at a
	 * time in id order, cut into items of POSTS_PER_ITEM. The widgets item follows the last page.
	 *
	 * The cursor is the last post id queued, 0 to start. A full page is cut after its last whole item and the
	 * next page starts there, so the items are the ones a single listing of every id would be cut into, whatever
	 * the page size. A post deleted between two pages is simply not listed, and one added behind the cursor waits
	 * for the next scan.
	 *
	 * A step queues its items itself and returns none, and it queues only those not queued yet: the host can kill
	 * a request after the items are stored and before the runner saves the cursor, and the step that runs again
	 * from the same cursor then adds nothing twice.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped.
	 * @return array{items: array<int,array<string,mixed>>, cursor: int|null}
	 */
	public function discover_step( ScanContext $ctx, int $cursor ): array {
		global $wpdb;
		$types    = self::post_types();
		$statuses = LinkPlaces::SKIP_STATUSES;
		$type_in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$state_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$page     = max( self::POSTS_PER_ITEM, (int) self::$discover_page );
		$cursor   = max( 0, $cursor );
		$handled  = 0;
		if ( 0 === $cursor ) {
			$ctx->set_source_status( 'shortcodes', 'ok' );
		}
		// A post is read when its content has a bracket or it keeps Elementor data.
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built above.
		$sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_type IN ($type_in) AND p.post_status NOT IN ($state_in) AND ( p.post_content LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_elementor_data' ) ) ORDER BY p.ID ASC LIMIT %d";
		while ( true ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				return array(
					'items'  => array(),
					'cursor' => $cursor,
				);
			}
			++$handled;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared on the same line.
			$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...array_merge( array( $cursor ), $types, $statuses, array( '%[%', $page ) ) ) ) );
			$last   = count( $ids ) < $page;
			$chunks = array_chunk( $ids, self::POSTS_PER_ITEM );
			if ( ! $last && count( $chunks ) > 1 && count( $chunks[ count( $chunks ) - 1 ] ) < self::POSTS_PER_ITEM ) {
				array_pop( $chunks ); // The next page starts with these ids, and fills the item.
			}
			$items = array();
			foreach ( $chunks as $chunk ) {
				$items[] = array(
					'step' => 'posts',
					'ids'  => $chunk,
				);
				$cursor  = (int) $chunk[ count( $chunk ) - 1 ];
			}
			if ( $last ) {
				$items[] = array( 'step' => 'widgets' );
			}
			$ctx->queue()->push_unqueued( $ctx->scan_id(), self::ID, $items );
			if ( $last ) {
				return array(
					'items'  => array(),
					'cursor' => null,
				);
			}
		}
	}

	public function process( WorkItem $item, ScanContext $ctx ): void {
		$step = (string) ( $item->payload['step'] ?? '' );
		if ( 'widgets' === $step ) {
			$this->safely(
				$ctx,
				function () use ( $ctx ) {
					$this->widgets( $ctx );
				}
			);
			return;
		}
		if ( 'posts' !== $step ) {
			return;
		}
		foreach ( (array) ( $item->payload['ids'] ?? array() ) as $id ) {
			$this->safely(
				$ctx,
				function () use ( $id, $ctx ) {
					$this->post( (int) $id, $ctx );
				}
			);
			// A batch reads hundreds of posts: do not keep each one's builder data or content in memory.
			wp_cache_delete( (int) $id, 'post_meta' );
			wp_cache_delete( (int) $id, 'posts' );
		}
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
	 * One finalize step: decides how each tag is provided and reports the ones that may show as plain text.
	 * The cursor is the last asset id handled times 64 plus the live pages requested so far. It stops between
	 * assets at the batch deadline, handling at least one while ScanContext::must_progress() is true. Every
	 * `provided` value is stored before its asset is reported, so a step that runs again reads it back and
	 * asks for nothing twice. Returns null when no asset is left.
	 *
	 * The usages of a page of assets are read once for the page (see reads()), not once per asset.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped.
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int {
		$after   = intdiv( max( 0, $cursor ), 64 );
		$probes  = max( 0, $cursor ) % 64;
		$handled = 0;
		$settled = array(); // Asset id => provided, for assets a page settled ahead of the walk.
		while ( true ) {
			$assets = $ctx->assets()->page_by_kind( $ctx->scan_id(), 'shortcode', $after, self::FINALIZE_CHUNK );
			if ( array() === $assets ) {
				return null;
			}
			$reads = null; // The usages and totals of this page of assets, read when the first asset needs them.
			foreach ( $assets as $asset ) {
				if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
					return $after * 64 + $probes;
				}
				$id = (int) $asset->id;
				if ( isset( $settled[ $id ] ) ) {
					$asset->meta['provided'] = $settled[ $id ];
				} elseif ( ! isset( $asset->meta['provided'] ) && ! $this->settle( $asset, $ctx, $probes, $settled, $handled, $assets, $reads ) ) {
					return $after * 64 + $probes;
				}
				$provided = (string) ( $asset->meta['provided'] ?? $settled[ $id ] ?? '' );
				if ( 'leftover' === $provided || 'unchecked' === $provided ) {
					$this->report( $asset, 'leftover' === $provided, $ctx, $this->reads( $assets, $ctx, $reads ) );
				}
				++$handled;
				$after = $id;
			}
			unset( $assets );
		}
	}

	/**
	 * The active provider of a tag: the first entry of its data file providers that is a plugin that is
	 * active or the theme that is in use.
	 *
	 * @param string          $tag    Tag name.
	 * @param ShortcodeFinder $finder Data file reader.
	 * @return string|null `plugin:<basename>` or `theme:<name>`, or null when none is active.
	 */
	public static function active_provider( string $tag, ShortcodeFinder $finder ): ?string {
		$entry = $finder->entry( $tag );
		if ( null === $entry ) {
			return null;
		}
		foreach ( $entry['providers'] as $provider ) {
			if ( 0 === strpos( $provider, 'plugin:' ) ) {
				if ( ! function_exists( 'is_plugin_active' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				if ( is_plugin_active( substr( $provider, 7 ) ) ) {
					return $provider;
				}
			} elseif ( 0 === strpos( $provider, 'theme:' ) && get_template() === substr( $provider, 6 ) ) {
				return $provider;
			}
		}
		return null;
	}

	/**
	 * Decides how one tag is provided and stores it. Returns false when the live check ran out of time, so
	 * the step stops and asks again.
	 *
	 * @param Asset           $asset   Shortcode asset, without `provided`.
	 * @param ScanContext     $ctx     Context.
	 * @param int             $probes  Live pages requested so far; raised by a request.
	 * @param array<int,string> $settled Provided values of assets settled ahead of the walk; added to.
	 * @param int             $handled Assets handled in this step.
	 * @param Asset[]         $assets  The page of assets the asset is on.
	 * @param array{usages:array<int,Usage[]>,totals:array<int,array{posts:int,others:int,uses:int}>}|null $reads Usage reads of that page; see reads().
	 */
	private function settle( Asset $asset, ScanContext $ctx, int &$probes, array &$settled, int $handled, array $assets, ?array &$reads ): bool {
		if ( $this->provided_here( $asset, $ctx ) ) {
			return true;
		}
		$page = $probes >= self::MAX_PROBES ? 0 : $this->probe_page( $this->reads( $assets, $ctx, $reads )['usages'][ (int) $asset->id ] ?? array() );
		if ( 0 === $page ) {
			$this->store( $asset, 'unchecked', $ctx );
			return true;
		}
		$url    = add_query_arg( self::NOCACHE_ARG, $ctx->scan_id(), (string) get_permalink( $page ) );
		$result = $this->probe->probe_batch( array( $url => true ), $ctx->deadline(), $ctx->must_progress() && 0 === $handled );
		if ( ! isset( $result[ $url ] ) ) {
			return false;
		}
		++$probes;
		$page_tags = $this->valid_page( $result[ $url ], $url, $page ) ? $this->finder->raw_tags( (string) $result[ $url ]['body'] ) : null;
		$ids       = $ctx->assets()->asset_ids_on( $ctx->scan_id(), 'shortcode', 'post', $page );
		$stored    = null === $page_tags ? '' : (string) get_post_field( 'post_content', $page );
		foreach ( $ctx->assets()->get_many( $ids ) as $other ) {
			if ( isset( $other->meta['provided'] ) || ! empty( $settled[ (int) $other->id ] ) ) {
				continue;
			}
			if ( (int) $other->id === (int) $asset->id || ! $this->provided_here( $other, $ctx ) ) {
				$tag   = (string) $other->meta['tag'];
				$value = null === $page_tags ? 'unchecked' : ( in_array( $tag, $page_tags, true ) ? 'leftover' : 'front_end' );
				// `[[tag]]` prints the tag's name on purpose. A page that holds that as well shows `[tag` whether
				// its shortcode runs or not, so this page cannot tell.
				if ( 'leftover' === $value && 1 === preg_match( '/\\[\\[' . preg_quote( $tag, '/' ) . '(?=[\\s\\]\\/])/', $stored ) ) {
					$value = 'unchecked';
				}
				$this->store( $other, $value, $ctx );
			}
			$settled[ (int) $other->id ] = (string) $other->meta['provided'];
		}
		return true;
	}

	/**
	 * Stores `registered` or `provider` when the tag has either. Checked in this request, not at scan time.
	 *
	 * @param Asset       $asset Shortcode asset.
	 * @param ScanContext $ctx   Context.
	 */
	private function provided_here( Asset $asset, ScanContext $ctx ): bool {
		$tag = (string) ( $asset->meta['tag'] ?? '' );
		if ( shortcode_exists( $tag ) ) {
			$this->store( $asset, 'registered', $ctx );
			return true;
		}
		$provider = self::active_provider( $tag, $this->finder );
		if ( null !== $provider ) {
			$this->store( $asset, 'provider', $ctx, $provider );
			return true;
		}
		return false;
	}

	/**
	 * Writes `provided` (and `provider`) to the asset's meta, here and in the database.
	 *
	 * @param Asset       $asset    Asset, changed.
	 * @param string      $provided Value.
	 * @param ScanContext $ctx      Context.
	 * @param string      $provider Provider entry, for `provider`.
	 */
	private function store( Asset $asset, string $provided, ScanContext $ctx, string $provider = '' ): void {
		$asset->meta['provided'] = $provided;
		if ( '' !== $provider ) {
			$asset->meta['provider'] = $provider;
		}
		$ctx->assets()->update_meta( (int) $asset->id, $asset->meta );
	}

	/**
	 * The usage reads of one page of assets, made once for the page whatever the number of assets on it: the
	 * first usages of every asset that may be asked for or reported in one query (the page to ask for a tag and
	 * its Where list come from them), their usage totals in one query, and the posts those usages name in one
	 * more. A tag that is registered, has an active provider or was found to work on the front end is left out.
	 *
	 * @param Asset[]     $assets Page of assets.
	 * @param ScanContext $ctx    Context.
	 * @param array{usages:array<int,Usage[]>,totals:array<int,array{posts:int,others:int,uses:int}>}|null $reads Kept by the caller for the page; filled on the first call.
	 * @param-out array{usages:array<int,Usage[]>,totals:array<int,array{posts:int,others:int,uses:int}>} $reads
	 * @return array{usages:array<int,Usage[]>,totals:array<int,array{posts:int,others:int,uses:int}>}
	 */
	private function reads( array $assets, ScanContext $ctx, ?array &$reads ): array {
		if ( null === $reads ) {
			// Only the tags that may be asked for or reported: a tag that is registered or has an active provider
			// is neither, and it may be on every post of the site, whose usage rows would be sorted for nothing.
			$ids = array();
			foreach ( $assets as $asset ) {
				$provided = (string) ( $asset->meta['provided'] ?? '' );
				$tag      = (string) ( $asset->meta['tag'] ?? '' );
				if ( '' === $provided ? ( shortcode_exists( $tag ) || null !== self::active_provider( $tag, $this->finder ) ) : ! in_array( $provided, array( 'leftover', 'unchecked' ), true ) ) {
					continue;
				}
				$ids[] = (int) $asset->id;
			}
			$usages = $ctx->assets()->first_usages_of( $ids, LinkFindings::MAX_FOUND_ON );
			$posts  = array();
			foreach ( $usages as $list ) {
				foreach ( $list as $u ) {
					if ( 'post' === $u->object_type ) {
						$posts[ $u->object_id ] = true;
					}
				}
			}
			if ( array() !== $posts ) {
				_prime_post_caches( array_keys( $posts ), false, false );
			}
			$reads = array(
				'usages' => $usages,
				'totals' => $ctx->assets()->usage_totals_of( $ids ),
			);
		}
		return $reads;
	}

	/**
	 * The page to ask for a tag: the first post that uses it which is published, open to everyone, viewable on
	 * its own and not a template type. A post with a title is taken before one without, since its page is known
	 * by that title; a post with no title is asked only when no titled one can be, and its page is then known by
	 * the classes on its body tag (see valid_page()). 0 when there is none.
	 *
	 * @param Usage[] $usages First usages of the tag, published posts first.
	 */
	private function probe_page( array $usages ): int {
		$untitled = 0;
		foreach ( $usages as $u ) {
			if ( 'post' !== $u->object_type ) {
				continue;
			}
			$post = get_post( $u->object_id );
			if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password || ! is_post_type_viewable( $post->post_type ) || in_array( $post->post_type, LinkPlaces::SHARED_TYPES, true ) ) {
				continue;
			}
			if ( '' !== trim( html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
				return (int) $post->ID;
			}
			if ( 0 === $untitled ) {
				$untitled = (int) $post->ID;
			}
		}
		return $untitled;
	}

	/**
	 * Whether a response is the post's own page: status 200, no redirect away and the post title in the HTML.
	 * Titles and HTML are compared with entities decoded, as `Q&#038;A` and `Q&amp;A` are one title.
	 *
	 * A post with no title has nothing to look for in the text, and an error page that answers 200 must not pass
	 * for it (the tag would then count as working). Its page is valid only when the body tag carries the class
	 * WordPress gives the page of that one post, `postid-<id>` or `page-id-<id>` (body_class()). A theme that
	 * prints no such class leaves the tag unchecked, as before.
	 *
	 * @param array<string,mixed> $result Probe result.
	 * @param string              $url    URL requested.
	 * @param int                 $post   Post id.
	 */
	private function valid_page( array $result, string $url, int $post ): bool {
		if ( 200 !== (int) $result['status'] || $url !== (string) $result['final_url'] || ! is_string( $result['body'] ) ) {
			return false;
		}
		$body   = html_entity_decode( $result['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$titled = false;
		foreach ( array( get_the_title( $post ), (string) get_post_field( 'post_title', $post ) ) as $title ) {
			$title = trim( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $title ) {
				continue;
			}
			if ( false !== strpos( $body, $title ) ) {
				return true;
			}
			$titled = true;
		}
		if ( $titled ) {
			return false;
		}
		return 1 === preg_match( '/<body\b[^>]*(?<![\w-])class\s*=\s*(["\'])(?:(?!\1).)*?(?<![\w-])(?:postid|page-id)-' . $post . '(?![\w-])/is', $result['body'] );
	}

	/**
	 * Reports one tag that may show as plain text.
	 *
	 * @param Asset       $asset    Shortcode asset.
	 * @param bool        $leftover Whether a live page showed the raw tag.
	 * @param ScanContext $ctx      Context.
	 * @param array{usages:array<int,Usage[]>,totals:array<int,array{posts:int,others:int,uses:int}>} $reads Usage reads of the asset's page; see reads().
	 */
	private function report( Asset $asset, bool $leftover, ScanContext $ctx, array $reads ): void {
		$tag    = (string) $asset->meta['tag'];
		$id     = (int) $asset->id;
		$totals = $reads['totals'][ $id ] ?? array(
			'posts'  => 0,
			'others' => 0,
			'uses'   => 0,
		);
		$found  = $this->found_on( $reads['usages'][ $id ] ?? array() );
		$ctx->report(
			new Finding(
				self::ID,
				self::RULE,
				$leftover ? 'warning' : 'notice',
				$leftover
					/* translators: %s: shortcode name. */
					? sprintf( __( 'Shortcode [%s] shows as plain text because no active plugin provides it', 'strata-site-audit' ), $tag )
					/* translators: %s: shortcode name. */
					: sprintf( __( 'Shortcode [%s] may show as plain text', 'strata-site-audit' ), $tag ),
				array(
					'key'        => $tag,
					'tag'        => $tag,
					'plugin'     => (string) ( $asset->meta['plugin'] ?? '' ),
					'checked'    => $leftover,
					'count'      => $totals['uses'],
					'sample'     => (string) ( $asset->meta['sample'] ?? '' ),
					'found_on'   => $found,
					// A live page showed the raw tag, or no published page could be checked.
					'confidence' => $leftover ? \Strata\Analysis\Confidence::CONFIRMED : \Strata\Analysis\Confidence::UNVERIFIED,
				),
				$id,
				'remove-shortcode',
				max( 1, $totals['posts'] + $totals['others'] )
			)
		);
	}

	/**
	 * The "Where" list of a finding: posts with their address when published, and widgets with their sidebar.
	 * A widget whose sidebar has no id or no name is listed without brackets.
	 *
	 * @param Usage[] $usages Usages, published posts first.
	 * @return array<int, array<string,mixed>>
	 */
	private function found_on( array $usages ): array {
		global $wp_registered_sidebars;
		$ids = array();
		foreach ( $usages as $u ) {
			if ( 'post' === $u->object_type ) {
				$ids[] = $u->object_id;
			}
		}
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, false );
		}
		$out = array();
		foreach ( $usages as $u ) {
			$context = $u->context;
			if ( 'post' !== $u->object_type ) {
				$sidebar = (string) ( $context['sidebar'] ?? '' );
				$name    = trim( isset( $wp_registered_sidebars[ $sidebar ]['name'] ) ? wp_strip_all_tags( (string) $wp_registered_sidebars[ $sidebar ]['name'] ) : $sidebar );
				$type    = 'widget_block' === ( $context['key'] ?? '' ) ? __( 'Block', 'strata-site-audit' ) : __( 'Text', 'strata-site-audit' );
				$out[]   = array(
					'label'  => '' === $name
						/* translators: %s: widget type (Text or Block). */
						? sprintf( __( 'Widget: %s', 'strata-site-audit' ), $type )
						/* translators: 1: widget type (Text or Block), 2: sidebar name. */
						: sprintf( __( 'Widget: %1$s (%2$s)', 'strata-site-audit' ), $type, $name ),
					'status' => '',
				);
				continue;
			}
			$post = get_post( $u->object_id );
			if ( ! $post ) {
				continue;
			}
			$title     = trim( html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ) );
			$title     = '' === $title ? __( '(no title)', 'strata-site-audit' ) : $title;
			$elementor = 'postmeta' === ( $context['place'] ?? '' );
			$published = 'publish' === $post->post_status && ! in_array( $post->post_type, LinkPlaces::SHARED_TYPES, true );
			$link      = $published ? get_permalink( $post ) : '';
			$out[]     = array(
				'post_id' => (int) $post->ID,
				'url'     => is_string( $link ) ? $link : '',
				'label'   => $elementor
					/* translators: %s: post title. */
					? sprintf( __( 'Post: %s (Elementor)', 'strata-site-audit' ), $title )
					/* translators: %s: post title. */
					: sprintf( __( 'Post: %s (content)', 'strata-site-audit' ), $title ),
				'status'  => (string) $post->post_status,
				'element' => $elementor ? 'elementor' : '',
			);
		}
		return $out;
	}

	/**
	 * Whether the batch deadline has passed.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function out_of_time( ScanContext $ctx ): bool {
		$deadline = $ctx->deadline();
		return null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * Records the shortcodes of one post: Elementor settings in builder mode, post content otherwise.
	 *
	 * @param int         $id  Post id.
	 * @param ScanContext $ctx Scan.
	 */
	private function post( int $id, ScanContext $ctx ): void {
		$post = get_post( $id );
		if ( ! $post ) {
			return;
		}
		$data = 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ? MediaScanner::elementor_data( $id ) : array();
		$rows = array();
		if ( array() !== $data ) {
			$this->read_nodes( $data, $rows );
			$place = array(
				'place' => 'postmeta',
				'key'   => '_elementor_data',
			);
		} else {
			$this->read_text( (string) $post->post_content, '', $rows );
			$place = array( 'place' => 'post_content' );
		}
		$this->record( $rows, 'post', $id, $place, array(), $ctx );
	}

	/**
	 * Walks Elementor elements in document order and reads the settings that hold shortcodes.
	 *
	 * @param array<mixed>                       $nodes Elements.
	 * @param array<string, array<string,mixed>> $rows  Tag rows, by tag.
	 */
	private function read_nodes( array $nodes, array &$rows ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
			$widget   = (string) ( $node['widgetType'] ?? '' );
			$text     = '';
			if ( 'text-editor' === $widget ) {
				$text = $settings['editor'] ?? '';
			} elseif ( 'shortcode' === $widget ) {
				$text = $settings['shortcode'] ?? '';
			}
			if ( is_string( $text ) && '' !== $text ) {
				$this->read_text( $text, (string) ( $node['id'] ?? '' ), $rows );
			}
			// Tabs, Accordion and Toggle run shortcodes in the text of each item (checked against Elementor's
			// source: each prints `tabs[].tab_content` through parse_text_editor(), which calls do_shortcode()).
			if ( in_array( $widget, ShortcodeFinder::ELEMENTOR_ITEM_WIDGETS, true ) && isset( $settings['tabs'] ) && is_array( $settings['tabs'] ) ) {
				foreach ( $settings['tabs'] as $item ) {
					if ( is_array( $item ) && isset( $item['tab_content'] ) && is_string( $item['tab_content'] ) && '' !== $item['tab_content'] ) {
						$this->read_text( $item['tab_content'], (string) ( $node['id'] ?? '' ), $rows );
					}
				}
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$this->read_nodes( $node['elements'], $rows );
			}
		}
	}

	/**
	 * Adds the tags to keep from one text to the rows: uses, element ids and the first sample.
	 *
	 * @param string                             $text Text.
	 * @param string                             $node Elementor element id, or '' outside Elementor.
	 * @param array<string, array<string,mixed>> $rows Tag rows, by tag.
	 */
	private function read_text( string $text, string $node, array &$rows ): void {
		foreach ( $this->finder->tags( $text ) as $t ) {
			if ( ! $t['candidate'] && ! shortcode_exists( $t['tag'] ) ) {
				continue;
			}
			if ( ! isset( $rows[ $t['tag'] ] ) ) {
				$rows[ $t['tag'] ] = array(
					'uses'   => 0,
					'nodes'  => array(),
					'sample' => self::sample( $text, $t['offset'] ),
				);
			}
			++$rows[ $t['tag'] ]['uses'];
			if ( '' !== $node && ! in_array( $node, $rows[ $t['tag'] ]['nodes'], true ) ) {
				$rows[ $t['tag'] ]['nodes'][] = $node;
			}
		}
	}

	/**
	 * Reads every shortcode in widgets that sit in a sidebar.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function widgets( ScanContext $ctx ): void {
		$placed = get_option( 'sidebars_widgets' );
		if ( ! is_array( $placed ) ) {
			return;
		}
		$sources = array(
			'text'  => array( 'widget_text', 'text' ),
			'block' => array( 'widget_block', 'content' ),
		);
		$options = array();
		foreach ( $placed as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || 'array_version' === $sidebar || ! is_array( $widgets ) ) {
				continue;
			}
			$sidebar = (string) $sidebar;
			foreach ( $widgets as $widget ) {
				if ( ! is_string( $widget ) || ! preg_match( '/^(text|block)-(\d+)$/', $widget, $m ) ) {
					continue;
				}
				list( $option, $field ) = $sources[ $m[1] ];
				if ( ! isset( $options[ $option ] ) ) {
					$options[ $option ] = get_option( $option );
				}
				$number = (int) $m[2];
				$text   = is_array( $options[ $option ] ) && isset( $options[ $option ][ $number ][ $field ] ) ? $options[ $option ][ $number ][ $field ] : '';
				if ( ! is_string( $text ) || '' === $text ) {
					continue;
				}
				$rows = array();
				$this->read_text( $text, '', $rows );
				$this->record(
					$rows,
					'widget',
					$number,
					array(
						'place' => 'option',
						'key'   => $option,
					),
					array(
						'widget'  => $widget,
						'sidebar' => $sidebar,
					),
					$ctx
				);
			}
		}
	}

	/**
	 * Stores the asset of each tag and one usage for the object that holds it.
	 *
	 * @param array<string, array<string,mixed>> $rows        Tag rows, by tag.
	 * @param string                             $object_type post or widget.
	 * @param int                                $object_id   Post id or widget number.
	 * @param array<string,string>               $place       Place and key, after the use count in the context.
	 * @param array<string,string>               $extra       Context keys that come after the key.
	 * @param ScanContext                        $ctx         Scan.
	 */
	private function record( array $rows, string $object_type, int $object_id, array $place, array $extra, ScanContext $ctx ): void {
		foreach ( $rows as $tag => $row ) {
			$tag      = (string) $tag;
			$entry    = $this->finder->entry( $tag );
			$asset_id = $ctx->assets()->add(
				$ctx->scan_id(),
				new Asset(
					'shortcode',
					self::ID,
					'shortcode:' . $tag,
					'[' . $tag . ']',
					array(
						'tag'    => $tag,
						'plugin' => null === $entry ? '' : $entry['plugin'],
						'sample' => $row['sample'],
					)
				)
			);
			if ( $asset_id <= 0 ) {
				continue;
			}
			$context = array( 'uses' => (int) $row['uses'] ) + $place;
			if ( array() !== $row['nodes'] || 'postmeta' === ( $place['place'] ?? '' ) ) {
				$context['nodes'] = $row['nodes'];
			}
			$ctx->assets()->add_usage( $ctx->scan_id(), new Usage( $asset_id, $object_type, $object_id, $context + $extra ) );
		}
	}

	/**
	 * The first characters of a text from a tag on.
	 *
	 * @param string $text   Text.
	 * @param int    $offset Byte offset of the tag.
	 */
	private static function sample( string $text, int $offset ): string {
		$from = wp_check_invalid_utf8( substr( $text, $offset, self::SAMPLE_LENGTH * 4 ), true );
		return mb_substr( $from, 0, self::SAMPLE_LENGTH );
	}

	/**
	 * Runs one unit of work; a failure on one post never stops the scan, but the source stops reading ok.
	 *
	 * @param ScanContext $ctx  Scan.
	 * @param callable    $work Work.
	 */
	private function safely( ScanContext $ctx, callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			$ctx->set_source_status( 'shortcodes', 'unreadable: ' . $e->getMessage() );
		}
	}
}
