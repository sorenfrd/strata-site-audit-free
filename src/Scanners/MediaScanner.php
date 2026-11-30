<?php
/**
 * Media library audit: every attachment, where it is used, and what is wrong with it.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only ID listing over core tables; batched by the scan runner.

use Strata\Analysis\MediaReferences;
use Strata\Analysis\MediaSiteUses;
use Strata\Contracts\BatchScanner;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\LeftOutCssSource;
use Strata\Contracts\OversizedCodeSource;
use Strata\Contracts\ResumableFinalize;
use Strata\Contracts\StylesheetSource;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;
use Strata\Domain\WorkItem;
use Strata\Fixes\Fixers\SetAltTextFixer;
use Strata\Fixes\Fixers\TrashMediaFixer;
use Strata\Repository\AssetRepository;

/**
 * Collects a `media` asset per attachment and a usage per place that uses it.
 */
class MediaScanner implements BatchScanner, ResumableFinalize {
	/** Files larger than this are not hashed for duplicate detection. */
	const HASH_LIMIT = 67108864;
	const ID         = 'media';

	const FILES_PER_ITEM = 100;
	const POSTS_PER_ITEM = 50;
	const CSS_PER_ITEM   = 50;

	/** Stylesheets a code source leaves out as units (see LeftOutCssSource), per queue item. */
	const LEFT_OUT_PER_ITEM = 50;

	const MAX_PIXELS = 2560;
	const MAX_BYTES  = 1048576;

	/**
	 * Post types whose content is not searched for references. Global styles (wp_global_styles) do name files,
	 * as JSON: they are read with the site-wide uses (MediaSiteUses), by the scan and by the live check.
	 */
	const SKIP_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles' );

	/**
	 * Post statuses whose content counts as a use.
	 */
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Kind of the asset that names the CSS units a scan could not read to the end (see unread_css()).
	 */
	const UNREAD_KIND = 'media_unread';

	/**
	 * The entry of that record which stands for posts, settings or styles that could not be read at all (see
	 * mark_content_unread()). Every other entry names one thing: a stylesheet, or the code of a page.
	 */
	const CONTENT_KEY = 'scan';

	/**
	 * Kind of the asset that records which theme a scan read (see theme_read()).
	 */
	const THEME_KIND = 'media_theme';

	/**
	 * Media asset ids by attachment id, per scan.
	 *
	 * @var array<string,int>
	 */
	private $asset_ids = array();

	/**
	 * The code sources by id. The code inventory stores the first 256 KB of a unit, so a longer CSS unit is
	 * read again in full from its source.
	 *
	 * @var array<string,CodeSourceAdapter>
	 */
	private $sources = array();

	/**
	 * Whether a scan has CSS it could not read to the end, by scan id, once asked.
	 *
	 * @var array<int,bool>
	 */
	private $unread = array();

	/**
	 * Most stylesheets left out as units that one scan searches for media: as many again as a theme has
	 * units at most, so the minified files of a large theme all fit. What is past it is recorded as not read
	 * (see left_out_css()), never skipped in silence.
	 *
	 * @var int
	 */
	protected $left_out_files = 2000;

	/**
	 * Most bytes of such stylesheets one scan reads, by their size on disk (32 MiB). One file is at most
	 * what its source hands over (1 MB for a theme file), and is read and dropped before the next.
	 *
	 * @var int
	 */
	protected $left_out_bytes = 33554432;

	/**
	 * @param CodeSourceAdapter[] $sources The code sources the code inventory reads.
	 */
	public function __construct( array $sources = array() ) {
		foreach ( $sources as $source ) {
			if ( $source instanceof CodeSourceAdapter ) {
				$this->sources[ $source->id() ] = $source;
			}
		}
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

	public function discover( ScanContext $ctx ): iterable {
		global $wpdb;
		$attachments = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' ORDER BY ID ASC" ) );
		if ( ! $attachments ) {
			/* translators: Why the media scan was skipped; shown in brackets after "skipped". */
			$ctx->set_source_status( 'media', 'skipped (' . __( 'no media in the library', 'strata-site-audit' ) . ')' );
			return;
		}
		$ctx->set_source_status( 'media', 'ok' );
		// Which theme this scan reads, for the check before a trash: see theme_read(). Safe to repeat.
		$ctx->assets()->find_or_add( $ctx->scan_id(), new Asset( self::THEME_KIND, self::ID, 'theme', '', self::theme_now() ) );
		MediaSiteUses::reset();
		foreach ( array_chunk( $attachments, self::FILES_PER_ITEM ) as $ids ) {
			yield array(
				'step' => 'files',
				'ids'  => $ids,
			);
		}
		$types    = array_values( array_diff( get_post_types(), self::SKIP_TYPES ) );
		$type_in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$state_in = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built above.
		$posts = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($type_in) AND post_status IN ($state_in) ORDER BY ID ASC", ...array_merge( $types, self::STATUSES ) ) ) );
		foreach ( array_chunk( $posts, self::POSTS_PER_ITEM ) as $ids ) {
			yield array(
				'step' => 'posts',
				'ids'  => $ids,
			);
		}
		yield array( 'step' => 'options' );
		$css = array();
		foreach ( $ctx->assets()->code_unit_rows( $ctx->scan_id(), 'css' ) as $row ) {
			if ( ! empty( $row['meta']['enabled'] ) ) {
				$css[] = (int) $row['id'];
			}
		}
		foreach ( array_chunk( $css, self::CSS_PER_ITEM ) as $ids ) {
			yield array(
				'step' => 'css',
				'ids'  => $ids,
			);
		}
		// No item when no source leaves a stylesheet out: a site without such files spends no batch on them.
		foreach ( array_chunk( $this->left_out_css( $ctx ), self::LEFT_OUT_PER_ITEM ) as $files ) {
			yield array(
				'step'  => 'left-out-css',
				'files' => $files,
			);
		}
	}

	public function process( WorkItem $item, ScanContext $ctx ): void {
		$step = (string) ( $item->payload['step'] ?? '' );
		if ( 'site' === $step || 'options' === $step ) {
			$this->safely(
				function () use ( $ctx, $step ) {
					$this->oversized_css( $ctx );
					$this->unread_stylesheets( $ctx );
					$this->options( $ctx );
					if ( 'site' === $step ) {
						// An item queued by an older version, before custom CSS had items of its own.
						$this->css_units( $ctx, null );
					}
				},
				$ctx
			);
			return;
		}
		if ( 'css' === $step ) {
			$this->safely(
				function () use ( $ctx, $item ) {
					$this->css_units( $ctx, array_map( 'intval', (array) ( $item->payload['ids'] ?? array() ) ) );
				},
				$ctx
			);
			return;
		}
		if ( 'left-out-css' === $step ) {
			$this->safely(
				function () use ( $ctx, $item ) {
					$this->left_out_files( $ctx, array_values( (array) ( $item->payload['files'] ?? array() ) ) );
				},
				$ctx
			);
			return;
		}
		$ids = array_map( 'intval', (array) ( $item->payload['ids'] ?? array() ) );
		foreach ( $ids as $n => $id ) {
			if ( 'files' === $step && $n > 0 && null !== $ctx->deadline() && $this->out_of_time( $ctx ) ) {
				// Hashing is the slow part: hand the files not read yet to a new item for the next batch.
				$ctx->queue()->push(
					$ctx->scan_id(),
					self::ID,
					array(
						'step' => 'files',
						'ids'  => array_slice( $ids, $n ),
					)
				);
				return;
			}
			$this->safely(
				function () use ( $step, $id, $ctx ) {
					if ( 'files' === $step ) {
						$this->file( (int) $id, $ctx );
					} elseif ( 'posts' === $step ) {
						$this->post( (int) $id, $ctx );
						// A batch reads hundreds of posts: do not keep each one's builder data in memory.
						wp_cache_delete( (int) $id, 'post_meta' );
					}
				},
				// A file that fails is only not listed; a post that fails may hold the one use of any file.
				'posts' === $step ? $ctx : null
			);
		}
	}

	/**
	 * One item per batch: an item is already a chunk of files, posts or styles.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function batch_size( ScanContext $ctx ): int {
		return 1;
	}

	/**
	 * Processes items. Past the deadline an item is left queued unless the batch must finish something, and
	 * a files item stops after the file it is on (see process()), so a batch ends near the deadline.
	 *
	 * @param WorkItem[]  $items Items, oldest first.
	 * @param ScanContext $ctx   Context.
	 * @return int[] Ids of unfinished items.
	 */
	public function process_batch( array $items, ScanContext $ctx ): array {
		$left = array();
		$done = false;
		foreach ( $items as $item ) {
			if ( ( $done || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				$left[] = (int) $item->id;
				continue;
			}
			$this->process( $item, $ctx );
			$done = true;
		}
		return $left;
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
	 * One finalize step, until the batch deadline. First the file pass: unused, oversized and missing alt
	 * findings for the media assets after the cursor, a chunk at a time, with usage counts summed in SQL and
	 * usage rows read only for files that get a finding. Then the duplicate pass: groups of files with the same
	 * hash, found by a GROUP BY in SQL, a chunk of groups at a time.
	 *
	 * The cursor is 0 to start, the last media asset id handled while in the file pass, and -(n + 1) once the
	 * file pass is done and n hash groups have been handled.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped.
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int {
		$handled = 0;
		while ( $cursor >= 0 ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				return $cursor;
			}
			++$handled;
			$next   = $this->file_findings( $ctx, $cursor );
			$cursor = null === $next ? -1 : $next;
		}
		while ( true ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				return $cursor;
			}
			++$handled;
			$done = -$cursor - 1;
			$read = $this->duplicate_findings( $ctx, $done );
			if ( $read < $this->duplicate_chunk ) {
				$this->report_unread( $ctx );
				if ( array() !== self::unread_css( $ctx->assets(), $ctx->scan_id() ) ) {
					// No file was listed as unused: the files listed before are not resolved (see ScanContext::UNREAD).
					$ctx->declare_incomplete( self::ID, ScanContext::UNREAD );
				}
				return null;
			}
			$cursor = -( $done + $read ) - 1;
		}
	}

	/**
	 * One notice when the scan could not read something to the end, so the Media area says why no file is
	 * listed as unused. Nothing when everything was read. The sentence fits what was not read: things with a
	 * name (a stylesheet, the code of a page) are named, and posts, settings or styles that could not be read
	 * at all (the entry CONTENT_KEY) get words of their own, since they are no one thing to read "all of".
	 * A replayed step reports the same finding again,
	 * which the finding's fingerprint drops. The key names the set of unread sources, so the finding about
	 * other CSS, in a later scan, is a new one: ignoring this one does not hide it.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function report_unread( ScanContext $ctx ): void {
		$named = self::unread( $ctx->assets(), $ctx->scan_id() );
		if ( array() === $named ) {
			return;
		}
		$ids = array_map( 'strval', array_keys( $named ) );
		sort( $ids );
		$units   = array_values( $named );
		$content = isset( $named[ self::CONTENT_KEY ] );
		unset( $named[ self::CONTENT_KEY ] );
		$names = self::name_list( array_values( $named ) );
		if ( ! $content ) {
			/* translators: %s: names of what was not read, such as a theme stylesheet or "the code in Home". */
			$title = sprintf( __( 'Unused files are not listed: Strata could not read all of %s', 'strata-site-audit' ), $names );
		} elseif ( '' === $names ) {
			$title = __( 'Unused files are not listed: Strata could not read part of the site content', 'strata-site-audit' );
		} else {
			/* translators: %s: names of what was not read, such as a theme stylesheet or "the code in Home". */
			$title = sprintf( __( 'Unused files are not listed: Strata could not read part of the site content and all of %s', 'strata-site-audit' ), $names );
		}
		$shown = self::name_list( $units );
		$ctx->report(
			new Finding(
				self::ID,
				'unread-media-css',
				'notice',
				$title,
				array(
					'key'         => 'unread-css:' . sha1( implode( "\n", $ids ) ),
					'label'       => $shown,
					'units'       => $units,
					'explanation' => __( 'A file used only there would look unused. Until Strata can read all of it, it reports no file as unused and moves none to the trash.', 'strata-site-audit' ),
				),
				null,
				null,
				count( $units )
			)
		);
	}

	/**
	 * The first three names of a list, and how many more there are: "a.css, b.css, c.css and 2 more".
	 *
	 * @param string[] $names Names.
	 */
	private static function name_list( array $names ): string {
		$shown = implode( ', ', array_slice( $names, 0, 3 ) );
		$more  = count( $names ) - 3;
		if ( $more > 0 ) {
			/* translators: 1: names of what was not read, such as stylesheets, 2: number of further ones. */
			$shown = sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'strata-site-audit' ), $shown, $more );
		}
		return $shown;
	}

	/** @var int Media assets per chunk of the file pass. */
	protected $finalize_chunk = 500;

	/** @var int Hash groups per chunk of the duplicate pass. */
	protected $duplicate_chunk = 100;

	/**
	 * Whether the batch deadline has passed.
	 *
	 * @param ScanContext $ctx Context.
	 */
	protected function out_of_time( ScanContext $ctx ): bool {
		$deadline = $ctx->deadline();
		return null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * Unused, oversized and missing alt findings for one chunk of media assets. Returns the last asset id
	 * handled, or null when no asset is left.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param int         $after Last asset id handled.
	 */
	private function file_findings( ScanContext $ctx, int $after ): ?int {
		$assets = $ctx->assets()->page_by_kind( $ctx->scan_id(), 'media', $after, $this->finalize_chunk );
		if ( array() === $assets ) {
			return null;
		}
		$ids     = array_map(
			static function ( Asset $a ): int {
				return (int) $a->id;
			},
			$assets
		);
		$summary = $ctx->assets()->usage_summary_of( $ids );
		$trash   = TrashMediaFixer::trash_days() > 0;
		$report  = array(); // Asset id => array( oversized, uses needing alt, pages a half done image is left on ).
		$scan    = $ctx->scan_id();
		// A page builder Strata cannot read may show a file no other place names: the finding stays, marked as
		// not verified and with the builders named, and the trash is held back (TrashMediaFixer, LiveMediaUse::held()).
		$builders = \Strata\Analysis\UnreadBuilders::active();
		$doubt    = array() === $builders ? array() : array(
			'confidence'      => \Strata\Analysis\Confidence::UNVERIFIED,
			'unread_builders' => $builders,
		);
		if ( ! isset( $this->unread[ $scan ] ) ) {
			$this->hold_when_incomplete( $ctx );
			// Also held back when the record of what was not read could not be written (see mark_unread()).
			$this->unread[ $scan ] = ! empty( $this->unread[ $scan ] ) || array() !== self::unread_css( $ctx->assets(), $scan );
		}
		foreach ( $assets as $asset ) {
			$m    = $asset->meta;
			$uses = $summary[ (int) $asset->id ] ?? null;
			if ( null === $uses && $this->unread[ $scan ] ) {
				// CSS that was not read to the end may name this file: no use found is not the same as unused.
				continue;
			}
			if ( null === $uses ) {
				$ctx->report(
					new Finding(
						self::ID,
						'unused-media',
						'info',
						/* translators: %s: file name. */
						sprintf( __( 'Likely unused file: %s', 'strata-site-audit' ), wp_basename( (string) $m['file'] ) ),
						array( 'key' => 'unused:' . $m['attachment_id'] ) + $doubt + self::base( $asset, array() ),
						(int) $asset->id,
						$trash ? 'trash-media' : null
					)
				);
				continue;
			}
			if ( 0 !== strpos( (string) $m['mime'], 'image/' ) ) {
				continue;
			}
			$oversized = max( (int) $m['width'], (int) $m['height'] ) > self::MAX_PIXELS || (int) $m['bytes'] > self::MAX_BYTES;
			$alt       = $uses['needs_alt'] > 0 && '' === trim( (string) $m['alt'] );
			// A half done image: Add alt text saved the text and stopped with pages left (the mark, recorded with
			// the file), and a page still shows the image in an img tag with an empty alt. Its finding stays.
			$left = ! $alt && (int) ( $m['alt_left'] ?? 0 ) > 0 ? (int) ( $uses['alt_empty'] ?? 0 ) : 0;
			if ( $oversized || $alt || $left > 0 ) {
				$report[ (int) $asset->id ] = array( $oversized, $alt ? $uses['needs_alt'] : 0, $left );
			}
		}
		if ( array() !== $report ) {
			$usages = $ctx->assets()->usages_of( array_keys( $report ) );
			self::prime_posts( $usages );
			foreach ( $assets as $asset ) {
				if ( isset( $report[ (int) $asset->id ] ) ) {
					$this->report_file( $ctx, $asset, $usages[ (int) $asset->id ] ?? array(), $report[ (int) $asset->id ][0], $report[ (int) $asset->id ][1], $report[ (int) $asset->id ][2] );
				}
			}
		}
		return (int) end( $ids );
	}

	/**
	 * Oversized and missing alt findings for one used image.
	 *
	 * @param ScanContext $ctx       Context.
	 * @param Asset       $asset     Media asset.
	 * @param Usage[]     $usages    Its usages.
	 * @param bool        $oversized Whether it is oversized.
	 * @param int         $needing   Uses that show its alt text, when it has none; 0 otherwise.
	 * @param int         $left      Pages that show it in an img tag with an empty alt, when it is half done (it
	 *                               has alt text and the mark of a stopped Add alt text run); 0 otherwise.
	 */
	private function report_file( ScanContext $ctx, Asset $asset, array $usages, bool $oversized, int $needing, int $left = 0 ): void {
		$m    = $asset->meta;
		$base = self::base( $asset, $usages );
		// Large only where a page loads the original (or a copy over the limit): a site that shows a resized copy
		// everywhere serves no large file, and a use whose size Strata cannot see is not counted as large.
		$serves = array_filter(
			$usages,
			static function ( Usage $u ): bool {
				return ! empty( $u->context['serves_full'] );
			}
		);
		if ( $oversized && array() !== $serves ) {
			$where  = self::base( $asset, array_values( $serves ) );
			$detail = array();
			if ( max( (int) $m['width'], (int) $m['height'] ) > self::MAX_PIXELS ) {
				$detail[] = (int) $m['width'] . ' × ' . (int) $m['height'];
			}
			if ( (int) $m['bytes'] > self::MAX_BYTES ) {
				$detail[] = size_format( (int) $m['bytes'], 1 );
			}
			$ctx->report(
				new Finding(
					self::ID,
					'oversized-image',
					'notice',
					/* translators: 1: image title, 2: dimensions and/or file size. */
					sprintf( __( 'Large image: %1$s (%2$s)', 'strata-site-audit' ), $asset->label, implode( ', ', $detail ) ),
					array(
						'key'    => 'oversized:' . $m['attachment_id'],
						'width'  => (int) $m['width'],
						'height' => (int) $m['height'],
						'bytes'  => (int) $m['bytes'],
					) + $where,
					(int) $asset->id,
					null,
					count( $serves )
				)
			);
		}
		if ( $needing > 0 || $left > 0 ) {
			// The same finding in both cases (one key, so an ignored one stays ignored): `alt_left` says the
			// image has its text and these pages are still to get it.
			$ctx->report(
				new Finding(
					self::ID,
					'missing-alt',
					'notice',
					/* translators: %s: image title. */
					sprintf( __( 'Image without alt text: %s', 'strata-site-audit' ), $asset->label ),
					array( 'key' => 'alt:' . $m['attachment_id'] ) + ( $left > 0 ? array( 'alt_left' => $left ) : array() ) + $base,
					(int) $asset->id,
					'set-alt-text',
					$left > 0 ? $left : $needing
				)
			);
		}
	}

	/**
	 * Evidence every file finding carries.
	 *
	 * @param Asset   $asset  Media asset.
	 * @param Usage[] $usages Its usages.
	 * @return array<string, mixed>
	 */
	private static function base( Asset $asset, array $usages ): array {
		$m = $asset->meta;
		return array(
			'attachment_id' => (int) $m['attachment_id'],
			'label'         => $asset->label,
			'file'          => (string) $m['file'],
			'url'           => (string) $m['url'],
			'edit_url'      => (string) $m['edit_url'],
			'found_on'      => self::found_on( $usages ),
		);
	}

	/**
	 * Loads the posts behind post usages in one query, so permalinks cost no query each.
	 *
	 * @param array<int, Usage[]> $usages Usages by asset.
	 */
	private static function prime_posts( array $usages ): void {
		$posts = array();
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
	}

	/**
	 * Duplicate findings for one chunk of hash groups. Returns how many hash groups were read.
	 *
	 * @param ScanContext $ctx  Context.
	 * @param int         $done Hash groups already handled.
	 */
	private function duplicate_findings( ScanContext $ctx, int $done ): int {
		$hashes = $ctx->assets()->shared_meta_hashes( $ctx->scan_id(), 'media', $done, $this->duplicate_chunk );
		if ( array() === $hashes ) {
			return 0;
		}
		$groups = array();
		$assets = $ctx->assets()->by_meta_hashes( $ctx->scan_id(), 'media', $hashes );
		foreach ( $assets as $asset ) {
			$groups[ $asset->meta['mime'] . '|' . $asset->meta['hash'] ][] = $asset;
		}
		$groups = array_filter(
			$groups,
			static function ( array $g ): bool {
				return count( $g ) > 1; // The same bytes saved as another type are not a duplicate.
			}
		);
		if ( array() === $groups ) {
			return count( $hashes );
		}
		$ids = array();
		foreach ( $groups as $g ) {
			foreach ( $g as $asset ) {
				$ids[] = (int) $asset->id;
			}
		}
		$usages = $ctx->assets()->usages_of( $ids );
		$merge  = $this->merge_fix( $ctx );
		foreach ( $groups as $hash => $members ) {
			$group = array();
			foreach ( $members as $asset ) {
				$group[] = array(
					'asset' => $asset,
					'uses'  => $usages[ (int) $asset->id ] ?? array(),
				);
			}
			$group   = self::keep_first( $group );
			$entries = array_map( array( self::class, 'copy_entry' ), $group );
			$keep    = array_shift( $entries );
			$ctx->report(
				new Finding(
					self::ID,
					'duplicate-media',
					'notice',
					/* translators: 1: number of copies, 2: file name of the copy that is kept. */
					sprintf( _n( '%1$d copy of %2$s', '%1$d copies of %2$s', count( $group ), 'strata-site-audit' ), count( $group ), wp_basename( $keep['file'] ) ),
					array(
						'key'           => 'duplicate:' . $hash,
						'attachment_id' => $keep['id'],
						'keep'          => $keep,
						'duplicates'    => $entries,
					),
					(int) $group[0]['asset']->id,
					$merge,
					max(
						1,
						array_sum(
							array_map(
								static function ( $g ) {
									return count( $g['uses'] );
								},
								$group
							)
						)
					)
				)
			);
		}
		return count( $hashes );
	}

	/**
	 * The merge fix offered on duplicate findings, or null on Free.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function merge_fix( ScanContext $ctx ): ?string {
		/**
		 * Filters the fix types available on this site. Pro registers its fixers here, so a
		 * licensed user running the free build is not offered a fix that does not exist.
		 *
		 * @param string[] $types Fix type ids.
		 */
		$types = $ctx->features()->is_pro() ? (array) apply_filters( 'strata_fix_types', array() ) : array();
		if ( TrashMediaFixer::trash_days() > 0 && in_array( 'merge-and-trash', $types, true ) ) {
			return 'merge-and-trash';
		}
		return in_array( 'merge-duplicates', $types, true ) ? 'merge-duplicates' : null;
	}

	/**
	 * Orders a set of identical copies so the one to keep comes first: the most used copy, then the lowest
	 * attachment id. The duplicate finding, the merge fix and the Assets duplicates view all use this order.
	 *
	 * @param array<int, array{asset: Asset, uses: Usage[]}> $group Copies with their usages.
	 * @return array<int, array{asset: Asset, uses: Usage[]}>
	 */
	public static function keep_first( array $group ): array {
		usort(
			$group,
			static function ( $a, $b ) {
				return self::keep_order( (int) $a['asset']->meta['attachment_id'], count( $a['uses'] ), (int) $b['asset']->meta['attachment_id'], count( $b['uses'] ) );
			}
		);
		return $group;
	}

	/**
	 * Comparison behind keep_first(): the copy with more uses comes first, then the lower attachment id.
	 *
	 * @param int $id_a   First attachment.
	 * @param int $uses_a Its uses.
	 * @param int $id_b   Second attachment.
	 * @param int $uses_b Its uses.
	 */
	public static function keep_order( int $id_a, int $uses_a, int $id_b, int $uses_b ): int {
		$by_use = $uses_b <=> $uses_a;
		return 0 !== $by_use ? $by_use : $id_a <=> $id_b;
	}

	/**
	 * Whether an image is larger than the audit allows, in pixels or bytes.
	 *
	 * @param array<string, mixed> $meta Media asset meta.
	 */
	public static function is_oversized( array $meta ): bool {
		if ( 0 !== strpos( (string) ( $meta['mime'] ?? '' ), 'image/' ) ) {
			return false;
		}
		return max( (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ) ) > self::MAX_PIXELS || (int) ( $meta['bytes'] ?? 0 ) > self::MAX_BYTES;
	}

	/**
	 * One copy in a duplicate group.
	 *
	 * @param array{asset: Asset, uses: Usage[]} $entry Asset and its usages.
	 * @return array<string, mixed>
	 */
	private static function copy_entry( array $entry ): array {
		$m       = $entry['asset']->meta;
		$posts   = array();
		$options = array();
		foreach ( $entry['uses'] as $u ) {
			if ( 'post' === $u->object_type ) {
				$posts[] = $u->object_id;
			} elseif ( 'option' === $u->object_type ) {
				$options[] = (string) ( $u->context['name'] ?? '' );
			}
		}
		return array(
			'id'      => (int) $m['attachment_id'],
			'title'   => $entry['asset']->label,
			'file'    => (string) $m['file'],
			'url'     => (string) $m['url'],
			'posts'   => array_values( array_unique( $posts ) ),
			'options' => $options,
		);
	}

	/**
	 * Words for how a file is used.
	 *
	 * @param string $via Usage kind.
	 */
	public static function via_label( string $via ): string {
		$labels = array(
			'featured'  => __( 'featured image', 'strata-site-audit' ),
			'gallery'   => __( 'product gallery', 'strata-site-audit' ),
			'content'   => __( 'in the content', 'strata-site-audit' ),
			'elementor' => __( 'Elementor', 'strata-site-audit' ),
			'option'    => __( 'site setting', 'strata-site-audit' ),
			'css'       => __( 'custom CSS', 'strata-site-audit' ),
			'acf'       => __( 'ACF field', 'strata-site-audit' ),
		);
		return $labels[ $via ] ?? $via;
	}

	/**
	 * Drawer "Where it appears" entries for post usages.
	 *
	 * @param Usage[] $usages Usages.
	 * @return array<int, array<string, mixed>>
	 */
	private static function found_on( array $usages ): array {
		$out = array();
		foreach ( $usages as $u ) {
			if ( 'post' !== $u->object_type ) {
				continue;
			}
			$out[] = array(
				'url'     => (string) get_permalink( $u->object_id ),
				'post_id' => $u->object_id,
				'element' => implode( ', ', array_map( array( self::class, 'via_label' ), (array) ( $u->context['via'] ?? array() ) ) ),
			);
		}
		return $out;
	}

	/**
	 * One media asset for one attachment. Returns its asset id, 0 when the id is not an attachment.
	 *
	 * Hashing is the slow part and only the files items check the deadline between files, so a use found
	 * before the files item (see asset_id()) registers the file with the hash left pending, and the files
	 * item fills it in when it gets there: the duplicate pass runs after every item.
	 *
	 * @param int         $id   Attachment id.
	 * @param ScanContext $ctx  Scan.
	 * @param bool        $hash Whether to hash the file now.
	 */
	private function file( int $id, ScanContext $ctx, bool $hash = true ): int {
		if ( $id <= 0 ) {
			return 0;
		}
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return 0;
		}
		$found = $ctx->assets()->find( $ctx->scan_id(), 'media', 'attachment:' . $id );
		if ( $found ) {
			if ( $hash && ! empty( $found->meta['hash_pending'] ) ) {
				$meta = $found->meta;
				unset( $meta['hash_pending'] );
				$meta['hash'] = $this->hash( (string) get_attached_file( $id ) );
				$ctx->assets()->update_meta( (int) $found->id, $meta );
			}
			return (int) $found->id;
		}
		$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path  = (string) get_attached_file( $id );
		$meta  = wp_get_attachment_metadata( $id );
		$meta  = is_array( $meta ) ? $meta : array();
		$exist = '' !== $path && is_file( $path ) && is_readable( $path );
		$dir   = dirname( $rel );
		$sizes = array();
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$sizes[ (string) $name ] = ( '.' === $dir ? '' : $dir . '/' ) . $size['file'];
			}
		}
		$label = '' !== trim( $post->post_title ) ? $post->post_title : wp_basename( $rel );
		// The pages a stopped Add alt text run left for this image, 0 for any other. Read from the attachment
		// meta WordPress has loaded for the lines above, and only read: the scan never writes or removes it.
		$left = SetAltTextFixer::left( $id );
		return $ctx->assets()->add(
			$ctx->scan_id(),
			new Asset(
				'media',
				self::ID,
				'attachment:' . $id,
				html_entity_decode( $label, ENT_QUOTES ),
				array(
					'attachment_id' => $id,
					'mime'          => (string) $post->post_mime_type,
					'file'          => $rel,
					'width'         => (int) ( $meta['width'] ?? 0 ),
					'height'        => (int) ( $meta['height'] ?? 0 ),
					'bytes'         => $exist ? (int) filesize( $path ) : 0,
					'hash'          => $exist && $hash ? $this->hash( $path ) : '',
					'alt'           => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
					'title'         => html_entity_decode( $label, ENT_QUOTES ),
					'url'           => (string) wp_get_attachment_url( $id ),
					'edit_url'      => admin_url( 'post.php?post=' . $id . '&action=edit' ),
					'sizes'         => $sizes,
				) + ( $left > 0 ? array( 'alt_left' => $left ) : array() ) + ( $exist && ! $hash ? array( 'hash_pending' => true ) : array() )
			)
		);
	}

	/**
	 * Usages in one post: content, featured image, product gallery, Elementor data.
	 *
	 * @param int         $id  Post id.
	 * @param ScanContext $ctx Scan.
	 */
	private function post( int $id, ScanContext $ctx ): void {
		$post = get_post( $id );
		if ( ! $post ) {
			return;
		}
		$refs   = array();
		$full   = array();
		$no_alt = array();
		foreach ( self::content_refs( (string) $post->post_content, null, $full, $no_alt ) as $att => $needs_alt ) {
			self::add_ref( $refs, $att, 'content', $needs_alt, isset( $full[ $att ] ), isset( $no_alt[ $att ] ) );
		}
		self::add_ref( $refs, (int) get_post_meta( $id, '_thumbnail_id', true ), 'featured', true );
		foreach ( MediaReferences::ids_list( (string) get_post_meta( $id, '_product_image_gallery', true ) ) as $att ) {
			self::add_ref( $refs, $att, 'gallery', true );
		}
		foreach ( self::post_elementor_refs( $id ) as $att ) {
			self::add_ref( $refs, $att, 'elementor', true );
		}
		foreach ( MediaSiteUses::acf_post_ids( (array) get_post_meta( $id ) ) as $att ) {
			self::add_ref( $refs, $att, 'acf', false );
		}
		$this->record( $refs, 'post', $id, array(), $ctx );
	}

	/**
	 * The attachments some post content uses, the one definition of a content use: the scan records these,
	 * and the check made before a file is trashed asks the same question. True for a use that shows the
	 * attachment's own alt text.
	 *
	 * @param string        $html Post content.
	 * @param callable|null $keep Given a URL, whether to look up its attachment. Null looks up every URL; the
	 *                            live check skips URLs that cannot name the files it asks about.
	 * @param array<int,bool> $full   Filled with attachment id => true where an img tag loads the original file.
	 * @param array<int,bool> $no_alt Filled with attachment id => true where an img tag of it has an empty alt (or
	 *                                none): the tags Add alt text fills. A gallery shortcode needs the alt text
	 *                                too, but has no tag to fill.
	 * @return array<int,bool> Attachment id => whether a use needs its alt text.
	 */
	public static function content_refs( string $html, ?callable $keep = null, array &$full = array(), array &$no_alt = array() ): array {
		$out = array();
		foreach ( MediaReferences::from_content( $html ) as $r ) {
			if ( isset( $r['id'] ) ) {
				$att = (int) $r['id'];
			} elseif ( null === $keep || $keep( (string) $r['url'] ) ) {
				$att = MediaReferences::attachment_for_url( (string) $r['url'] );
			} else {
				continue;
			}
			if ( $att > 0 ) {
				$out[ $att ] = ( $out[ $att ] ?? false ) || false === $r['alt'];
				if ( true === ( $r['full'] ?? null ) ) {
					$full[ $att ] = true;
				}
				// Only an img tag's entries carry `full` (MediaReferences::from_content()).
				if ( false === $r['alt'] && array_key_exists( 'full', $r ) ) {
					$no_alt[ $att ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * The attachments a post's Elementor data and Elementor page settings use (a kit's settings hold the
	 * site logo and backgrounds).
	 *
	 * Builder data that is there but cannot be decoded (cut by a failed save, a bad import) still names files,
	 * and nothing can tell which of them are image controls. So every file its raw text names counts as a
	 * use (see broken_elementor_refs()): the scan records it and the check before a trash finds it, both
	 * through this method, whatever the status of the post. A wrong hit only keeps a file.
	 *
	 * @param int $id Post id.
	 * @return int[]
	 */
	public static function post_elementor_refs( int $id ): array {
		$settings = get_post_meta( $id, '_elementor_page_settings', true );
		$raw      = get_post_meta( $id, '_elementor_data', true );
		$text     = is_string( $raw ) ? $raw : '';
		$data     = is_array( $raw ) ? $raw : ( '' !== $text ? json_decode( $text, true ) : array() );
		if ( is_string( $data ) ) {
			// Data that was JSON encoded a second time decodes to the JSON text itself: decode that, as the
			// builder area does (ElementorAdapter::parse_document()). When it does not decode either, it is
			// that inner text that names the files, not the outer one with every quote and slash escaped again.
			$text = $data;
			$data = json_decode( $text, true );
		}
		$refs = is_array( $data ) ? self::elementor_refs( $data ) : self::broken_elementor_refs( $text );
		return array_values( array_unique( array_merge( $refs, is_array( $settings ) ? self::elementor_refs( $settings ) : array() ) ) );
	}

	/**
	 * The attachments the raw text of Elementor data that does not decode names: every number after `"id":`
	 * (with or without quotes), and the attachment of every address into the uploads folder, read with the
	 * slashes JSON escaped put back. An element's own id is mostly letters and digits in quotes, which is no
	 * number here; one made of digits alone is taken for a file's id, and that only keeps a file.
	 * One pass over the text for each; an address is looked up as any address in content is, once per request.
	 *
	 * @param string $raw Stored _elementor_data.
	 * @return int[]
	 */
	public static function broken_elementor_refs( string $raw ): array {
		$out = array();
		if ( preg_match_all( '/"id"\s*:\s*"?(\d{1,19})"?\s*(?=[,}\]]|$)/', $raw, $m ) ) {
			foreach ( $m[1] as $n ) {
				if ( (int) $n > 0 ) {
					$out[ (int) $n ] = true;
				}
			}
		}
		foreach ( MediaReferences::mentions( str_replace( '\/', '/', $raw ) ) as $url ) {
			$att = MediaReferences::attachment_for_url( (string) $url );
			if ( $att > 0 ) {
				$out[ $att ] = true;
			}
		}
		return array_map( 'intval', array_keys( $out ) );
	}

	/**
	 * The attachments some Elementor data uses: image controls (an id with a url beside it).
	 *
	 * @param array<mixed> $data Decoded _elementor_data.
	 * @return int[]
	 */
	public static function elementor_refs( array $data ): array {
		return array_values( array_unique( array_column( MediaReferences::from_elementor( $data ), 'id' ) ) );
	}

	/**
	 * Site-wide usages: site icon, custom logo, header image.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function options( ScanContext $ctx ): void {
		// Settings, menus, widgets, term images and ACF options: the same list the check before a trash reads.
		foreach ( MediaSiteUses::find() as $att => $places ) {
			foreach ( $places as $p ) {
				$refs = array();
				self::add_ref( $refs, (int) $att, 'option', false );
				$extra = array( 'name' => in_array( $p['name'], MediaSiteUses::SETTINGS, true ) ? $p['name'] : $p['title'] . ': ' . $p['place'] );
				$this->record(
					$refs,
					'option',
					0,
					$extra + array(
						'title' => $p['title'],
						'place' => $p['place'],
					),
					$ctx
				);
			}
		}
	}

	/**
	 * Usages in enabled custom CSS units, one unit at a time. Past the batch deadline the units of an item not
	 * read yet are handed to a new item for the next batch.
	 *
	 * The code inventory stores the first 256 KB of a unit. A longer unit is read again in full from its
	 * source, so a file named after the cut is still a use. When the source cannot give it (it is gone, or
	 * cannot be read), the unit is recorded as not read to the end (see unread_css()).
	 *
	 * @param ScanContext $ctx Scan.
	 * @param int[]|null  $ids Code unit asset ids, or null for every unit of the scan.
	 */
	private function css_units( ScanContext $ctx, ?array $ids ): void {
		$units = null === $ids ? $ctx->assets()->by_kind( $ctx->scan_id(), 'code_unit' ) : $ctx->assets()->get_many( $ids );
		foreach ( $units as $n => $unit ) {
			if ( null !== $ids && $n > 0 && $this->out_of_time( $ctx ) ) {
				$rest = array();
				foreach ( array_slice( $units, $n ) as $later ) {
					$rest[] = (int) $later->id;
				}
				$ctx->queue()->push(
					$ctx->scan_id(),
					self::ID,
					array(
						'step' => 'css',
						'ids'  => $rest,
					)
				);
				return;
			}
			if ( 'code_unit' !== $unit->kind || 'css' !== ( $unit->meta['language'] ?? '' ) || empty( $unit->meta['enabled'] ) ) {
				continue;
			}
			try {
				$this->css_unit( $ctx, $unit );
			} catch ( \Throwable $e ) {
				// Whatever failed, this unit was not read: say so, and go on with the units after it.
				$this->mark_unread( $ctx, $unit->key, $unit->label );
			}
		}
	}

	/**
	 * Usages in one enabled CSS unit.
	 *
	 * @param ScanContext $ctx  Scan.
	 * @param Asset       $unit code_unit asset.
	 */
	private function css_unit( ScanContext $ctx, Asset $unit ): void {
		$code = null;
		if ( ! empty( $unit->meta['truncated'] ) ) {
			$code = $this->whole_source( $unit );
			if ( null === $code ) {
				$this->mark_unread( $ctx, $unit->key, $unit->label );
			}
		}
		$code = $code ?? $ctx->assets()->code_of( $ctx->scan_id(), $unit->key );
		$refs = self::css_refs( $code, self::css_folder( (string) ( $unit->meta['source'] ?? $unit->source ), (string) ( $unit->meta['native_id'] ?? '' ) ) );
		unset( $code );
		$this->record( $refs, 'code', (int) $unit->id, array( 'label' => $unit->label ), $ctx );
	}

	/**
	 * The media files some CSS names in a url(): the one reading of CSS for media, for a unit and for a
	 * stylesheet that is no unit alike.
	 *
	 * @param string $code   CSS.
	 * @param string $folder See css_folder().
	 * @return array<int, array{via: string[], needs_alt: bool}> By attachment id.
	 */
	private static function css_refs( string $code, string $folder ): array {
		$refs = array();
		foreach ( MediaReferences::from_css( $code ) as $url ) {
			$url = MediaReferences::from_folder( $url, $folder );
			self::add_ref( $refs, MediaReferences::attachment_for_url( $url ), 'css', false, MediaReferences::url_serves_full( $url ) );
		}
		return $refs;
	}

	/**
	 * The stylesheets the code sources leave out as units that this scan will search for media, as queue
	 * payload: source id, the id get_unit() takes, the name for a person and the size listed. At most $left_out_files files
	 * and $left_out_bytes bytes; what is past either bound, and a source that cannot list its files, is
	 * recorded as not read, so no file is called unused on its account. No query when there is none.
	 *
	 * @param ScanContext $ctx Scan.
	 * @return array<int, array{0:string, 1:string, 2:string, 3:int}>
	 */
	private function left_out_css( ScanContext $ctx ): array {
		$take  = array();
		$bytes = 0;
		foreach ( $this->sources as $id => $source ) {
			if ( ! $source instanceof LeftOutCssSource ) {
				continue;
			}
			try {
				$files = $source->left_out_css();
			} catch ( \Throwable $e ) {
				$this->mark_unread( $ctx, $id . ':left-out', $source->label() );
				continue;
			}
			$past = array();
			foreach ( $files as $file ) {
				$size = (int) $file['bytes'];
				if ( count( $take ) >= $this->left_out_files || $bytes + $size > $this->left_out_bytes ) {
					$past[] = (string) $file['label'];
					continue;
				}
				$bytes += $size;
				$take[] = array( (string) $id, (string) $file['id'], (string) $file['label'], $size );
			}
			if ( array() !== $past ) {
				$more = count( $past ) - 1;
				/* translators: 1: names of what was not read, such as stylesheets, 2: number of further ones. */
				$this->mark_unread( $ctx, $id . ':left-out', $more > 0 ? sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'strata-site-audit' ), $past[0], $more ) : $past[0] );
			}
		}
		return $take;
	}

	/**
	 * Usages in stylesheets that are no code units, one file at a time, read again from their source. Past the
	 * batch deadline the files of an item not read yet are handed to a new item for the next batch, as for
	 * units. A file that is gone, is over its source's size cap, fails while it is read or comes back shorter
	 * or longer than it was listed is recorded as not read (see unread_css()), and the files after it are
	 * still read.
	 *
	 * @param ScanContext                 $ctx   Scan.
	 * @param array<int, array<int,mixed>> $files Payload rows of left_out_css().
	 */
	private function left_out_files( ScanContext $ctx, array $files ): void {
		foreach ( $files as $n => $file ) {
			if ( $n > 0 && $this->out_of_time( $ctx ) ) {
				$ctx->queue()->push(
					$ctx->scan_id(),
					self::ID,
					array(
						'step'  => 'left-out-css',
						'files' => array_slice( $files, $n ),
					)
				);
				return;
			}
			$file   = array_values( (array) $file );
			$source = (string) ( $file[0] ?? '' );
			$native = (string) ( $file[1] ?? '' );
			$label  = (string) ( $file[2] ?? $native );
			try {
				$unit = isset( $this->sources[ $source ] ) ? $this->sources[ $source ]->get_unit( $native ) : null;
				// A read that fails comes back empty or short, not as an error: only a file read to the size it
				// was listed with was read. (An item queued before the size was kept has none to compare.)
				if ( null === $unit || 'css' !== $unit->language || ( isset( $file[3] ) && strlen( $unit->code ) !== (int) $file[3] ) ) {
					$this->mark_unread( $ctx, $source . ':' . $native, $label );
					continue;
				}
				// No code unit stands for the file, so the use names it by its label alone.
				$this->record( self::css_refs( $unit->code, self::css_folder( $source, $native ) ), 'code', 0, array( 'label' => $label ), $ctx );
			} catch ( \Throwable $e ) {
				$this->mark_unread( $ctx, $source . ':' . $native, $label );
			}
		}
	}

	/**
	 * Records the stylesheets a code source leaves out because they are over its size cap (a theme CSS file
	 * over 1 MB): they are never units, so nothing else would know they were not read. A source that cannot
	 * say is recorded itself. Script and PHP files are not asked about: only CSS is read for media uses.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function oversized_css( ScanContext $ctx ): void {
		foreach ( $this->sources as $id => $source ) {
			if ( ! $source instanceof OversizedCodeSource ) {
				continue;
			}
			try {
				foreach ( $source->oversized( 'css' ) as $label ) {
					$this->mark_unread( $ctx, $id . ':oversized:' . $label, (string) $label );
				}
			} catch ( \Throwable $e ) {
				$this->mark_unread( $ctx, $id . ':oversized', $source->label() );
			}
		}
	}

	/**
	 * Records the stylesheets a code source lists (see StylesheetSource) that this scan does not read whole:
	 * the ones the source refuses to read (a file or a folder in a theme that is a link out of it), and the
	 * units whose stored code is not as long as the file is, which is what a read that failed or came back
	 * short leaves behind. A source that cannot list its stylesheets is recorded itself. Each is named in
	 * the notice, the first one left out first. One walk of the source's folders and, for a theme of 2000
	 * units, a few reads by key.
	 *
	 * A stylesheet that is no unit is read by left_out_files(), which checks its length there. A stylesheet
	 * that is a unit and has no row in this scan is recorded too: nothing read it.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function unread_stylesheets( ScanContext $ctx ): void {
		foreach ( $this->sources as $id => $source ) {
			if ( ! $source instanceof StylesheetSource ) {
				continue;
			}
			try {
				$sheets = $source->stylesheets();
			} catch ( \Throwable $e ) {
				$this->mark_unread( $ctx, $id . ':stylesheets', $source->label() );
				continue;
			}
			$units = array(); // Unit key => array( size listed, name for a person ).
			foreach ( $sheets as $sheet ) {
				if ( ! empty( $sheet['refused'] ) ) {
					$this->mark_unread( $ctx, $id . ':refused:' . $sheet['id'], (string) $sheet['label'] );
				} elseif ( ! empty( $sheet['unit'] ) ) {
					$units[ $id . ':' . $sheet['id'] ] = array( (int) $sheet['bytes'], (string) $sheet['label'] );
				}
			}
			foreach ( array_chunk( array_keys( $units ), 200 ) as $keys ) {
				$found = $ctx->assets()->find_ids( $ctx->scan_id(), 'code_unit', $keys );
				// A stylesheet that is a unit by every rule and has no row in this scan was read by nobody: the
				// theme was switched, or a deploy added the file, between the code step and this one.
				foreach ( array_diff( array_map( 'strval', $keys ), array_map( 'strval', array_keys( $found ) ) ) as $key ) {
					$this->mark_unread( $ctx, (string) $key, $units[ $key ][1] );
				}
				$found = array_flip( $found );
				foreach ( $ctx->assets()->get_many( array_keys( $found ) ) as $unit ) {
					$key = (string) ( $found[ (int) $unit->id ] ?? '' );
					if ( isset( $units[ $key ] ) && (int) ( $unit->meta['bytes'] ?? -1 ) !== $units[ $key ][0] ) {
						$this->mark_unread( $ctx, $unit->key, $unit->label );
					}
				}
			}
		}
	}

	/**
	 * URL path of the folder a theme stylesheet is served from, which its relative url() values start at
	 * ("/wp-content/themes/x/assets/css/" for the unit theme:parent/assets/css/main.css). '' for CSS that is
	 * not a theme file: it has no folder of its own.
	 *
	 * @param string $source    Code source id.
	 * @param string $native_id Id inside the source, "parent/assets/css/main.css".
	 */
	public static function css_folder( string $source, string $native_id ): string {
		$parts = explode( '/', $native_id, 2 );
		if ( 'theme' !== $source || 2 !== count( $parts ) ) {
			return '';
		}
		$root = 'child' === $parts[0] ? get_stylesheet_directory_uri() : get_template_directory_uri();
		$dir  = dirname( $parts[1] );
		return trailingslashit( (string) wp_parse_url( $root, PHP_URL_PATH ) ) . ( '.' === $dir ? '' : $dir . '/' );
	}

	/**
	 * The whole CSS of a unit whose stored copy was cut, read from its source as it is now. Null when the
	 * source is not registered, no longer has the unit, or cannot be read (also when the read comes back empty
	 * or shorter than the unit was when the code inventory read it).
	 *
	 * @param Asset $unit code_unit asset.
	 */
	private function whole_source( Asset $unit ): ?string {
		$source = $this->sources[ (string) ( $unit->meta['source'] ?? $unit->source ) ] ?? null;
		if ( null === $source ) {
			return null;
		}
		try {
			$live = $source->get_unit( (string) ( $unit->meta['native_id'] ?? '' ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		// The code inventory read the whole unit and recorded its length. A second read that comes back shorter
		// (or empty) is a read that failed or was cut off, not the whole CSS.
		if ( null === $live || 'css' !== $live->language || '' === $live->code || strlen( $live->code ) < (int) ( $unit->meta['bytes'] ?? 0 ) ) {
			return null;
		}
		return $live->code;
	}

	/**
	 * Records that something a file can be used from was not read to the end: a stylesheet, or (through
	 * mark_content_unread()) posts, settings or styles. The marker keeps its first name, `media_unread` with
	 * the key `css`, for both.
	 *
	 * When the record cannot be written this throws (see note_unread()), and the step it is in fails: an item
	 * is dropped by the runner, a discover step is recorded as failed. Either way the runner records the media
	 * module as incomplete, so this scan does not become the one the Media screen and the fixers read. This
	 * process is told first, so it lists no file as unused whatever becomes of the step.
	 *
	 * @param ScanContext $ctx   Scan.
	 * @param string      $key   What identifies it: a code unit key, or a name for a file that is no unit.
	 * @param string      $label Its name for a person.
	 * @throws \RuntimeException When the record cannot be written.
	 */
	private function mark_unread( ScanContext $ctx, string $key, string $label ): void {
		$this->unread[ $ctx->scan_id() ] = true;
		self::note_unread( $ctx->assets(), $ctx->scan_id(), $key, $label );
	}

	/**
	 * Adds one entry to a scan's record of CSS that was not read to the end (see unread_css()). The media scan
	 * writes it for what it reads itself. The code inventory, which runs before the media scan in the same
	 * scan, writes it for a document whose code it could not read and counts as absent: the styles that page
	 * still serves may name a file, so the media scan of that scan lists no file as unused and says why.
	 * Safe to repeat; an entry with the same key is replaced. In a scan without the media module nothing reads it.
	 *
	 * The record is what keeps a file from being called unused, so one that cannot be written (the database
	 * refused the row, or the entry) is an error, never silence: the caller must fail safe another way. The
	 * media scan lets its step fail (see mark_unread()); the code inventory holds the areas built on it.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Scan.
	 * @param string          $key     What identifies it.
	 * @param string          $label   Its name for a person.
	 * @throws \RuntimeException When the record cannot be written.
	 */
	public static function note_unread( AssetRepository $assets, int $scan_id, string $key, string $label ): void {
		$id            = $assets->find_or_add( $scan_id, new Asset( self::UNREAD_KIND, self::ID, 'css', '', array() ) );
		$marker        = $id > 0 ? $assets->get( $id ) : null;
		$units         = null === $marker ? array() : (array) ( $marker->meta['units'] ?? array() );
		$units[ $key ] = $label;
		if ( null === $marker || ! $assets->update_meta( $id, array( 'units' => $units ) ) ) {
			throw new \RuntimeException( __( 'The media scan could not save its record of what it could not read.', 'strata-site-audit' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text: the admin shows it as text.
		}
	}

	/**
	 * When the runner dropped one of this scan's media items (posts, settings or styles that were never read),
	 * or the code inventory the styles come from is incomplete, a file with no use recorded may still be in
	 * use. That is recorded where unread CSS is, so the findings, the Media screen and the trash check all hold
	 * back in the same way. Safe to repeat.
	 *
	 * When that record cannot be written either, the findings still hold back (mark_unread() tells this process
	 * before it writes), and the runner's own record of the incomplete module keeps this scan from becoming
	 * the one the Media screen and the fixers read. The last step goes on: nothing more would be gained by
	 * failing it.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function hold_when_incomplete( ScanContext $ctx ): void {
		$why = $ctx->incomplete( self::ID );
		if ( null === $why || ScanContext::UNREAD === $why ) {
			return;
		}
		try {
			$this->mark_content_unread( $ctx );
		} catch ( \RuntimeException $e ) {
			unset( $e ); // Held back above, and recorded by the runner.
		}
	}

	/**
	 * Records that a post, the site settings or a group of styles could not be read at all, where unread CSS is
	 * recorded: any file may be used only there. One entry however many fail, under CONTENT_KEY. The sentences
	 * a person reads about it are written for it (report_unread(), TrashMediaFixer::unread_message(),
	 * UseChecks); its label only stands in a list beside the names of stylesheets.
	 *
	 * @param ScanContext $ctx Scan.
	 */
	private function mark_content_unread( ScanContext $ctx ): void {
		/* translators: What a media scan could not read when it is posts, settings or styles, not one stylesheet. Shown in a list beside names of stylesheets, as in "style.css, the site content". */
		$this->mark_unread( $ctx, self::CONTENT_KEY, __( 'the site content', 'strata-site-audit' ) );
	}

	/**
	 * Labels of what a media scan could not read to the end: stylesheets, the code of a page, and "the site
	 * content" for posts, settings or styles. Any of them may name any file, so while there is one the scan
	 * reports no file as unused, and the check before a file is trashed (LiveMediaUse) keeps every file:
	 * neither says "unused" from CSS that was only partly read. One read by the asset key.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Media scan.
	 * @return string[]
	 */
	public static function unread_css( AssetRepository $assets, int $scan_id ): array {
		return array_values( self::unread( $assets, $scan_id ) );
	}

	/**
	 * The same record with what identifies each entry, for the sentences that differ by kind: the entry
	 * CONTENT_KEY is the site content, every other entry is a thing with a name. One read by the asset key.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Media scan.
	 * @return array<int|string,string> Label by what identifies the entry.
	 */
	public static function unread( AssetRepository $assets, int $scan_id ): array {
		$marker = $assets->find( $scan_id, self::UNREAD_KIND, 'css' );
		return null === $marker ? array() : array_map( 'strval', (array) ( $marker->meta['units'] ?? array() ) );
	}

	/**
	 * The theme the site runs now: the folder names of the child and parent theme (the same for a theme with
	 * no parent) and the version each declares. No query.
	 *
	 * @return array{child:string, child_version:string, parent:string, parent_version:string}
	 */
	public static function theme_now(): array {
		return array(
			'child'          => (string) get_stylesheet(),
			'child_version'  => (string) wp_get_theme( get_stylesheet() )->get( 'Version' ),
			'parent'         => (string) get_template(),
			'parent_version' => (string) wp_get_theme( get_template() )->get( 'Version' ),
		);
	}

	/**
	 * The theme a media scan read, as theme_now() gave it when the scan began, or null for a scan that did not
	 * record it (one from before this was recorded, or one that found no media). The uses a scan recorded in
	 * theme stylesheets say something about the site only while it runs that theme: the check before a file
	 * is trashed (LiveMediaUse::held()) asks. Kept as a marker asset of the scan, beside the one for unread
	 * CSS: one read by the asset key, and it is removed with the scan.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Media scan.
	 * @return array{child:string, child_version:string, parent:string, parent_version:string}|null
	 */
	public static function theme_read( AssetRepository $assets, int $scan_id ): ?array {
		$marker = $assets->find( $scan_id, self::THEME_KIND, 'theme' );
		if ( null === $marker ) {
			return null;
		}
		$out = array();
		foreach ( array( 'child', 'child_version', 'parent', 'parent_version' ) as $key ) {
			if ( ! isset( $marker->meta[ $key ] ) ) {
				return null;
			}
			$out[ $key ] = (string) $marker->meta[ $key ];
		}
		return $out;
	}

	/**
	 * Adds one reference to a per-object map, merging how it is used.
	 *
	 * @param array<int, array{via: string[], needs_alt: bool}> $refs      Map by attachment id.
	 * @param int                                               $att       Attachment id (0 is ignored).
	 * @param string                                            $via       How it is used.
	 * @param bool                                              $needs_alt Whether this use shows the attachment's alt text.
	 * @param bool                                              $full      Whether this use certainly loads the original file.
	 * @param bool                                              $alt_empty Whether this use is an img tag of the attachment with an empty alt.
	 */
	private static function add_ref( array &$refs, int $att, string $via, bool $needs_alt, bool $full = false, bool $alt_empty = false ): void {
		if ( $att <= 0 ) {
			return;
		}
		if ( ! isset( $refs[ $att ] ) ) {
			$refs[ $att ] = array(
				'via'       => array(),
				'needs_alt' => false,
				'full'      => false,
				'alt_empty' => false,
			);
		}
		$refs[ $att ]['via'][]     = $via;
		$refs[ $att ]['needs_alt'] = $refs[ $att ]['needs_alt'] || $needs_alt;
		$refs[ $att ]['full']      = $refs[ $att ]['full'] || $full;
		$refs[ $att ]['alt_empty'] = $refs[ $att ]['alt_empty'] || $alt_empty;
	}

	/**
	 * Stores one usage per attachment for one object.
	 *
	 * @param array<int, array{via: string[], needs_alt: bool, full?: bool, alt_empty?: bool}> $refs Map by attachment id.
	 * @param string                                            $object_type post, option or code.
	 * @param int                                               $object_id   Object id.
	 * @param array<string, mixed>                              $extra       Extra context.
	 * @param ScanContext                                       $ctx         Scan.
	 */
	private function record( array $refs, string $object_type, int $object_id, array $extra, ScanContext $ctx ): void {
		foreach ( $refs as $att => $r ) {
			$asset = $this->asset_id( (int) $att, $ctx );
			if ( ! $asset ) {
				continue;
			}
			$via = array_values( array_unique( $r['via'] ) );
			sort( $via );
			$ctx->assets()->add_usage(
				$ctx->scan_id(),
				new Usage(
					$asset,
					$object_type,
					$object_id,
					// `alt_empty` is stored only when true: the usage summary counts the uses that carry it.
					$extra + array(
						'via'         => $via,
						'needs_alt'   => $r['needs_alt'],
						'serves_full' => ! empty( $r['full'] ),
					) + ( ! empty( $r['alt_empty'] ) ? array( 'alt_empty' => true ) : array() )
				)
			);
		}
	}

	/**
	 * Media asset id for an attachment in this scan, 0 when it is not in the library.
	 *
	 * An attachment not registered yet is registered now. The files items run first, but one that runs out
	 * of time hands the files it did not read to a new item, and an item a killed batch charged an attempt
	 * is retried after the untried ones: both come after the posts items. A use recorded before the file is
	 * registered would otherwise be dropped in silence, and the file would show as unused or without its
	 * missing-alt finding depending on where the deadline fell, differently on every scan.
	 *
	 * @param int         $att Attachment id.
	 * @param ScanContext $ctx Scan.
	 */
	private function asset_id( int $att, ScanContext $ctx ): int {
		$key = $ctx->scan_id() . ':' . $att;
		if ( ! isset( $this->asset_ids[ $key ] ) ) {
			$id = $ctx->assets()->find_id( $ctx->scan_id(), 'media', 'attachment:' . $att );
			if ( $id <= 0 ) {
				$id = $this->file( $att, $ctx, false );
			}
			$this->asset_ids[ $key ] = $id;
		}
		return $this->asset_ids[ $key ];
	}

	/**
	 * Decoded Elementor data of a post, or an empty array.
	 *
	 * @param int $id Post id.
	 * @return array<mixed>
	 */
	public static function elementor_data( int $id ): array {
		$raw = get_post_meta( $id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Runs one unit of work; a failure on one attachment or post never stops the scan.
	 *
	 * A failure while reading what may use files (a post, the site settings, styles) is recorded when the
	 * context is given: the scan then reports no file as unused, since the use it missed could be any file's.
	 *
	 * @param callable         $work Work.
	 * @param ScanContext|null $ctx  Scan, when a failure means a use may have been missed.
	 */
	private function safely( callable $work, ?ScanContext $ctx = null ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			if ( null !== $ctx ) {
				$this->mark_content_unread( $ctx );
			}
		}
	}

	/**
	 * md5 of a file, or '' for files over the hash limit (hashing a 2 GB video
	 * would eat the batch; a file that large is never a duplicate worth merging).
	 *
	 * @param string $path Absolute path.
	 */
	private function hash( string $path ): string {
		/**
		 * Filters the largest file size, in bytes, that the media audit hashes for duplicate detection.
		 *
		 * @param int $limit Default 64 MB.
		 */
		$limit = (int) apply_filters( 'strata_media_hash_limit', self::HASH_LIMIT );
		if ( (int) filesize( $path ) > $limit ) {
			return '';
		}
		return (string) md5_file( $path );
	}
}
