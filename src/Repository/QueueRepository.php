<?php
/**
 * Pending scanner work.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

use Strata\Domain\WorkItem;

/**
 * FIFO queue per scan and scanner.
 */
class QueueRepository extends BaseRepository {
	/**
	 * Adds an item.
	 *
	 * @param int                 $scan_id Scan.
	 * @param string              $scanner Scanner id.
	 * @param array<string,mixed> $payload Payload.
	 */
	public function push( int $scan_id, string $scanner, array $payload ): int {
		return $this->insert(
			'queue',
			array(
				'scan_id'  => $scan_id,
				'scanner'  => $scanner,
				'payload'  => $this->enc( (object) $payload ),
				'attempts' => 0,
			)
		);
	}

	/** Rows per multi-row INSERT in push_many(). */
	const INSERT_ROWS = 500;

	/**
	 * Adds many items in order, a few hundred per INSERT.
	 *
	 * @param int                              $scan_id  Scan.
	 * @param string                           $scanner  Scanner id.
	 * @param array<int,array<string,mixed>>   $payloads Payloads.
	 */
	public function push_many( int $scan_id, string $scanner, array $payloads ): void {
		foreach ( array_chunk( array_values( $payloads ), self::INSERT_ROWS ) as $chunk ) {
			$rows = array();
			foreach ( $chunk as $payload ) {
				$rows[] = $this->db()->prepare( '(%d, %s, %s, 0)', $scan_id, $scanner, $this->enc( (object) $payload ) );
			}
			$this->db()->query( "INSERT INTO {$this->t( 'queue' )} (scan_id, scanner, payload, attempts) VALUES " . implode( ', ', $rows ) );
		}
	}

	/**
	 * Adds the items not already queued for this scan and scanner (same payload), in order. Reads every
	 * payload queued for the scanner, so it is for small queues, such as at the start of a discover.
	 *
	 * @param int                            $scan_id  Scan.
	 * @param string                         $scanner  Scanner id.
	 * @param array<int,array<string,mixed>> $payloads Payloads.
	 */
	public function push_new( int $scan_id, string $scanner, array $payloads ): void {
		$have = array_flip( (array) $this->db()->get_col( $this->db()->prepare( "SELECT payload FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s", $scan_id, $scanner ) ) );
		$new  = array();
		foreach ( $payloads as $payload ) {
			$json = $this->enc( (object) $payload );
			if ( ! isset( $have[ $json ] ) ) {
				$have[ $json ] = true;
				$new[]         = $payload;
			}
		}
		$this->push_many( $scan_id, $scanner, $new );
	}

	/**
	 * Adds the items not already queued for this scan and scanner (same payload), in order, as push_new() does,
	 * for a queue of any size: it asks only which of the given payloads are queued, INSERT_ROWS of them per
	 * query, and never reads the rest of the queue. The database looks through the scanner's queue rows for
	 * each query (the payload has no index); only the matches come back. The database may compare loosely
	 * (letter case, trailing spaces), so what it returns is compared again here, exactly.
	 *
	 * The limit of this: every query filters all of the scanner's queue rows of the scan once, through the
	 * scan_scanner key. The links discover calls it once per chunk of 500 builder links, so a crawl limit of
	 * 100,000 is at most 200 passes over at most 100,000 rows, and an unlimited crawl of 1,000,000 builder
	 * links is about 2,000 passes over a queue that grows to 1,000,000 rows. If that ever costs too much, the
	 * payload needs a hash column with an index; nothing here is unbounded in memory.
	 *
	 * @param int                            $scan_id  Scan.
	 * @param string                         $scanner  Scanner id.
	 * @param array<int,array<string,mixed>> $payloads Payloads.
	 * @return int How many items were added.
	 */
	public function push_unqueued( int $scan_id, string $scanner, array $payloads ): int {
		$new = array();
		foreach ( array_chunk( array_values( $payloads ), self::INSERT_ROWS ) as $chunk ) {
			$json = array();
			foreach ( $chunk as $payload ) {
				$json[] = $this->enc( (object) $payload );
			}
			$in   = implode( ',', array_fill( 0, count( $json ), '%s' ) );
			$have = array_flip( (array) $this->db()->get_col( $this->db()->prepare( "SELECT payload FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s AND payload IN ($in)", array_merge( array( $scan_id, $scanner ), $json ) ) ) );
			foreach ( $chunk as $i => $payload ) {
				if ( ! isset( $have[ $json[ $i ] ] ) ) {
					$have[ $json[ $i ] ] = true;
					$new[]               = $payload;
				}
			}
		}
		$this->push_many( $scan_id, $scanner, $new );
		return count( $new );
	}

	/**
	 * Distinct payloads queued for a scanner that match a LIKE pattern on the stored JSON.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $scanner Scanner.
	 * @param string $like    LIKE pattern, already escaped.
	 */
	public function count_distinct( int $scan_id, string $scanner, string $like ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(DISTINCT payload) FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s AND payload LIKE %s", $scan_id, $scanner, $like ) );
	}

	/**
	 * Oldest item for a scanner, or null.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $scanner Scanner.
	 */
	public function next( int $scan_id, string $scanner ): ?WorkItem {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s ORDER BY attempts ASC, id ASC LIMIT 1", $scan_id, $scanner ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		return new WorkItem( (int) $row['id'], (int) $row['scan_id'], (string) $row['scanner'], $this->dec( $row['payload'] ), (int) $row['attempts'] );
	}

	/**
	 * Up to $n oldest items for a scanner, lowest ids first.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $scanner Scanner.
	 * @param int    $n       Maximum items; below 1 means 1.
	 * @return WorkItem[]
	 */
	public function next_many( int $scan_id, string $scanner, int $n ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s ORDER BY attempts ASC, id ASC LIMIT %d", $scan_id, $scanner, max( 1, $n ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = new WorkItem( (int) $row['id'], (int) $row['scan_id'], (string) $row['scanner'], $this->dec( $row['payload'] ), (int) $row['attempts'] );
		}
		return $out;
	}

	/**
	 * Removes an item.
	 *
	 * @param int $id Item id.
	 */
	public function delete( int $id ): void {
		$this->db()->delete( $this->t( 'queue' ), array( 'id' => $id ) );
	}

	/**
	 * Increments attempts and returns the new count.
	 *
	 * @param int $id Item id.
	 */
	public function bump_attempts( int $id ): int {
		$this->db()->query( $this->db()->prepare( "UPDATE {$this->t( 'queue' )} SET attempts = attempts + 1 WHERE id = %d", $id ) );
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT attempts FROM {$this->t( 'queue' )} WHERE id = %d", $id ) );
	}

	/**
	 * Items left.
	 *
	 * @param int         $scan_id Scan.
	 * @param string|null $scanner Optional scanner.
	 */
	public function count( int $scan_id, ?string $scanner = null ): int {
		if ( null === $scanner ) {
			return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'queue' )} WHERE scan_id = %d", $scan_id ) );
		}
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'queue' )} WHERE scan_id = %d AND scanner = %s", $scan_id, $scanner ) );
	}

	/**
	 * Deletes all items of a scan, or only those of one scanner.
	 *
	 * @param int         $scan_id Scan.
	 * @param string|null $scanner Optional scanner.
	 */
	public function clear( int $scan_id, ?string $scanner = null ): void {
		$where = array( 'scan_id' => $scan_id );
		if ( null !== $scanner ) {
			$where['scanner'] = $scanner;
		}
		$this->db()->delete( $this->t( 'queue' ), $where );
	}
}
