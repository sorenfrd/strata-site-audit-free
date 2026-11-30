<?php
/**
 * Code inventory scanner.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\InvalidDocumentData;
use Strata\Adapters\Code\AdapterGuard;
use Strata\Analysis\CodeBlocks;
use Strata\Analysis\LibraryDetector;
use Strata\Analysis\PhpAnalyzer;
use Strata\Analysis\PhpCompat;
use Strata\Analysis\PhpSecurity;
use Strata\Analysis\TrackingDetector;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\DocumentCodeSource;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\CodeUnit;
use Strata\Domain\Finding;
use Strata\Domain\PhpFacts;
use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;

/**
 * Inventories every piece of code on the site and analyzes it without running it.
 */
class CodeInventoryScanner implements Scanner {
	const ID            = 'code-inventory';
	const MAX_CODE_META = 262144;

	/** @var CodeSourceAdapter[] */
	private $adapters = array();
	/** @var PhpAnalyzer */
	private $php;
	/** @var TrackingDetector */
	private $tracking;
	/** @var LibraryDetector */
	private $libraries;
	/** @var callable */
	private $deprecated_provider;
	/** @var array<string,true>|null */
	private $deprecated = null;
	/** @var array<int,bool> Whether the builder inventory is part of a scan, by scan id. */
	private $with_builder = array();

	/**
	 * @param CodeSourceAdapter[] $adapters            Sources.
	 * @param PhpAnalyzer         $php                 Analyzer.
	 * @param TrackingDetector    $tracking            Tracking detector.
	 * @param LibraryDetector     $libraries           Library detector.
	 * @param callable|null       $deprecated_provider fn(): string[] deprecated function names.
	 */
	public function __construct( array $adapters, PhpAnalyzer $php, TrackingDetector $tracking, LibraryDetector $libraries, ?callable $deprecated_provider = null ) {
		foreach ( $adapters as $a ) {
			$this->adapters[ $a->id() ] = $a;
		}
		$this->php                 = $php;
		$this->tracking            = $tracking;
		$this->libraries           = $libraries;
		$this->deprecated_provider = $deprecated_provider ?? array( $this, 'wordpress_deprecated' );
	}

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
	 * The registered sources.
	 *
	 * @return CodeSourceAdapter[]
	 */
	public function adapters(): array {
		return $this->adapters;
	}

	/**
	 * One item per unit of every active, readable source; one per document for a DocumentCodeSource.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		foreach ( $this->adapters as $id => $adapter ) {
			$error = null;
			$ids   = AdapterGuard::run(
				$adapter,
				static function () use ( $adapter ) {
					if ( ! $adapter->is_active() ) {
						return null;
					}
					$ids = array();
					if ( $adapter instanceof DocumentCodeSource ) {
						// One item per document, listed without reading it; process() reads each once.
						foreach ( $adapter->list_document_ids() as $document ) {
							$ids[] = array( 'document' => (string) $document );
						}
						return $ids;
					}
					foreach ( $adapter->list_units() as $unit ) {
						$ids[] = array( 'unit_id' => $unit->id );
					}
					return $ids;
				},
				static function ( string $reason ) use ( &$error ) {
					$error = $reason;
				}
			);
			if ( null !== $error ) {
				$this->unreadable( $ctx, (string) $id, $error );
				$ctx->report(
					new Finding(
						self::ID,
						'scan-error',
						'info',
						/* translators: %s: name of a page, or of a code source such as "Elementor custom CSS". */
						sprintf( __( 'Code could not be read: %s', 'strata-site-audit' ), $adapter->label() ),
						array(
							'key'     => self::ID . ':' . $id,
							'source'  => (string) $id,
							'message' => $error,
						)
					)
				);
				continue;
			}
			if ( null === $ids ) {
				continue;
			}
			$ctx->set_source_status( $id, 'ok' );
			foreach ( $ids as $what ) {
				yield array( 'source' => $id ) + $what;
			}
		}
	}

	/**
	 * Analyzes one unit, or every unit of one document.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
		$source = (string) ( $item->payload['source'] ?? '' );
		if ( isset( $item->payload['document'] ) ) {
			$adapter = $this->adapters[ $source ] ?? null;
			if ( $adapter instanceof DocumentCodeSource ) {
				$document = (string) $item->payload['document'];
				$failure  = $this->process_units( $adapter->units_of_document( $document ), $ctx );
				if ( null !== $failure ) {
					$this->unread_document( $ctx, $source, $document, $failure );
				}
				if ( ctype_digit( $document ) ) {
					// A batch reads hundreds of documents: do not keep each one's builder data in memory.
					wp_cache_delete( (int) $document, 'post_meta' );
				}
			}
			return;
		}
		$unit = $this->find_unit( $source, (string) ( $item->payload['unit_id'] ?? '' ) );
		if ( null !== $unit ) {
			$this->process_unit( $unit, $ctx );
		}
	}

	/**
	 * Analyzes the units a source gives for one document, until the source says it cannot read the document.
	 * Only the source's own reading is guarded: an error while a unit is analyzed fails the item as before.
	 *
	 * @param iterable<CodeUnit> $units Units, read lazily.
	 * @param ScanContext        $ctx   Context.
	 * @return \UnexpectedValueException|null What the source threw, or null when it gave every unit.
	 */
	private function process_units( iterable $units, ScanContext $ctx ): ?\UnexpectedValueException {
		$it = is_array( $units ) ? new \ArrayIterator( $units ) : new \IteratorIterator( $units );
		try {
			$it->rewind();
		} catch ( \UnexpectedValueException $e ) {
			return $e;
		}
		while ( $it->valid() ) {
			$this->process_unit( $it->current(), $ctx );
			try {
				$it->next();
			} catch ( \UnexpectedValueException $e ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * A document a source could not read. Reading it again gives the same answer, so the item is not left to
	 * fail and be retried; the page is named instead, in one scan-error finding however many sources read the
	 * document. When the builder inventory is part of the scan it reads the same data, fails the same way and
	 * names the page itself (BuilderInventoryScanner::process_elementor()), so no second row is written here
	 * and the list of all issues names the page once.
	 *
	 * What follows depends on the cause:
	 * - The data is not valid at all (InvalidDocumentData): the builder cannot render it either, so its code
	 *   counts as absent. The code inventory is complete and nothing is held back. A cached stylesheet may
	 *   still serve the old CSS, so the media scan is told there is CSS it could not read
	 *   (MediaScanner::note_unread()) and calls no file unused on this page's account. When that note cannot
	 *   be written, the document is treated as the next case is.
	 * - The data is there but could not be read (too large): its code is not known to be gone, so the source
	 *   is unreadable and the code inventory incomplete (see unreadable()).
	 *
	 * @param ScanContext               $ctx      Context.
	 * @param string                    $source   Source id.
	 * @param string                    $document Document id from the source; a post id for the sources there are.
	 * @param \UnexpectedValueException $failure  What the source threw.
	 */
	private function unread_document( ScanContext $ctx, string $source, string $document, \UnexpectedValueException $failure ): void {
		$post_id = ctype_digit( $document ) ? (int) $document : 0;
		$title   = $post_id > 0 ? html_entity_decode( get_the_title( $post_id ), ENT_QUOTES ) : '';
		$title   = '' === $title ? '#' . $document : $title;
		if ( ! $this->with_builder( $ctx ) ) {
			$ctx->report(
				new Finding(
					self::ID,
					'scan-error',
					'info',
					/* translators: %s: name of a page, or of a code source such as "Elementor custom CSS". */
					sprintf( __( 'Code could not be read: %s', 'strata-site-audit' ), $title ),
					array(
						'key'      => self::ID . ':document:' . $document,
						'post_id'  => $post_id,
						'message'  => $failure->getMessage(),
						'edit_url' => $post_id > 0 ? admin_url( 'post.php?post=' . $post_id . '&action=' . ( 0 === strpos( $source, 'elementor' ) ? 'elementor' : 'edit' ) ) : null,
					)
				)
			);
		}
		if ( $failure instanceof InvalidDocumentData ) {
			// Its code is absent from what a visitor gets only where a visitor can get the page at all. Elementor
			// writes no stylesheet into a public page for a draft, a pending, a scheduled or a private post, or
			// for a template that is not published (a published template is put into public pages and counts).
			// Such a page is named by its note; it does not keep every file of the library from being judged.
			if ( $post_id > 0 && ! is_post_status_viewable( get_post_status( $post_id ) ) ) {
				return;
			}
			try {
				/* translators: Stands where the name of a stylesheet goes, as in "Strata could not read all of the code in Home". %s: page title. */
				MediaScanner::note_unread( $ctx->assets(), $ctx->scan_id(), 'code-document:' . $document, sprintf( __( 'the code in %s', 'strata-site-audit' ), $title ) );
				return;
			} catch ( \RuntimeException $e ) {
				// The media scan could not be told. Nothing else would keep it from calling a file unused on this
				// page's account, so the document takes the stricter path below, with the reason about the page:
				// the runner holds media, and the other areas built on the code, on their earlier results.
				unset( $e );
			}
		}
		$this->unreadable( $ctx, $source, $failure->getMessage() );
	}

	/**
	 * Whether the builder inventory is part of the scan. One read of the scan row per scan and request.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function with_builder( ScanContext $ctx ): bool {
		$scan_id = $ctx->scan_id();
		if ( ! isset( $this->with_builder[ $scan_id ] ) ) {
			$scan                           = \Strata\Core\Plugin::container()->get( 'scans' )->get( $scan_id );
			$this->with_builder             = array();
			$this->with_builder[ $scan_id ] = $scan && in_array( BuilderInventoryScanner::ID, (array) $scan['modules'], true );
		}
		return $this->with_builder[ $scan_id ];
	}

	/**
	 * Records that a source could not list its units, or could not read a document whose data is there. The
	 * units it did not give are missing from this scan, so the code inventory is incomplete (ScanContext::UNREAD): its
	 * own results are shown and nothing it no longer lists counts as resolved, and the runner holds every area
	 * built on it (CSS, conflicts, media and, in Pro, unused selectors and plugin usage) on its earlier
	 * results until the source reads again (ScanRunner::inherit_incomplete()). Otherwise a stylesheet that
	 * was not listed would make its findings read as resolved and the files it names as unused.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param string      $source Source id.
	 * @param string      $reason Why, as the source said it.
	 */
	private function unreadable( ScanContext $ctx, string $source, string $reason ): void {
		$ctx->set_source_status( $source, 'unreadable: ' . $reason );
		$ctx->declare_incomplete( self::ID, ScanContext::UNREAD );
	}

	/**
	 * Analyzes one unit and stores it with its source text.
	 *
	 * @param CodeUnit    $unit Unit.
	 * @param ScanContext $ctx  Context.
	 */
	private function process_unit( CodeUnit $unit, ScanContext $ctx ): void {
		$facts     = 'php' === $unit->language ? $this->php->analyze( $unit->code, null !== $unit->file ) : null;
		$tracking  = 'css' === $unit->language ? array() : $this->tracking->detect( $unit->code );
		$libraries = 'css' === $unit->language ? array() : $this->libraries->detect( 'php' === $unit->language ? '' : $unit->code, null === $facts ? array() : $facts->enqueues, (string) $unit->language );
		$meta      = array(
			'source'     => $unit->source,
			'native_id'  => $unit->native_id(),
			'language'   => $unit->language,
			'location'   => $unit->location,
			'enabled'    => $unit->enabled,
			'priority'   => $unit->priority,
			'edit_url'   => $unit->edit_url,
			'file'       => $unit->file,
			'toggleable' => $unit->toggleable,
			'facts'      => null === $facts ? null : $facts->to_array(),
			'tracking'   => $this->with_blocks( $unit, $tracking, 'id', $facts ),
			'libraries'  => $this->with_blocks( $unit, $libraries, 'src', $facts ),
			'lines'      => substr_count( $unit->code, "\n" ) + 1,
			'bytes'      => strlen( $unit->code ),
			'truncated'  => strlen( $unit->code ) > self::MAX_CODE_META,
			'code_hash'  => CodeBlocks::hash( $unit->code ),
		);
		$asset_id  = $ctx->assets()->add( $ctx->scan_id(), new Asset( 'code_unit', $unit->source, $unit->id, $unit->label, $meta ) );
		// The source text goes in a companion asset: lists of units (the Code screen, finalize passes)
		// never load it, and the drawer or a scanner fetches it for one unit at a time.
		$ctx->assets()->add(
			$ctx->scan_id(),
			new Asset(
				'code_source',
				$unit->source,
				$unit->id,
				$unit->label,
				array(
					'code'      => strlen( $unit->code ) > self::MAX_CODE_META ? substr( $unit->code, 0, self::MAX_CODE_META ) : $unit->code,
					'truncated' => strlen( $unit->code ) > self::MAX_CODE_META,
				)
			)
		);
		$this->report_unit( $unit, $facts, $asset_id, $ctx );
	}

	/**
	 * Tracking tags or libraries with the lines that load each one: in HTML, the script, noscript, iframe or
	 * link elements that hold it (one block when they sit together); in PHP, the enqueue statement of a
	 * library. 0 when the lines are shared with other code or cannot be told.
	 *
	 * @param CodeUnit                       $unit   Unit.
	 * @param array<int,array<string,mixed>> $hits   Detected tags or libraries.
	 * @param string                         $needle Key of the text to look for: id for tags, src for libraries.
	 * @param PhpFacts|null                  $facts  Facts of a PHP unit.
	 * @return array<int,array<string,mixed>>
	 */
	private function with_blocks( CodeUnit $unit, array $hits, string $needle, ?PhpFacts $facts ): array {
		foreach ( $hits as $i => $hit ) {
			$block = array( 0, 0 );
			$text  = (string) ( $hit[ $needle ] ?? '' );
			if ( 'html' === $unit->language ) {
				$block = CodeBlocks::html_block( $unit->code, $text );
			} elseif ( null !== $facts && 'src' === $needle && '' !== $text ) {
				foreach ( $facts->enqueues as $e ) {
					if ( (string) ( $e['src'] ?? '' ) === $text ) {
						$block = array( (int) ( $e['start_line'] ?? 0 ), (int) ( $e['end_line'] ?? 0 ) );
						break;
					}
				}
			}
			$hits[ $i ]['start_line'] = $block[0];
			$hits[ $i ]['end_line']   = $block[1];
		}
		return $hits;
	}

	/**
	 * The block of the first entry, as top-level evidence keys, when it has one.
	 *
	 * @param array<int,array<string,mixed>> $entries Entries with start_line and end_line.
	 * @return array<string,int>
	 */
	private static function first_block( array $entries ): array {
		$first = reset( $entries );
		if ( ! is_array( $first ) || empty( $first['start_line'] ) ) {
			return array();
		}
		return array(
			'start_line' => (int) $first['start_line'],
			'end_line'   => (int) $first['end_line'],
		);
	}

	/**
	 * Nothing cross-unit here; conflicts run later. The one site-wide check: the PHP the site runs.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$running = $this->php->php_version();
		$status  = PhpSecurity::status( $running );
		if ( null === $status ) {
			return;
		}
		$version = PhpSecurity::label( $running );
		$ctx->report(
			new Finding(
				self::ID,
				'php-security',
				'critical',
				'unsupported' === $status['state']
					/* translators: %s: PHP version the site runs, such as 8.1.27. */
					? sprintf( __( 'This site runs PHP %s, which no longer gets security fixes from PHP', 'strata-site-audit' ), $version )
					/* translators: %s: PHP version the site runs, such as 8.3.30. */
					: sprintf( __( 'This site runs PHP %s, which may lack critical security fixes', 'strata-site-audit' ), $version ),
				array(
					'key'         => 'php-security:' . PhpSecurity::RELEASED,
					'php_state'   => $status['state'],
					'php_running' => $version,
					'php_fixed'   => $status['fixed'],
					'advisory'    => PhpSecurity::ADVISORY,
				)
			)
		);
	}

	/**
	 * Finds one unit through its adapter's direct lookup; nothing here lists every unit.
	 *
	 * @param string $source  Source id.
	 * @param string $unit_id Unit id.
	 */
	public function find_unit( string $source, string $unit_id ): ?CodeUnit {
		$adapter = $this->adapters[ $source ] ?? null;
		if ( null === $adapter ) {
			return null;
		}
		return $adapter->get_unit( substr( $unit_id, strlen( $source ) + 1 ) );
	}

	/**
	 * Per-unit findings.
	 *
	 * @param CodeUnit                     $unit     Unit.
	 * @param \Strata\Domain\PhpFacts|null $facts    Facts.
	 * @param int                          $asset_id Asset.
	 * @param ScanContext                  $ctx      Context.
	 */
	private function report_unit( CodeUnit $unit, $facts, int $asset_id, ScanContext $ctx ): void {
		$base = array(
			'key'       => $unit->id,
			'unit_id'   => $unit->id,
			'label'     => $unit->label,
			'source'    => $unit->source,
			'file'      => $unit->file,
			'edit_url'  => $unit->edit_url,
			'code_hash' => CodeBlocks::hash( $unit->code ),
		);
		if ( null !== $facts && null !== $facts->parse_error ) {
			$ctx->report(
				new Finding(
					self::ID,
					'php-syntax-error',
					$unit->enabled ? 'critical' : 'notice',
					/* translators: %s: code label. */
					sprintf( __( 'PHP syntax error in %s', 'strata-site-audit' ), $unit->label ),
					$base + array(
						'line'    => (int) $facts->parse_error['line'],
						'message' => (string) $facts->parse_error['message'],
					) + ( empty( $facts->parse_error['older_php'] ) ? array() : array(
						'older_php'   => true,
						'php_running' => PhpCompat::label( $this->php->php_version() ),
					) ),
					$asset_id
				)
			);
		}
		if ( null !== $facts && array() !== $facts->risky ) {
			$ctx->report(
				new Finding(
					self::ID,
					'risky-code',
					'warning',
					/* translators: %s: code label. */
					sprintf( __( 'Code worth reviewing in %s', 'strata-site-audit' ), $unit->label ),
					$base + array(
						'risky' => $facts->risky,
						'line'  => (int) $facts->risky[0]['line'],
					) + self::first_block( $facts->risky ),
					$asset_id
				)
			);
		}
		if ( null !== $facts ) {
			$deprecated = $this->deprecated();
			$hits       = array();
			foreach ( $facts->calls as $call ) {
				if ( isset( $deprecated[ strtolower( $call['name'] ) ] ) ) {
					$hits[] = $call;
				}
			}
			if ( $hits ) {
				$ctx->report(
					new Finding(
						self::ID,
						'deprecated-function',
						'notice',
						/* translators: %s: code label. */
						sprintf( __( 'Deprecated WordPress functions in %s', 'strata-site-audit' ), $unit->label ),
						$base + array(
							'calls' => $hits,
							'line'  => (int) $hits[0]['line'],
						) + self::first_block( $hits ),
						$asset_id,
						null,
						count( $hits )
					)
				);
			}
		}
		if ( null !== $facts ) {
			$this->report_compat( $unit, $facts, $base, $asset_id, $ctx );
		}
		if ( ! $unit->enabled && $unit->toggleable ) {
			$ctx->report(
				new Finding(
					self::ID,
					'disabled-snippet',
					'info',
					/* translators: %s: code label. */
					sprintf( __( 'Inactive snippet: %s', 'strata-site-audit' ), $unit->label ),
					$base,
					$asset_id
				)
			);
		}
	}

	/**
	 * Code that breaks on, or warns on, a newer PHP than the code was written for.
	 *
	 * @param CodeUnit             $unit     Unit.
	 * @param PhpFacts             $facts    Facts.
	 * @param array<string,mixed>  $base     Shared evidence.
	 * @param int                  $asset_id Asset.
	 * @param ScanContext          $ctx      Context.
	 */
	private function report_compat( CodeUnit $unit, PhpFacts $facts, array $base, int $asset_id, ScanContext $ctx ): void {
		$running = $this->php->php_version();
		$groups  = array(
			'removed'    => array(),
			'deprecated' => array(),
		);
		foreach ( PhpCompat::items( $facts ) as $item ) {
			// A polyfill defined elsewhere makes a removed function safe on the PHP that has dropped it.
			if ( 'removed' === $item['kind'] && 'function' === $item['check'] && PhpCompat::applies( $item['php'], $running ) && function_exists( $item['name'] ) ) {
				continue;
			}
			$groups[ $item['kind'] ][] = $item;
		}
		foreach ( $groups as $kind => $items ) {
			if ( array() === $items ) {
				continue;
			}
			$from = $items[0]['php'];
			foreach ( $items as $item ) {
				if ( PhpCompat::version_id( $item['php'] ) < PhpCompat::version_id( $from ) ) {
					$from = $item['php'];
				}
			}
			$shown = array();
			foreach ( array_slice( $items, 0, 20 ) as $item ) {
				$block   = self::compat_block( $facts, $item );
				$shown[] = array(
					'check'      => $item['check'],
					'php'        => $item['php'],
					'line'       => $item['line'],
					'name'       => $item['name'],
					'start_line' => $block[0],
					'end_line'   => $block[1],
				);
			}
			$removed = 'removed' === $kind;
			$ctx->report(
				new Finding(
					self::ID,
					$removed ? 'php-removed' : 'php-deprecated',
					PhpCompat::severity( $items, $running, $unit->enabled ),
					$removed
						/* translators: 1: PHP version, 2: code label. */
						? sprintf( __( 'Code that breaks on PHP %1$s and later in %2$s', 'strata-site-audit' ), $from, $unit->label )
						/* translators: 1: PHP version, 2: code label. */
						: sprintf( __( 'Code that PHP %1$s and later warn about in %2$s', 'strata-site-audit' ), $from, $unit->label ),
					$base + array(
						'items'       => $shown,
						'line'        => $shown[0]['line'],
						'php_running' => PhpCompat::label( $running ),
						'php_from'    => $from,
					) + self::first_block( $shown ),
					$asset_id,
					null,
					count( $items )
				)
			);
		}
	}

	/**
	 * Lines of the statement a compat item points at, from the analyzer's own entry for it.
	 *
	 * @param PhpFacts             $facts Facts.
	 * @param array<string,mixed> $item  Item from PhpCompat::items().
	 * @return array{0:int,1:int}
	 */
	private static function compat_block( PhpFacts $facts, array $item ): array {
		foreach ( $facts->compat as $c ) {
			if ( $c['check'] === $item['check'] && (int) $c['line'] === (int) $item['line'] && $c['name'] === $item['name'] ) {
				return array( (int) ( $c['start_line'] ?? 0 ), (int) ( $c['end_line'] ?? 0 ) );
			}
		}
		return array( 0, 0 );
	}

	/**
	 * Deprecated function names as a set.
	 *
	 * @return array<string,true>
	 */
	private function deprecated(): array {
		if ( null === $this->deprecated ) {
			$this->deprecated = array();
			foreach ( (array) ( $this->deprecated_provider )() as $name ) {
				$this->deprecated[ strtolower( (string) $name ) ] = true;
			}
		}
		return $this->deprecated;
	}

	/**
	 * Functions defined in WordPress's deprecated files, cached per WordPress version.
	 *
	 * @return string[]
	 */
	public function wordpress_deprecated(): array {
		global $wp_version;
		$key    = 'strata_deprecated_' . md5( (string) $wp_version );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$names = array();
		foreach ( array( 'deprecated.php', 'pluggable-deprecated.php', 'ms-deprecated.php' ) as $file ) {
			$path = ABSPATH . WPINC . '/' . $file;
			if ( ! is_readable( $path ) ) {
				continue;
			}
			foreach ( $this->php->analyze( (string) file_get_contents( $path ), true )->functions as $fn ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- core file.
				$names[] = strtolower( $fn['name'] );
			}
		}
		set_transient( $key, $names, WEEK_IN_SECONDS );
		return $names;
	}
}
