<?php
/**
 * The current view of the site: which scan holds each audit area's results.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable map of module to the scan that holds its current results, taken as of one scan.
 */
final class ScanView {
	/**
	 * Module id to scan id.
	 *
	 * @var array<string,int>
	 */
	private array $sources;

	/**
	 * The scan the view was taken at.
	 *
	 * @var int
	 */
	private int $newest;

	/**
	 * Modules whose results are older than the newest scan that tried them: module id to the marker.
	 *
	 * @var array<string,array{scan:int,since:string,runs:int}>
	 */
	private array $stale;

	/**
	 * Use for_scan().
	 *
	 * @param int                                                 $newest  Scan the view was taken at.
	 * @param array<string,int>                                   $sources Clean map.
	 * @param array<string,array{scan:int,since:string,runs:int}> $stale   Clean markers.
	 */
	private function __construct( int $newest, array $sources, array $stale ) {
		$this->newest  = $newest;
		$this->sources = $sources;
		$this->stale   = $stale;
	}

	/**
	 * Builds a view. Entries with an empty module name or an id that is not a positive integer are dropped.
	 *
	 * A marker says that a scan newer than a module's source tried the module and could not finish it
	 * (ScanRepository::record_sources() keeps them). One is kept only when it is well formed and its scan
	 * is newer than the module's source and no newer than the scan the view is taken at: the marker is
	 * there exactly while the area shows results older than the last scan that tried it.
	 *
	 * @param int                $scan_id Scan the view is taken at.
	 * @param array<mixed,mixed> $sources Module id to scan id.
	 * @param array<mixed,mixed> $stale   Module id to array( scan, since, runs ).
	 */
	public static function for_scan( int $scan_id, array $sources, array $stale = array() ): self {
		$clean = array();
		foreach ( $sources as $module => $id ) {
			$module = (string) $module;
			if ( '' === $module || ! is_int( $id ) || $id < 1 ) {
				continue;
			}
			$clean[ $module ] = $id;
		}
		$markers = array();
		foreach ( $stale as $module => $entry ) {
			$module = (string) $module;
			$scan   = is_array( $entry ) ? ( $entry['scan'] ?? null ) : null;
			$since  = is_array( $entry ) ? ( $entry['since'] ?? null ) : null;
			if ( ! isset( $clean[ $module ] ) || ! is_int( $scan ) || ! is_string( $since ) || '' === $since ) {
				continue;
			}
			if ( $scan <= $clean[ $module ] || $scan > $scan_id ) {
				continue;
			}
			$markers[ $module ] = array(
				'scan'  => $scan,
				'since' => $since,
				'runs'  => max( 1, (int) ( $entry['runs'] ?? 1 ) ),
			);
		}
		return new self( $scan_id, $clean, $markers );
	}

	/**
	 * The same view limited to the given modules, still taken at the same scan. Readers use it to hide
	 * areas whose module is no longer registered (a lapsed Pro license).
	 *
	 * @param string[] $modules Module ids to keep.
	 */
	public function only( array $modules ): self {
		$keep = array_flip( array_map( 'strval', $modules ) );
		return new self( $this->newest, array_intersect_key( $this->sources, $keep ), array_intersect_key( $this->stale, $keep ) );
	}

	/**
	 * The marker of a module that shows results older than the newest scan that tried it, or null: the scan
	 * that last could not finish it (its note is shown with the older results), when the first such scan
	 * finished (GMT, Y-m-d H:i:s), and how many scans in a row could not finish it.
	 *
	 * @param string $module Module id.
	 * @return array{scan:int,since:string,runs:int}|null
	 */
	public function stale_for( string $module ): ?array {
		return $this->stale[ $module ] ?? null;
	}

	/**
	 * Every marker of the view, by module id.
	 *
	 * @return array<string,array{scan:int,since:string,runs:int}>
	 */
	public function stale(): array {
		return $this->stale;
	}

	/**
	 * The scan that holds a module's results, or null when the module has none.
	 *
	 * @param string $module Module id.
	 */
	public function scan_for( string $module ): ?int {
		return $this->sources[ $module ] ?? null;
	}

	/**
	 * Modules that have results in this view.
	 *
	 * @return string[]
	 */
	public function modules(): array {
		return array_map( 'strval', array_keys( $this->sources ) );
	}

	/**
	 * Distinct scan ids the view reads from, ascending.
	 *
	 * @return int[]
	 */
	public function scan_ids(): array {
		$ids = array_values( array_unique( $this->sources ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * The scan the view was taken at.
	 */
	public function newest(): int {
		return $this->newest;
	}

	/**
	 * The module to scan map.
	 *
	 * @return array<string,int>
	 */
	public function sources(): array {
		return $this->sources;
	}
}
