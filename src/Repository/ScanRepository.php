<?php
/**
 * Scan runs.
 *
 * @package Strata
 */

namespace Strata\Repository;

use Strata\Domain\ScanContext;
use Strata\Domain\ScanView;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

/**
 * Stores scans and prunes old ones.
 */
class ScanRepository extends BaseRepository {
	const OPEN_STATUSES  = array( 'queued', 'running', 'paused' );
	const FINAL_STATUSES = array( 'done', 'failed', 'cancelled' );

	/**
	 * Creates a queued scan.
	 *
	 * @param string   $type    full or a module id.
	 * @param string[] $modules Modules.
	 */
	public function create( string $type, array $modules ): int {
		return $this->insert(
			'scans',
			array(
				'type'       => $type,
				'modules'    => $this->enc( array_values( $modules ) ),
				'status'     => 'queued',
				'progress'   => $this->enc( new \stdClass() ),
				'sources'    => $this->enc( new \stdClass() ),
				'created_at' => $this->now(),
			)
		);
	}

	/**
	 * Scan row with decoded JSON, or null.
	 *
	 * @param int $id Scan id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'scans' )} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Updates status and timestamps.
	 *
	 * @param int         $id     Scan id.
	 * @param string      $status New status.
	 * @param string|null $error  Error message.
	 */
	public function set_status( int $id, string $status, ?string $error = null ): void {
		$data = array( 'status' => $status );
		if ( 'running' === $status ) {
			$current = $this->get( $id );
			if ( $current && null === $current['started_at'] ) {
				$data['started_at'] = $this->now();
			}
		}
		if ( in_array( $status, self::FINAL_STATUSES, true ) ) {
			$data['finished_at'] = $this->now();
		}
		if ( null !== $error ) {
			$data['error'] = $error;
		}
		$this->db()->update( $this->t( 'scans' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Marks an open scan done in one conditional update, so a cancel that landed meanwhile wins.
	 * Returns false when the scan was no longer open, null when the database update failed.
	 *
	 * @param int $id Scan id.
	 */
	public function finish( int $id ): ?bool {
		return $this->transition( $id, 'done', self::OPEN_STATUSES );
	}

	/**
	 * Changes the status only while it is one of $from, in a single conditional update, so two
	 * requests racing on the same scan cannot overwrite each other's final status. Returns false
	 * when the status was not one of $from, null when the database update failed.
	 *
	 * @param int      $id   Scan id.
	 * @param string   $to   New status.
	 * @param string[] $from Statuses the change is allowed from.
	 * @param string|null $error A reason to keep on the scan, in Strata's own words (a scan that failed).
	 */
	public function transition( int $id, string $to, array $from, ?string $error = null ): ?bool {
		if ( array() === $from ) {
			return false;
		}
		$set  = 'status = %s';
		$vals = array( $to );
		if ( null !== $error ) {
			$set   .= ', error = %s';
			$vals[] = $error;
		}
		if ( in_array( $to, self::FINAL_STATUSES, true ) ) {
			$set   .= ', finished_at = %s';
			$vals[] = $this->now();
		} elseif ( 'running' === $to ) {
			$set   .= ', started_at = COALESCE(started_at, %s)';
			$vals[] = $this->now();
		}
		$vals[]  = $id;
		$in      = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$changed = $this->db()->query(
			$this->db()->prepare(
				"UPDATE {$this->t( 'scans' )} SET {$set} WHERE id = %d AND status IN ({$in})",
				array_merge( $vals, array_values( $from ) )
			)
		);
		if ( false === $changed ) {
			return null;
		}
		if ( $changed > 0 ) {
			return true;
		}
		// MySQL reports 0 affected rows when nothing changed (running to running
		// on resume, for example). Re-read to tell "unchanged" from "not open".
		$row = $this->get( $id );
		return null !== $row && $row['status'] === $to && in_array( $to, $from, true );
	}

	/**
	 * Replaces the progress JSON.
	 *
	 * @param int                 $id       Scan id.
	 * @param array<string,mixed> $progress Progress.
	 */
	public function set_progress( int $id, array $progress ): void {
		$this->db()->update( $this->t( 'scans' ), array( 'progress' => $this->enc( (object) $progress ) ), array( 'id' => $id ) );
	}

	/**
	 * Latest scan that is still open, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function current(): ?array {
		$row = $this->db()->get_row( "SELECT * FROM {$this->t( 'scans' )} WHERE status IN ('queued','running','paused') ORDER BY id DESC LIMIT 1", ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Latest finished scan id.
	 */
	public function latest_completed(): ?int {
		$id = $this->db()->get_var( "SELECT id FROM {$this->t( 'scans' )} WHERE status = 'done' ORDER BY id DESC LIMIT 1" );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Newest finished scan whose module list includes the given module, as a row, or null.
	 *
	 * @param string $module Module id.
	 * @return array<string,mixed>|null
	 */
	public function latest_completed_with( string $module ): ?array {
		$needle = '%' . $this->db()->esc_like( wp_json_encode( $module ) ) . '%';
		$row    = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'scans' )} WHERE status = 'done' AND modules LIKE %s ORDER BY id DESC LIMIT 1", $needle ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$scan = $this->hydrate( $row );
		return in_array( $module, (array) $scan['modules'], true ) ? $scan : null;
	}

	/**
	 * Newest finished scan with a lower id than the given one.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function previous_completed( int $scan_id ): ?int {
		$id = $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t( 'scans' )} WHERE status = 'done' AND id < %d ORDER BY id DESC LIMIT 1", $scan_id ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Recent scans, newest first.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>> Rows with id, type, status and finished_at.
	 */
	public function history( int $limit = 20 ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT id, type, status, finished_at FROM {$this->t( 'scans' )} ORDER BY id DESC LIMIT %d", max( 1, $limit ) ), ARRAY_A );
		return $rows ? $rows : array();
	}

	/**
	 * Latest scan of any status.
	 *
	 * @return array<string,mixed>|null
	 */
	public function latest(): ?array {
		$row = $this->db()->get_row( "SELECT * FROM {$this->t( 'scans' )} ORDER BY id DESC LIMIT 1", ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Computes the per-area map as of a finished scan, stores it on the scan and returns it.
	 * It starts from the previous finished scan's map, then points every module this scan ran at this scan.
	 * A skipped module keeps the scan it pointed at before; with no earlier scan it points at this one, so
	 * what the scan did write for it (at least the note that it could not finish) can be read.
	 * It also points at this one when the scan it pointed at was itself incomplete for that module: two
	 * partial results are equally partial and this one is fresher, so an area that fails in every scan is not
	 * left on its oldest results. A scan that only had unread parts (ScanContext::UNREAD) is a result to keep.
	 * When the registered module ids are given, only those modules are mapped, so a scan made after a Pro
	 * license lapsed stops pointing at the Pro areas and the older scan they came from can be pruned.
	 *
	 * The same call keeps the lasting "could not finish" markers, in progress 'stale': module id to
	 * array( scan, since, runs ). It is the only writer. It starts from the markers of the previous finished
	 * scan. A module this scan ran and left on an earlier scan is marked with this scan, the 'since' it already
	 * had (or else when this scan finished, in GMT) and one more run. A module that becomes this scan's own
	 * source loses its marker. A module this scan did not run keeps it, and a module that is no longer in the
	 * map has none. So a marker is there exactly while an area shows results older than the newest finished
	 * scan that tried it, and its 'since' is the first scan of that row of failures.
	 *
	 * @param int           $scan_id    Scan id.
	 * @param string[]|null $registered Module ids registered now, or null to map every module.
	 * @param string[]      $skipped    Modules to hold back: the scan did not read everything for them.
	 * @return array<string,int> Module id to scan id.
	 */
	public function record_sources( int $scan_id, ?array $registered = null, array $skipped = array() ): array {
		$scan = $this->get( $scan_id );
		if ( ! $scan ) {
			return array();
		}
		$previous = $this->previous_completed( $scan_id );
		$map      = null === $previous ? array() : $this->effective_sources( $previous );
		$stale    = null === $previous ? array() : $this->stale_of( $previous );
		$finished = is_string( $scan['finished_at'] ?? null ) && '' !== $scan['finished_at'] ? $scan['finished_at'] : $this->now();
		$partial  = array(); // What each earlier source scan recorded as incomplete, read once.
		foreach ( (array) $scan['modules'] as $module ) {
			if ( ! is_string( $module ) || '' === $module ) {
				continue;
			}
			if ( in_array( $module, $skipped, true ) && isset( $map[ $module ] ) ) {
				$source = $map[ $module ];
				if ( ! isset( $partial[ $source ] ) ) {
					$partial[ $source ] = $this->incomplete_of( $source );
				}
				if ( ScanContext::UNREAD === ( $partial[ $source ][ $module ] ?? ScanContext::UNREAD ) ) {
					$stale[ $module ] = array(
						'scan'  => $scan_id,
						'since' => $stale[ $module ]['since'] ?? $finished,
						'runs'  => ( $stale[ $module ]['runs'] ?? 0 ) + 1,
					);
					continue;
				}
			}
			$map[ $module ] = $scan_id;
			unset( $stale[ $module ] );
		}
		if ( null !== $registered ) {
			$map = array_intersect_key( $map, array_flip( $registered ) );
		}
		$map = $this->existing_only( $map );
		// The progress was decoded to arrays when the scan was read, so writing it back turns an empty map in it
		// ({}) into an empty list ([]). Every reader casts or uses ?? on these keys, and the runner's own
		// saves do the same round trip.
		$progress          = (array) $scan['progress'];
		$progress['stale'] = (object) array_intersect_key( $stale, $map );
		$this->db()->update(
			$this->t( 'scans' ),
			array(
				'sources'  => $this->enc( (object) $map ),
				'progress' => $this->enc( (object) $progress ),
			),
			array( 'id' => $scan_id )
		);
		return $map;
	}

	/**
	 * The current view as of a finished scan, or as of the latest finished scan when none is given.
	 * Modules whose scan no longer exists are left out. Returns null when there is no such finished scan.
	 * The view carries the scan's "could not finish" markers (stale_of()).
	 *
	 * @param int|null $scan_id Scan id, or null for the latest finished scan.
	 */
	public function view( ?int $scan_id = null ): ?ScanView {
		$scan_id = null === $scan_id ? $this->latest_completed() : $scan_id;
		if ( null === $scan_id ) {
			return null;
		}
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT status, progress FROM {$this->t( 'scans' )} WHERE id = %d", $scan_id ), ARRAY_A );
		if ( ! $row || 'done' !== $row['status'] ) {
			return null;
		}
		$sources = $this->effective_sources( $scan_id );
		return ScanView::for_scan( $scan_id, $this->existing_only( $sources ), $this->stale_from( $scan_id, $this->dec( $row['progress'] ), $sources ) );
	}

	/**
	 * The view a reader should use for an explicit scan id: the finished scan's map, or for a failed or
	 * cancelled scan (which has no map) a view of that scan's own rows, with no markers. Null when the scan
	 * does not exist or has not finished.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function view_or_own( int $scan_id ): ?ScanView {
		$view = $this->view( $scan_id );
		if ( null !== $view ) {
			return $view;
		}
		$scan = $this->get( $scan_id );
		if ( ! $scan || ! in_array( $scan['status'], self::FINAL_STATUSES, true ) ) {
			return null;
		}
		$own = array();
		foreach ( (array) $scan['modules'] as $module ) {
			if ( is_string( $module ) && '' !== $module ) {
				$own[ $module ] = $scan_id;
			}
		}
		return ScanView::for_scan( $scan_id, $own );
	}

	/**
	 * The modules of a view whose results come from a scan that did not read everything for them: that scan
	 * recorded the module as incomplete (see incomplete_of()). What such a module does not report is not
	 * known to be gone, so a comparison must not call it resolved. One read per scan the view points at.
	 *
	 * @param ScanView $view View.
	 * @return string[] Module ids.
	 */
	public function incomplete_in( ScanView $view ): array {
		$by_scan = array();
		$out     = array();
		foreach ( $view->sources() as $module => $scan_id ) {
			if ( ! isset( $by_scan[ $scan_id ] ) ) {
				$by_scan[ $scan_id ] = $this->incomplete_of( $scan_id );
			}
			if ( isset( $by_scan[ $scan_id ][ $module ] ) ) {
				$out[] = (string) $module;
			}
		}
		return $out;
	}

	/**
	 * The scans that together hold what a person was shown for a module up to a point: the chain of finished
	 * scans below $before that were the module's source (the scan's own map points the module at itself),
	 * from the newest back to the first one that did not record the module as incomplete (see
	 * incomplete_of()). With no such complete scan, every source scan below $before.
	 *
	 * A scan that could not finish the module and left it on an earlier scan is not in the chain: what it
	 * wrote was never shown, so a finding only it holds has not been reported. A scan from before maps were
	 * stored was the source of every module it ran.
	 *
	 * A comparison uses it for a module whose earlier results are incomplete: a finding that is in none of
	 * these scans has not been reported since the module was last read in full. Only scans that still exist
	 * are listed; prune() keeps the complete scan the chain starts at while a kept view needs it.
	 *
	 * One query over the scans below $before, newest first, stopped at the first complete one.
	 *
	 * @param string $module Module id.
	 * @param int    $before Scan id the baseline ends below.
	 * @return int[] Scan ids, oldest first.
	 */
	public function baseline_scans( string $module, int $before ): array {
		return $this->baseline( $module, $before )['scans'];
	}

	/**
	 * See baseline_scans(); also says whether the chain starts at a complete scan.
	 *
	 * @param string $module Module id.
	 * @param int    $before Scan id the baseline ends below.
	 * @return array{scans: int[], complete: bool}
	 */
	private function baseline( string $module, int $before ): array {
		$needle   = '%' . $this->db()->esc_like( (string) wp_json_encode( $module ) ) . '%';
		$rows     = $this->db()->get_results( $this->db()->prepare( "SELECT id, modules, progress, sources FROM {$this->t( 'scans' )} WHERE status = 'done' AND id < %d AND modules LIKE %s ORDER BY id DESC", $before, $needle ), ARRAY_A );
		$out      = array();
		$complete = false;
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];
			if ( ! in_array( $module, $this->dec( $row['modules'] ), true ) ) {
				continue;
			}
			$stored = $this->clean_sources( $this->dec( is_string( $row['sources'] ?? null ) ? $row['sources'] : null ) );
			if ( array() !== $stored && ( $stored[ $module ] ?? 0 ) !== $id ) {
				continue;
			}
			$out[] = $id;
			if ( ! isset( $this->incomplete_from( $this->dec( $row['progress'] ) )[ $module ] ) ) {
				$complete = true;
				break;
			}
		}
		return array(
			'scans'    => array_reverse( $out ),
			'complete' => $complete,
		);
	}

	/**
	 * What a scan recorded about the modules it did not read everything for: module id to a short reason
	 * (progress 'incomplete', written by the scan runner). A scan finished by an engine from before that
	 * record has only the 'skipped' list; its modules read as a failed step.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<string,string>
	 */
	private function incomplete_of( int $scan_id ): array {
		$scan = $this->get( $scan_id );
		return $scan ? $this->incomplete_from( (array) $scan['progress'] ) : array();
	}

	/**
	 * The same, from a scan's decoded progress.
	 *
	 * @param array<mixed,mixed> $progress Progress.
	 * @return array<string,string>
	 */
	private function incomplete_from( array $progress ): array {
		$out = array_map( 'strval', (array) ( $progress['incomplete'] ?? array() ) );
		foreach ( (array) ( $progress['skipped'] ?? array() ) as $module ) {
			if ( is_string( $module ) && ! isset( $out[ $module ] ) ) {
				$out[ $module ] = 'step';
			}
		}
		return $out;
	}

	/**
	 * The lasting "could not finish" markers as of a finished scan: module id to array( scan, since, runs ).
	 * 'scan' is the newest finished scan that tried the module and left it on an earlier scan, 'since' is when
	 * the first scan of that row of failures finished (GMT, Y-m-d H:i:s) and 'runs' how many there were.
	 * record_sources() stores them with the scan. A scan finished before they were stored gets them rebuilt
	 * from the scans that are still kept; reading never writes them back. A failed or cancelled scan, and a
	 * scan that does not exist, have none.
	 *
	 * Readers use ScanView::stale_for(), which also leaves out a marker that no longer applies to the view.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<string,array{scan:int,since:string,runs:int}>
	 */
	public function stale_of( int $scan_id ): array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT status, progress FROM {$this->t( 'scans' )} WHERE id = %d", $scan_id ), ARRAY_A );
		if ( ! $row || 'done' !== $row['status'] ) {
			return array();
		}
		return $this->stale_from( $scan_id, $this->dec( $row['progress'] ) );
	}

	/**
	 * The markers of a finished scan from its decoded progress: the stored ones, or rebuilt ones when the scan
	 * has none stored.
	 *
	 * @param int                    $scan_id  Scan id.
	 * @param array<mixed,mixed>     $progress Decoded progress.
	 * @param array<string,int>|null $sources  The scan's map when the caller has it, or null to read it.
	 * @return array<string,array{scan:int,since:string,runs:int}>
	 */
	private function stale_from( int $scan_id, array $progress, ?array $sources = null ): array {
		if ( ! array_key_exists( 'stale', $progress ) ) {
			return $this->rebuild_stale( $scan_id, null === $sources ? $this->effective_sources( $scan_id ) : $sources );
		}
		$out = array();
		foreach ( (array) $progress['stale'] as $module => $entry ) {
			if ( '' === (string) $module || ! is_array( $entry ) || ! is_int( $entry['scan'] ?? null ) || ! is_string( $entry['since'] ?? null ) ) {
				continue;
			}
			$out[ (string) $module ] = array(
				'scan'  => $entry['scan'],
				'since' => $entry['since'],
				'runs'  => max( 1, (int) ( $entry['runs'] ?? 1 ) ),
			);
		}
		return $out;
	}

	/**
	 * Rebuilds the markers of a scan finished before they were stored. For each module whose source is older
	 * than the scan: the finished scans after the source, up to the scan, that ran the module and recorded it
	 * as incomplete (or in the older 'skipped' list). The newest of them is the marker's scan, the oldest
	 * gives 'since'. One query, and only for a view whose map has an older source.
	 *
	 * @param int               $scan_id Scan id.
	 * @param array<string,int> $sources The scan's map.
	 * @return array<string,array{scan:int,since:string,runs:int}>
	 */
	private function rebuild_stale( int $scan_id, array $sources ): array {
		$older = array();
		foreach ( $sources as $module => $source ) {
			if ( $source < $scan_id ) {
				$older[ (string) $module ] = $source;
			}
		}
		if ( array() === $older ) {
			return array();
		}
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT id, modules, progress, finished_at FROM {$this->t( 'scans' )} WHERE status = 'done' AND id > %d AND id <= %d ORDER BY id ASC", min( $older ), $scan_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$id         = (int) $row['id'];
			$modules    = $this->dec( $row['modules'] );
			$incomplete = $this->incomplete_from( $this->dec( $row['progress'] ) );
			foreach ( $older as $module => $source ) {
				// A scan that only had unread parts would have become the source, so it is no failure.
				if ( $id <= $source || ! in_array( $module, $modules, true ) || ScanContext::UNREAD === ( $incomplete[ $module ] ?? ScanContext::UNREAD ) ) {
					continue;
				}
				$out[ $module ] = array(
					'scan'  => $id,
					'since' => $out[ $module ]['since'] ?? (string) $row['finished_at'],
					'runs'  => ( $out[ $module ]['runs'] ?? 0 ) + 1,
				);
			}
		}
		return $out;
	}

	/**
	 * Deletes old scans: keeps the newest $keep closed scans of any status, plus every scan the map of a kept
	 * finished scan points at.
	 *
	 * The newest finished scan is always kept, with every scan its map points at, also when the newest $keep
	 * scans all failed or were cancelled: it is the current view, which every screen reads. Failed and
	 * cancelled scans protect nothing and count toward $keep, so they do not pile up.
	 *
	 * The scan each "could not finish" marker of a kept finished scan names is kept too: the note it wrote is
	 * shown with the area's older results (FindingRepository::view_sql()). That is one scan per marked area.
	 *
	 * For each area whose results in a kept finished scan are incomplete (incomplete_in()), the last complete
	 * scan of that area is kept as well, when there is one: it is where baseline_scans() starts, and History
	 * and the alerts compare the next complete scan with it so that what the incomplete scans could not see is
	 * not announced as new. That is at most one more scan per area of each kept finished scan; the incomplete
	 * scans between it and the kept one are not kept. An area that never completes again keeps that one scan.
	 *
	 * With $above, the scans up to that id are left alone and are not counted: they are the history a site made
	 * while it had Pro, and the scans made since are pruned among themselves.
	 *
	 * @param int $keep  Scans to keep.
	 * @param int $above Scans up to this id are left alone, 0 for none.
	 */
	public function prune( int $keep, int $above = 0 ): void {
		$keep = max( 1, $keep );
		$rows = (array) $this->db()->get_results( $this->db()->prepare( "SELECT id, status FROM {$this->t( 'scans' )} WHERE status IN ('done','failed','cancelled') AND id > %d ORDER BY id DESC", $above ), ARRAY_A );
		$ids  = array_map( 'intval', array_column( $rows, 'id' ) );
		$kept = array_slice( $rows, 0, $keep );
		if ( ! in_array( 'done', array_column( $kept, 'status' ), true ) ) {
			foreach ( array_slice( $rows, $keep ) as $row ) {
				if ( 'done' === $row['status'] ) {
					$kept[] = $row;
					break;
				}
			}
		}
		$safe = array_flip( array_map( 'intval', array_column( $kept, 'id' ) ) );
		foreach ( $kept as $row ) {
			if ( 'done' !== $row['status'] ) {
				continue;
			}
			foreach ( $this->effective_sources( (int) $row['id'] ) as $source ) {
				$safe[ $source ] = true;
			}
			foreach ( $this->stale_of( (int) $row['id'] ) as $marker ) {
				$safe[ $marker['scan'] ] = true;
			}
			$view = $this->view( (int) $row['id'] );
			foreach ( null === $view ? array() : $this->incomplete_in( $view ) as $module ) {
				$chain = $this->baseline( $module, (int) $view->scan_for( $module ) + 1 );
				if ( $chain['complete'] ) {
					$safe[ $chain['scans'][0] ] = true;
				}
			}
		}
		foreach ( array_slice( $ids, $keep ) as $old ) {
			if ( ! isset( $safe[ $old ] ) ) {
				$this->delete_scan( $old );
			}
		}
	}

	/**
	 * Deletes one scan and every row tied to it.
	 *
	 * @param int $id Scan id.
	 */
	public function delete_scan( int $id ): void {
		foreach ( array( 'queue', 'assets', 'usages', 'links', 'findings', 'samples' ) as $short ) {
			$this->db()->delete( $this->t( $short ), array( 'scan_id' => $id ) );
		}
		$this->db()->delete( $this->t( 'scans' ), array( 'id' => $id ) );
		/**
		 * Fires after a scan and every row tied to it were deleted.
		 *
		 * @param int $id Scan id.
		 */
		do_action( 'strata_scan_deleted', $id );
	}

	/**
	 * The stored map of a scan, or one rebuilt from the finished scans up to it when none is stored.
	 * Reading never writes the rebuilt map back.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<string,int>
	 */
	private function effective_sources( int $scan_id ): array {
		$raw    = $this->db()->get_var( $this->db()->prepare( "SELECT sources FROM {$this->t( 'scans' )} WHERE id = %d", $scan_id ) );
		$stored = $this->clean_sources( $this->dec( is_string( $raw ) ? $raw : null ) );
		return array() === $stored ? $this->rebuild_sources( $scan_id ) : $stored;
	}

	/**
	 * Rebuilds a map for a scan made before maps were stored: each module points at the newest
	 * finished scan that ran it, among scans with an id up to the given one.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<string,int>
	 */
	private function rebuild_sources( int $scan_id ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT id, modules FROM {$this->t( 'scans' )} WHERE status = 'done' AND id <= %d ORDER BY id DESC", $scan_id ), ARRAY_A );
		$map  = array();
		foreach ( (array) $rows as $row ) {
			foreach ( $this->dec( $row['modules'] ) as $module ) {
				if ( is_string( $module ) && '' !== $module && ! isset( $map[ $module ] ) ) {
					$map[ $module ] = (int) $row['id'];
				}
			}
		}
		return $map;
	}

	/**
	 * Keeps only well-formed entries.
	 *
	 * @param array<mixed,mixed> $map Decoded map.
	 * @return array<string,int>
	 */
	private function clean_sources( array $map ): array {
		$out = array();
		foreach ( $map as $module => $id ) {
			if ( '' !== (string) $module && is_int( $id ) && $id > 0 ) {
				$out[ (string) $module ] = $id;
			}
		}
		return $out;
	}

	/**
	 * Drops modules that point at a scan that no longer exists.
	 *
	 * @param array<string,int> $map Module id to scan id.
	 * @return array<string,int>
	 */
	private function existing_only( array $map ): array {
		$ids = array_values( array_unique( array_map( 'intval', $map ) ) );
		if ( array() === $ids ) {
			return $map;
		}
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = array_map( 'intval', $this->db()->get_col( $this->db()->prepare( "SELECT id FROM {$this->t( 'scans' )} WHERE id IN ({$in})", $ids ) ) );
		return array_filter(
			$map,
			static function ( $id ) use ( $found ): bool {
				return in_array( $id, $found, true );
			}
		);
	}

	/**
	 * Decodes a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	private function hydrate( array $row ): array {
		$row['id']       = (int) $row['id'];
		$row['modules']  = $this->dec( $row['modules'] );
		$row['progress'] = $this->dec( $row['progress'] );
		$row['sources']  = $this->dec( $row['sources'] ?? '' );
		return $row;
	}
}
