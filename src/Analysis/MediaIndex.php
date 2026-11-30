<?php
/**
 * A light index of one scan's media: what each file is used for, and which files are identical.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Repository\AssetRepository;
use Strata\Scanners\MediaScanner;

/**
 * Built from the scan's media assets and usage rows, never from the live site, so it answers
 * "what did the scan record" and the caller adds whatever must be read live. A scan never changes
 * once it is done, so the index is kept per scan id for the request and in transients, stored in pieces
 * no object cache refuses, with a small summary beside it for the media counts.
 */
final class MediaIndex {
	const TRANSIENT = 'strata_media_index2_';

	/** Where the summary the media counts read is stored, per scan. */
	const SUMMARY = 'strata_media_summary2_';

	/**
	 * Largest piece stored under one cache key. A big site's index runs to megabytes, and object caches such
	 * as Memcached refuse values over 1 MB, which would build the index again on every request. Tests lower it.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int
	 */
	public static $piece_bytes = 500000;

	/**
	 * Summaries loaded in this request, by scan id.
	 *
	 * @var array<int, array<string,mixed>>
	 */
	private static $summaries = array();

	/** Assets read per query while building. */
	const CHUNK = 500;

	/**
	 * Indexes built or loaded in this request, by scan id.
	 *
	 * @var array<int, self>
	 */
	private static $memory = array();

	/**
	 * One entry per media asset, by asset id, ordered by label.
	 *
	 * @var array<int, array{asset_id:int, att:int, label:string, file:string, mime:string, uses:int, unused?:bool, needs_alt:bool, oversized:bool, group:string}>
	 */
	private $entries;

	/**
	 * Identical files, by group key: attachment ids with the copy to keep first.
	 *
	 * @var array<string, array{hash:string, keep:int, atts:int[], asset_ids:int[]}>
	 */
	private $groups;

	/**
	 * Use for_scan().
	 *
	 * @param array<int, array<string,mixed>>  $entries Entries.
	 * @param array<string, array<string,mixed>> $groups  Groups.
	 */
	private function __construct( array $entries, array $groups ) {
		$this->entries = $entries;
		$this->groups  = $groups;
	}

	/**
	 * The index of a scan: from this request, else from the transient, else built.
	 *
	 * @param AssetRepository $assets Assets.
	 * @param int             $scan   Scan id.
	 */
	public static function for_scan( AssetRepository $assets, int $scan ): self {
		if ( isset( self::$memory[ $scan ] ) ) {
			return self::$memory[ $scan ];
		}
		$stored = self::load( self::TRANSIENT . $scan );
		if ( is_array( $stored ) && isset( $stored['entries'], $stored['groups'] ) ) {
			self::$memory[ $scan ] = new self( $stored['entries'], $stored['groups'] );
			return self::$memory[ $scan ];
		}
		$built = self::build( $assets, $scan );
		self::store(
			self::TRANSIENT . $scan,
			array(
				'entries' => $built->entries,
				'groups'  => $built->groups,
			)
		);
		self::$summaries[ $scan ] = $built->summary();
		self::store( self::SUMMARY . $scan, self::$summaries[ $scan ] );
		self::$memory[ $scan ] = $built;
		return $built;
	}

	/**
	 * What the media counts need from a scan, without loading the whole index: totals that never change for
	 * a finished scan, and the attachments of the two filters the live site can change (by asset id).
	 *
	 * @param AssetRepository $assets Assets.
	 * @param int             $scan   Scan id.
	 * @return array{all:int, oversized:int, duplicates:int, unused:array<int,int>, no_alt:array<int,int>}
	 */
	public static function summary_for_scan( AssetRepository $assets, int $scan ): array {
		if ( ! isset( self::$summaries[ $scan ] ) ) {
			$stored                   = self::load( self::SUMMARY . $scan );
			self::$summaries[ $scan ] = is_array( $stored ) && isset( $stored['all'], $stored['unused'], $stored['no_alt'] ) ? $stored : self::for_scan( $assets, $scan )->summary();
		}
		/** @var array{all:int, oversized:int, duplicates:int, unused:array<int,int>, no_alt:array<int,int>} */
		return self::$summaries[ $scan ];
	}

	/**
	 * Whether the scan classes a file as unused: the one rule behind the Unused filter, its count and the
	 * label on a row. No use recorded, and no CSS left unread by the scan (see build()). An index stored
	 * before that was recorded is never loaded (see load()); an entry without the field is judged by its uses.
	 *
	 * @param array<string,mixed> $entry Index entry.
	 */
	public static function is_unused( array $entry ): bool {
		return (bool) ( $entry['unused'] ?? ( 0 === (int) ( $entry['uses'] ?? 0 ) ) );
	}

	/**
	 * The summary of this index.
	 *
	 * @return array{all:int, oversized:int, duplicates:int, unused:array<int,int>, no_alt:array<int,int>}
	 */
	private function summary(): array {
		$out = array(
			'all'        => count( $this->entries ),
			'oversized'  => 0,
			'duplicates' => count( $this->groups ),
			'unused'     => array(),
			'no_alt'     => array(),
		);
		foreach ( $this->entries as $id => $e ) {
			$out['oversized'] += $e['oversized'] ? 1 : 0;
			if ( self::is_unused( $e ) ) {
				$out['unused'][ $id ] = $e['att'];
			}
			if ( $e['needs_alt'] ) {
				$out['no_alt'][ $id ] = $e['att'];
			}
		}
		return $out;
	}

	/**
	 * Stores a value as one or more transients of at most $piece_bytes each, plus a small head naming them.
	 * The pieces are base64, so a cut never falls inside a character: MySQL with utf8mb4 refuses a value
	 * that is not valid UTF-8, and a piece it refused meant building the index again on every request.
	 *
	 * @param string $name  Transient name of the head; pieces are name_0, name_1...
	 * @param mixed  $value Value.
	 */
	private static function store( string $name, $value ): void {
		$pieces = str_split( base64_encode( serialize( $value ) ), max( 1, self::$piece_bytes ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- split into pieces, so WordPress cannot serialize it for us; base64 keeps every piece ASCII.
		foreach ( $pieces as $i => $piece ) {
			set_transient( $name . '_' . $i, $piece, DAY_IN_SECONDS );
		}
		set_transient(
			$name,
			array(
				'pieces'   => count( $pieces ),
				'encoding' => 'base64',
				// What is stored records whether each file is unused (see is_unused() and load()).
				'unused'   => true,
			),
			DAY_IN_SECONDS
		);
	}

	/**
	 * A value store() saved, or null when the head or any piece is gone.
	 *
	 * @param string $name Transient name of the head.
	 * @return mixed
	 */
	private static function load( string $name ) {
		$head = get_transient( $name );
		// A head without the encoding was stored before the pieces were base64: build again. So was one without
		// the `unused` field: its entries do not say whether the scan called the file unused, and judging them
		// by their uses would call files unused in a scan that left CSS unread.
		if ( ! is_array( $head ) || ! isset( $head['pieces'] ) || 'base64' !== ( $head['encoding'] ?? '' ) || empty( $head['unused'] ) ) {
			return null;
		}
		$data = '';
		for ( $i = 0; $i < (int) $head['pieces']; $i++ ) {
			$piece = get_transient( $name . '_' . $i );
			if ( ! is_string( $piece ) ) {
				return null;
			}
			$data .= $piece;
		}
		$data = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- our own pieces, see store().
		if ( false === $data ) {
			return null;
		}
		$value = @unserialize( $data, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- our own value; a damaged one is rebuilt.
		return false === $value ? null : $value;
	}

	/**
	 * Deletes a value store() saved.
	 *
	 * @param string $name Transient name of the head.
	 */
	private static function drop( string $name ): void {
		$head  = get_transient( $name );
		$count = is_array( $head ) ? (int) ( $head['pieces'] ?? 0 ) : 0;
		delete_transient( $name );
		// Pieces past the head's count (or all of them, when the head is gone) are deleted until one is missing.
		$i = 0;
		while ( $i < $count || ( $i < 1000 && false !== get_transient( $name . '_' . $i ) ) ) {
			delete_transient( $name . '_' . $i );
			++$i;
		}
	}

	/**
	 * Drops the stored index of a deleted scan, and everything held in memory. Fixes never call this: they
	 * change the site, never a scan's rows, and whatever must be current is read live by the caller.
	 *
	 * @param int $scan Scan id.
	 */
	public static function forget( $scan ): void {
		self::forget_memory();
		self::drop( self::TRANSIENT . (int) $scan );
		self::drop( self::SUMMARY . (int) $scan );
	}

	/**
	 * Drops what this request holds, as a new request would start.
	 */
	public static function forget_memory(): void {
		self::$memory    = array();
		self::$summaries = array();
	}

	/**
	 * Whether the scan would report an image as missing alt text, by the rule of its missing-alt finding
	 * (MediaScanner::file_findings()): no alt text and a use that shows it, or alt text saved by an Add alt text
	 * run that stopped with pages left (`alt_left`) and a page that still shows the image with an empty alt.
	 *
	 * @param array<string,mixed> $m    Asset meta.
	 * @param array<string,int>   $uses Its usage summary, empty when it has no use.
	 */
	private static function needs_alt( array $m, array $uses ): bool {
		if ( '' === trim( (string) ( $m['alt'] ?? '' ) ) ) {
			return ( $uses['needs_alt'] ?? 0 ) > 0;
		}
		return (int) ( $m['alt_left'] ?? 0 ) > 0 && ( $uses['alt_empty'] ?? 0 ) > 0;
	}

	/**
	 * Reads a scan.
	 *
	 * @param AssetRepository $assets Assets.
	 * @param int             $scan   Scan id.
	 */
	private static function build( AssetRepository $assets, int $scan ): self {
		global $wpdb;
		// While the scan left CSS it could not read to the end, it reports no file as unused (that CSS may name
		// any file), so no file is classed as unused here either. One read by key, when the index is built.
		$held    = array() !== MediaScanner::unread_css( $assets, $scan );
		$summary = $assets->usage_summary( $scan, 'media' );
		// Oversized is the scan's own verdict: the files it reported as oversized-image, so this filter and
		// those findings always agree, whichever build made the scan.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$large   = array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT asset_id FROM %i WHERE scan_id = %d AND rule = %s AND asset_id IS NOT NULL', \Strata\Core\Schema::table( 'findings' ), $scan, 'oversized-image' ) ) ) );
		$entries = array();
		$hashed  = array();
		foreach ( $assets->each_by_kind( $scan, 'media', self::CHUNK ) as $asset ) {
			$id   = (int) $asset->id;
			$m    = $asset->meta;
			$uses = (int) ( $summary[ $id ]['uses'] ?? 0 );
			$key  = '' === (string) ( $m['hash'] ?? '' ) ? '' : (string) ( $m['mime'] ?? '' ) . '|' . (string) $m['hash'];
			$att  = (int) ( $m['attachment_id'] ?? 0 );
			$mime = (string) ( $m['mime'] ?? '' );
			if ( '' !== $key ) {
				$hashed[ $key ][] = array(
					'id'   => $id,
					'att'  => $att,
					'uses' => $uses,
					'hash' => (string) $m['hash'],
				);
			}
			$entries[ $id ] = array(
				'asset_id'  => $id,
				'att'       => $att,
				'label'     => $asset->label,
				'file'      => wp_basename( (string) ( $m['file'] ?? '' ) ),
				'mime'      => $mime,
				'uses'      => $uses,
				'unused'    => ! $held && 0 === $uses,
				'needs_alt' => 0 === strpos( $mime, 'image/' ) && self::needs_alt( $m, $summary[ $id ] ?? array() ),
				'oversized' => isset( $large[ $id ] ),
				'group'     => '',
			);
		}
		$groups = array();
		foreach ( $hashed as $key => $group ) {
			if ( count( $group ) < 2 ) {
				continue;
			}
			usort(
				$group,
				static function ( $a, $b ) {
					return MediaScanner::keep_order( $a['att'], $a['uses'], $b['att'], $b['uses'] );
				}
			);
			foreach ( $group as $copy ) {
				$entries[ $copy['id'] ]['group'] = (string) $key;
			}
			$groups[ (string) $key ] = array(
				'hash'      => $group[0]['hash'],
				'keep'      => $group[0]['att'],
				'atts'      => array_column( $group, 'att' ),
				'asset_ids' => array_column( $group, 'id' ),
			);
		}
		uasort(
			$entries,
			static function ( $a, $b ) {
				$by_label = strcasecmp( $a['label'], $b['label'] );
				return 0 !== $by_label ? $by_label : $a['asset_id'] <=> $b['asset_id'];
			}
		);
		return new self( $entries, $groups );
	}

	/**
	 * Every entry, ordered by label.
	 *
	 * @return array<int, array{asset_id:int, att:int, label:string, file:string, mime:string, uses:int, unused?:bool, needs_alt:bool, oversized:bool, group:string}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Groups of identical files.
	 *
	 * @return array<string, array{hash:string, keep:int, atts:int[], asset_ids:int[]}>
	 */
	public function groups(): array {
		return $this->groups;
	}
}
