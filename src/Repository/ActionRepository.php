<?php
/**
 * Action log for undo.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

/**
 * Records every applied fix and its snapshot.
 */
class ActionRepository extends BaseRepository {
	/**
	 * Option that names the places a running fix has written, by action id (strata_fix_written_<id>). It lives
	 * beside the action row because that row holds the copies of every place (megabytes) and cannot be saved
	 * again for each place; the option is a short list, saved before each write and dropped when the record is
	 * finished. A request that dies half way leaves it, and Undo reads it.
	 */
	const WRITTEN_PREFIX = 'strata_fix_written_';

	/**
	 * What a running fix, queue or import stores as its result until it has one: a marker, not a sentence, so
	 * it reads the same whatever language the request that wrote it ran in. mark_undone() looks for it, and
	 * every reader gets the sentence for it (result_label()), so the marker itself is never shown.
	 */
	const PENDING = 'strata:pending';

	/** Columns of a row, without the snapshot (an Undo copy can be megabytes). */
	const LIST_COLUMNS = 'id, user_id, created_at, fix_type, target, result, finding_id, undone_at, batch_id';

	/**
	 * Newest scan rows last_scan_event() looks through. It only answers for an event among them: the one caller
	 * (ScanLog, when it logs a cancel) asks only to skip the second cancel of a scan, which a batch that was running
	 * at the cancel fires soon after the first, and scans run one at a time. A scan whose events were pushed out of
	 * the window by more than this many rows of a later scan gets null, and that caller then logs one more
	 * "Cancelled" row. Pauses and resumes log a row each, so a scan can use many of the rows itself.
	 */
	const SCAN_EVENT_WINDOW = 10;

	/**
	 * Logs an action.
	 *
	 * @param int                 $user_id    User.
	 * @param string              $fix_type   Fix type.
	 * @param string              $target     Human target.
	 * @param array<string,mixed> $snapshot   Undo data.
	 * @param string              $result     Result message.
	 * @param int|null            $finding_id Finding.
	 * @param string|null         $batch_id   Bulk batch id.
	 */
	public function log( int $user_id, string $fix_type, string $target, array $snapshot, string $result, ?int $finding_id, ?string $batch_id = null ): int {
		return $this->insert(
			'actions',
			array(
				'user_id'    => $user_id,
				'created_at' => $this->now(),
				'fix_type'   => $fix_type,
				'target'     => mb_substr( $target, 0, 255 ),
				'snapshot'   => $this->enc( $snapshot ),
				'result'     => $result,
				'finding_id' => $finding_id,
				'batch_id'   => $batch_id,
			)
		);
	}

	/**
	 * One action.
	 *
	 * @param int $id Action id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'actions' )} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row = $this->hydrate( $row );
		if ( ! empty( $row['snapshot']['pending'] ) ) {
			// The fix never finished its record: the places it noted are the ones it wrote, or was about to.
			$noted = $this->noted( $id );
			if ( array() !== $noted ) {
				$row['snapshot']['written'] = $noted;
			}
		}
		return $row;
	}

	/**
	 * Notes the places the running fix of an action has written or is about to write, so the record names them
	 * even when the request dies before the fix can finish it.
	 *
	 * @param int                      $id      Action id.
	 * @param array<int|string,string> $written Fingerprint of what was written, by index in the snapshot places.
	 * @return bool Whether the note is stored. False also when the action is already undone or gone: an Undo ran
	 *              while the fix was still writing, and the fix must not write on into a record that is used up.
	 */
	public function note( int $id, array $written ): bool {
		if ( 1 !== $this->open_rows( $id ) ) {
			return false;
		}
		$json = $this->enc( $written );
		update_option( self::WRITTEN_PREFIX . $id, $json, false );
		return $this->enc( $this->noted( $id ) ) === $json;
	}

	/**
	 * How many rows this action has that are not undone: 1 while its record is open, 0 once it is undone or
	 * gone, null when the table did not answer. Read from the table, never a cache: the Undo ran in another
	 * request.
	 *
	 * @param int $id Action id.
	 */
	private function open_rows( int $id ): ?int {
		$open = $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'actions' )} WHERE id = %d AND undone_at IS NULL", $id ) );
		return null === $open ? null : (int) $open;
	}

	/**
	 * Whether an action is undone or gone, for certain. False also when the table did not answer: a record that
	 * could not be asked is not called undone.
	 *
	 * @param int $id Action id.
	 */
	public function closed( int $id ): bool {
		return 0 === $this->open_rows( $id );
	}

	/**
	 * The places noted for an action whose record was never finished. Read from the table, not the object cache:
	 * a request that died may have left the cache behind the row.
	 *
	 * @param int $id Action id.
	 * @return array<int|string,string>
	 */
	public function noted( int $id ): array {
		$json = $this->db()->get_var( $this->db()->prepare( "SELECT option_value FROM {$this->db()->options} WHERE option_name = %s", self::WRITTEN_PREFIX . $id ) );
		return array_map( 'strval', $this->dec( is_string( $json ) ? $json : null ) );
	}

	/**
	 * Drops the note of an action whose record is complete or gone.
	 *
	 * @param int $id Action id.
	 */
	private function forget( int $id ): void {
		delete_option( self::WRITTEN_PREFIX . $id );
	}

	/**
	 * Replaces the snapshot and result of an action, once its fix has run. Only a record that is not undone is
	 * written: an Undo that ran while the fix was still going has used the record up, and the row stays as that
	 * Undo left it.
	 *
	 * @param int                 $id       Action id.
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @param string              $result   Result message.
	 * @return bool Whether the row was saved. False when the record is undone or gone.
	 */
	public function finish( int $id, array $snapshot, string $result ): bool {
		$changed = $this->db()->query(
			$this->db()->prepare(
				"UPDATE {$this->t( 'actions' )} SET snapshot = %s, result = %s WHERE id = %d AND undone_at IS NULL",
				$this->enc( $snapshot ),
				$result,
				$id
			)
		);
		// Nothing changed is also what a save of the same values reports: the record is open or it is not.
		$saved = false !== $changed && ( (int) $changed > 0 || 1 === $this->open_rows( $id ) );
		if ( $saved ) {
			$this->forget( $id ); // The record now lists the places itself.
		}
		return $saved;
	}

	/**
	 * Deletes an action whose fix changed nothing.
	 *
	 * @param int $id Action id.
	 */
	public function delete( int $id ): void {
		$this->db()->delete( $this->t( 'actions' ), array( 'id' => $id ) );
		$this->forget( $id );
	}

	/**
	 * Marks as undone. A row whose result is still the one a running fix, queue or import gave it (PENDING) is
	 * then given a true one, in the same statement: it was undone before it finished, and finish() no longer
	 * writes a record that is undone. A row written before the marker holds the sentence "In progress."
	 * instead, in English or in the language of the request that wrote it: it is known as far as it was then,
	 * by the English sentence and by the sentence in the language of this request.
	 *
	 * @param int $id Action id.
	 */
	public function mark_undone( int $id ): void {
		$this->db()->query(
			$this->db()->prepare(
				"UPDATE {$this->t( 'actions' )} SET undone_at = %s, result = CASE WHEN result IN ( %s, %s, %s ) THEN %s ELSE result END WHERE id = %d",
				$this->now(),
				self::PENDING,
				'In progress.',
				__( 'In progress.', 'strata-site-audit' ),
				__( 'Undone while it was still running.', 'strata-site-audit' ),
				$id
			)
		);
		$this->forget( $id );
	}

	/**
	 * Newest first. A row carries its snapshot only when it is a scan event (a few bytes: the event and scan id);
	 * the snapshot of a fix is its Undo copy, can be megabytes, and is read by get() when that action is undone.
	 * The page is read without the snapshot column, then the snapshots of its scan rows are read by id in one
	 * more query, so no Undo copy is ever part of what the database reads for the page.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Per page.
	 * @return array{items: array<int,array<string,mixed>>, total: int}
	 */
	public function list( int $page, int $per_page ): array {
		$total  = (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t( 'actions' )}" );
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows   = $this->db()->get_results( 'SELECT ' . self::LIST_COLUMNS . " FROM {$this->t( 'actions' )} ORDER BY id DESC LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset, ARRAY_A );
		$rows   = $rows ? $rows : array();
		$scans  = array();
		foreach ( $rows as $row ) {
			if ( 'scan' === $row['fix_type'] ) {
				$scans[] = (int) $row['id'];
			}
		}
		$snapshots = array();
		if ( array() !== $scans ) {
			$found = $this->db()->get_results( "SELECT id, snapshot FROM {$this->t( 'actions' )} WHERE id IN ( " . implode( ', ', $scans ) . ' )', ARRAY_A );
			foreach ( $found ? $found : array() as $one ) {
				$snapshots[ (int) $one['id'] ] = $one['snapshot'];
			}
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['snapshot'] = $snapshots[ (int) $row['id'] ] ?? '';
		}
		return array(
			'items' => array_map( array( $this, 'hydrate' ), $rows ),
			'total' => $total,
		);
	}

	/**
	 * The newest scan event row for one scan, or null. Reads only the newest scan rows (tiny), never the Undo
	 * copies of fixes.
	 *
	 * @param int $scan_id Scan.
	 * @return array<string,mixed>|null
	 */
	public function last_scan_event( int $scan_id ): ?array {
		// Ids first: the snapshot column is left out of the walk, then only those rows' snapshots are read.
		$ids = $this->db()->get_col( "SELECT id FROM {$this->t( 'actions' )} WHERE fix_type = 'scan' ORDER BY id DESC LIMIT " . (int) self::SCAN_EVENT_WINDOW );
		$ids = array_map( 'intval', $ids ? $ids : array() );
		if ( array() === $ids ) {
			return null;
		}
		$rows = $this->db()->get_results( 'SELECT ' . self::LIST_COLUMNS . ", snapshot FROM {$this->t( 'actions' )} WHERE id IN ( " . implode( ', ', $ids ) . ' ) ORDER BY id DESC', ARRAY_A );
		foreach ( $rows ? $rows : array() as $row ) {
			$row = $this->hydrate( $row );
			if ( (int) ( $row['snapshot']['scan_id'] ?? 0 ) === $scan_id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Actions in one batch, newest first, without their snapshots: FixService::undo() reads each action itself.
	 *
	 * @param string $batch_id Batch id.
	 * @return array<int,array<string,mixed>>
	 */
	public function by_batch( string $batch_id ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( 'SELECT ' . self::LIST_COLUMNS . " FROM {$this->t( 'actions' )} WHERE batch_id = %s ORDER BY id DESC", $batch_id ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Actions not yet undone, per batch.
	 *
	 * @param string[] $batch_ids Batch ids.
	 * @return array<string,int>
	 */
	public function open_in_batches( array $batch_ids ): array {
		$batch_ids = array_values( array_unique( array_filter( array_map( 'strval', $batch_ids ) ) ) );
		if ( array() === $batch_ids ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $batch_ids ), '%s' ) );
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT batch_id, COUNT(*) AS n FROM {$this->t( 'actions' )} WHERE undone_at IS NULL AND batch_id IN ( $in ) GROUP BY batch_id", $batch_ids ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (string) $row['batch_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * The newest batches that still hold a change not undone, newest first (by their first action), each with its
	 * counts: one grouped query, then one more for the fix type and person of each batch's first action.
	 *
	 * @param int $limit Most batches.
	 * @return array<int,array{batch_id:string,fix_type:string,user_id:int,total:int,open:int,created_at:string}>
	 */
	public function open_batches( int $limit ): array {
		$groups = $this->db()->get_results(
			"SELECT batch_id, MIN(id) AS first_id, COUNT(*) AS total, SUM(CASE WHEN undone_at IS NULL THEN 1 ELSE 0 END) AS open_n FROM {$this->t( 'actions' )} WHERE batch_id IS NOT NULL GROUP BY batch_id HAVING SUM(CASE WHEN undone_at IS NULL THEN 1 ELSE 0 END) > 0 ORDER BY first_id DESC LIMIT " . max( 0, $limit ),
			ARRAY_A
		);
		$groups = $groups ? $groups : array();
		if ( array() === $groups ) {
			return array();
		}
		$rows   = $this->db()->get_results( "SELECT id, fix_type, user_id, created_at FROM {$this->t( 'actions' )} WHERE id IN ( " . implode( ', ', array_map( 'intval', array_column( $groups, 'first_id' ) ) ) . ' )', ARRAY_A );
		$firsts = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$firsts[ (int) $row['id'] ] = $row;
		}
		$out = array();
		foreach ( $groups as $g ) {
			$first = $firsts[ (int) $g['first_id'] ] ?? array();
			$out[] = array(
				'batch_id'   => (string) $g['batch_id'],
				'fix_type'   => (string) ( $first['fix_type'] ?? '' ),
				'user_id'    => (int) ( $first['user_id'] ?? 0 ),
				'total'      => (int) $g['total'],
				'open'       => (int) $g['open_n'],
				'created_at' => (string) ( $first['created_at'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Decodes a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	private function hydrate( array $row ): array {
		$row['id']         = (int) $row['id'];
		$row['user_id']    = (int) $row['user_id'];
		$row['finding_id'] = null === $row['finding_id'] ? null : (int) $row['finding_id'];
		$row['snapshot']   = $this->dec( $row['snapshot'] ?? null );
		if ( isset( $row['result'] ) ) {
			$row['result'] = self::result_label( (string) $row['result'] );
		}
		return $row;
	}

	/**
	 * The result of a row as it is shown: the sentence for the PENDING marker in the language of the reader,
	 * anything else as it was stored.
	 *
	 * @param string $result Stored result.
	 */
	public static function result_label( string $result ): string {
		return self::PENDING === $result ? __( 'In progress.', 'strata-site-audit' ) : $result;
	}
}
