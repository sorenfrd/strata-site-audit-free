<?php
/**
 * Findings storage.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

use Strata\Analysis\Confidence;
use Strata\Domain\Finding;
use Strata\Domain\ScanView;
use Strata\Engine\ModuleCatalog;

/**
 * Stores findings and remembers ignored and intentional ones across scans.
 */
class FindingRepository extends BaseRepository {
	const IGNORED_OPTION = 'strata_ignored_findings';

	/** Fingerprint => reason of findings accepted as intentional. */
	const INTENTIONAL_OPTION = 'strata_intentional_findings';

	/**
	 * Status of a finding accepted as intentional. The status column holds 10 characters, so the stored
	 * value is `accepted`; the admin calls it Intentional.
	 */
	const INTENTIONAL = 'accepted';

	/** Fingerprint => note of findings the person marked as wrong ("This is wrong"). */
	const WRONG_OPTION = 'strata_wrong_findings';

	/** Status of a finding the person says is mistaken. Like an ignore it is not open; it is kept apart so the mistakes can be listed. */
	const WRONG = 'wrong';

	/** Evidence key that holds the person's note on a finding marked as wrong. */
	const NOTE_KEY = 'wrong_note';

	/** Longest reason kept for an intentional finding. */
	const REASON_MAX = 200;

	/** Evidence key that holds the reason of an intentional finding. */
	const REASON_KEY = 'intentional_reason';

	/** Order of query() and ids(): severity, then reach, then id. */
	private const ORDER = "CASE severity WHEN 'critical' THEN 4 WHEN 'warning' THEN 3 WHEN 'notice' THEN 2 ELSE 1 END DESC, reach DESC, id ASC";

	/**
	 * Adds a finding; applies a remembered ignore or intentional reason, and stamps its confidence.
	 *
	 * @param int     $scan_id Scan.
	 * @param Finding $f       Finding.
	 */
	public function add( int $scan_id, Finding $f ): int {
		$fp       = $f->fingerprint();
		$evidence = $f->evidence;
		$status   = in_array( $fp, $this->ignored(), true ) ? 'ignored' : $f->status;
		$reasons  = $this->intentional();
		if ( isset( $reasons[ $fp ] ) ) {
			$status                       = self::INTENTIONAL;
			$evidence[ self::REASON_KEY ] = $reasons[ $fp ];
		}
		$notes = $this->wrong();
		if ( isset( $notes[ $fp ] ) ) {
			// The newest decision wins: set_status() keeps a fingerprint in one list only.
			$status                     = self::WRONG;
			$evidence[ self::NOTE_KEY ] = $notes[ $fp ];
			unset( $evidence[ self::REASON_KEY ] );
		}
		$evidence = self::confidence_first( $evidence, Confidence::of( $f ) );
		$db       = $this->db();
		// INSERT IGNORE on the (scan_id, fingerprint) key: a finalize step the host killed part way runs again
		// on the next batch and reports the same findings; the first row stays and its id is returned.
		$db->query(
			$db->prepare(
				"INSERT IGNORE INTO {$this->t( 'findings' )} (scan_id, scanner, rule, severity, title, evidence, asset_id, fix_type, status, reach, fingerprint) VALUES (%d, %s, %s, %s, %s, %s, " . ( null === $f->asset_id ? 'NULL' : '%d' ) . ', ' . ( null === $f->fix_type ? 'NULL' : '%s' ) . ', %s, %d, %s)',
				...array_values(
					array_filter(
						array( $scan_id, $f->scanner, $f->rule, $f->severity, $f->title, $this->enc( $evidence ), $f->asset_id, $f->fix_type, $status, $f->reach, $fp ),
						static function ( $v ) {
							return null !== $v;
						}
					)
				)
			)
		);
		$id = (int) $db->insert_id;
		if ( $id > 0 && $db->rows_affected > 0 ) {
			return $id;
		}
		return $this->id_of( $scan_id, $fp );
	}

	/**
	 * Id of the finding of a scan with a fingerprint, or 0 when the scan holds none. One lookup on the
	 * (scan_id, fingerprint) key.
	 *
	 * @param int    $scan_id     Scan.
	 * @param string $fingerprint Fingerprint, see Finding::fingerprint().
	 */
	public function id_of( int $scan_id, string $fingerprint ): int {
		$db = $this->db();
		return (int) $db->get_var( $db->prepare( "SELECT id FROM {$this->t( 'findings' )} WHERE scan_id = %d AND fingerprint = %s", $scan_id, $fingerprint ) );
	}

	/**
	 * One finding.
	 *
	 * @param int $id Finding id.
	 */
	public function get( int $id ): ?Finding {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'findings' )} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Scan id a finding belongs to.
	 *
	 * @param int $id Finding id.
	 */
	public function scan_of( int $id ): ?int {
		$v = $this->db()->get_var( $this->db()->prepare( "SELECT scan_id FROM {$this->t( 'findings' )} WHERE id = %d", $id ) );
		return null === $v ? null : (int) $v;
	}

	/**
	 * Filtered, paginated findings ordered by severity, reach, id.
	 *
	 * @param array<string,mixed> $filters  view (a ScanView, for readers of the current results) or scan_id (one scan, for code running inside a scan), scanner, severity, status, rule, search, asset_id, confidence (one level or a list).
	 * @param int                 $page     Page.
	 * @param int                 $per_page Per page.
	 * @return array{items: Finding[], total: int}
	 */
	public function query( array $filters, int $page = 1, int $per_page = 50 ): array {
		$db     = $this->db();
		$w      = $this->where_sql( $filters );
		$total  = (int) $db->get_var( "SELECT COUNT(*) FROM {$this->t( 'findings' )} WHERE $w" );
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows   = $db->get_results( "SELECT * FROM {$this->t( 'findings' )} WHERE $w ORDER BY " . self::ORDER . ' LIMIT ' . (int) $per_page . ' OFFSET ' . (int) $offset, ARRAY_A );
		return array(
			'items' => array_map( array( $this, 'hydrate' ), $rows ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * The findings query() matches, in its order, as the few fields a batch needs: id, stored fix type,
	 * confidence and the attachment the evidence names (0 for none). At most `$limit` rows; `total` counts
	 * every match.
	 *
	 * @param array<string,mixed> $filters The filters of query().
	 * @param int                 $limit   Most rows.
	 * @return array{ids: array<int, array{id:int, fix_type:?string, confidence:string, attachment_id:int}>, total: int}
	 */
	public function ids( array $filters, int $limit ): array {
		$db    = $this->db();
		$w     = $this->where_sql( $filters );
		$total = (int) $db->get_var( "SELECT COUNT(*) FROM {$this->t( 'findings' )} WHERE $w" );
		// Two reads: the sort carries the ids only, then the evidence of the rows it kept is read by primary key.
		$order = array_map( 'intval', (array) $db->get_col( "SELECT id FROM {$this->t( 'findings' )} WHERE $w ORDER BY " . self::ORDER . ' LIMIT ' . max( 0, $limit ) ) );
		$rows  = array();
		foreach ( array_chunk( $order, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			foreach ( (array) $db->get_results( $db->prepare( "SELECT id, rule, fix_type, evidence FROM {$this->t( 'findings' )} WHERE id IN ($in)", ...$chunk ), ARRAY_A ) as $row ) {
				$rows[ (int) $row['id'] ] = $row;
			}
		}
		$ids = array();
		foreach ( $order as $id ) {
			if ( ! isset( $rows[ $id ] ) ) {
				continue; // Deleted between the two reads.
			}
			$row      = $rows[ $id ];
			$evidence = $this->dec( $row['evidence'] );
			$ids[]    = array(
				'id'            => $id,
				'fix_type'      => null === $row['fix_type'] || '' === $row['fix_type'] ? null : (string) $row['fix_type'],
				// The level the list shows (Recommendations reads Confidence::of()), also for rows stored before the label.
				'confidence'    => Confidence::from( (string) $row['rule'], $evidence ),
				'attachment_id' => (int) ( $evidence['attachment_id'] ?? 0 ),
			);
		}
		return array(
			'ids'   => $ids,
			'total' => $total,
		);
	}

	/**
	 * How many findings of each rule the filters of query() match, the `rule` filter left out (the Type filter
	 * lists every kind the other filters hold). Most findings first, then by rule.
	 *
	 * @param array<string,mixed> $filters The filters of query().
	 * @return array<string,int> Rule => count.
	 */
	public function type_counts( array $filters ): array {
		unset( $filters['rule'] );
		$rows = $this->db()->get_results( "SELECT rule, COUNT(*) AS n FROM {$this->t( 'findings' )} WHERE {$this->where_sql( $filters )} GROUP BY rule ORDER BY n DESC, rule ASC", ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (string) $row['rule'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Prepared WHERE clause for the filters of query().
	 *
	 * @param array<string,mixed> $filters The filters of query().
	 */
	private function where_sql( array $filters ): string {
		$db    = $this->db();
		$where = array( '1=1' );
		if ( isset( $filters['view'] ) && $filters['view'] instanceof ScanView ) {
			$where[] = $this->scope_sql( $filters['view'] );
		} elseif ( isset( $filters['scan_id'] ) ) {
			$where[] = $db->prepare( 'scan_id = %d', (int) $filters['scan_id'] );
		}
		foreach ( array( 'scanner', 'severity', 'status', 'rule' ) as $col ) {
			if ( isset( $filters[ $col ] ) && '' !== $filters[ $col ] ) {
				$values  = (array) $filters[ $col ];
				$place   = implode( ',', array_fill( 0, count( $values ), '%s' ) );
				$where[] = $db->prepare( "$col IN ($place)", ...array_map( 'strval', $values ) );
			}
		}
		if ( ! empty( $filters['asset_id'] ) ) {
			$where[] = $db->prepare( 'asset_id = %d', (int) $filters['asset_id'] );
		}
		// A search for "0" is a search too: only an empty one is no search.
		if ( '' !== (string) ( $filters['search'] ?? '' ) ) {
			$where[] = $db->prepare( 'title LIKE %s', '%' . $db->esc_like( (string) $filters['search'] ) . '%' );
		}
		if ( isset( $filters['confidence'] ) && '' !== $filters['confidence'] && array() !== $filters['confidence'] ) {
			$where[] = $this->confidence_sql( array_map( 'strval', (array) $filters['confidence'] ) );
		}
		return implode( ' AND ', $where );
	}

	/**
	 * A page of a view's open findings in the order of query() (severity, reach, id), read after a place in
	 * that order instead of at an offset. A reader that walks every page this way does not make the database
	 * skip the rows it already read again for each page, and a row deleted between two pages moves no other
	 * row out of the reader's way. Nothing is counted.
	 *
	 * @param ScanView                            $view  View.
	 * @param array{0:string,1:int,2:int}|null    $after The `after` of the page before (severity, reach and id of its last row as stored), or null for the first page.
	 * @param int                                 $limit Most rows.
	 * @return array{items: Finding[], after: array{0:string,1:int,2:int}|null} `after` is null when the page is empty.
	 */
	public function open_after( ScanView $view, ?array $after, int $limit ): array {
		$db    = $this->db();
		$rank  = "CASE severity WHEN 'critical' THEN 4 WHEN 'warning' THEN 3 WHEN 'notice' THEN 2 ELSE 1 END";
		$where = $this->view_sql( $view ) . " AND status = 'open'";
		if ( null !== $after ) {
			$ranks  = array(
				'critical' => 4,
				'warning'  => 3,
				'notice'   => 2,
			);
			$r      = $ranks[ (string) $after[0] ] ?? 1;
			$where .= ' AND ' . $db->prepare( "($rank < %d OR ($rank = %d AND reach < %d) OR ($rank = %d AND reach = %d AND id > %d))", $r, $r, (int) $after[1], $r, (int) $after[1], (int) $after[2] );
		}
		$rows = $db->get_results( "SELECT * FROM {$this->t( 'findings' )} WHERE $where ORDER BY $rank DESC, reach DESC, id ASC LIMIT " . max( 1, $limit ), ARRAY_A );
		$rows = $rows ? $rows : array();
		$last = array() === $rows ? null : $rows[ count( $rows ) - 1 ];
		return array(
			'items' => array_map( array( $this, 'hydrate' ), $rows ),
			'after' => null === $last ? null : array( (string) $last['severity'], (int) $last['reach'], (int) $last['id'] ),
		);
	}

	/**
	 * Open findings of one scan that belong to some assets.
	 *
	 * @param int      $scan_id   Scan.
	 * @param int[]    $asset_ids Asset ids.
	 * @param string[] $rules     Rules.
	 * @return Finding[]
	 */
	public function open_for_assets( int $scan_id, array $asset_ids, array $rules ): array {
		$asset_ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $asset_ids || array() === $rules ) {
			return array();
		}
		$db   = $this->db();
		$ids  = implode( ',', array_fill( 0, count( $asset_ids ), '%d' ) );
		$in   = implode( ',', array_fill( 0, count( $rules ), '%s' ) );
		$rows = $db->get_results( $db->prepare( "SELECT * FROM {$this->t( 'findings' )} WHERE scan_id = %d AND status = 'open' AND asset_id IN ($ids) AND rule IN ($in) ORDER BY id ASC", ...array_merge( array( $scan_id ), $asset_ids, $rules ) ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * The open finding of a rule for each of some assets of one scan, as asset id => finding id, with nothing
	 * else read: no evidence, no Finding built. Where an asset holds two, the newest wins, as when
	 * open_for_assets() is read into a map by asset.
	 *
	 * @param int    $scan_id   Scan.
	 * @param int[]  $asset_ids Asset ids.
	 * @param string $rule      Rule.
	 * @return array<int,int> Asset id => finding id.
	 */
	public function open_ids_for_assets( int $scan_id, array $asset_ids, string $rule ): array {
		$asset_ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $asset_ids ) {
			return array();
		}
		$db   = $this->db();
		$ids  = implode( ',', array_fill( 0, count( $asset_ids ), '%d' ) );
		$rows = $db->get_results( $db->prepare( "SELECT id, asset_id FROM {$this->t( 'findings' )} WHERE scan_id = %d AND status = 'open' AND asset_id IN ($ids) AND rule = %s ORDER BY id ASC", ...array_merge( array( $scan_id ), $asset_ids, array( $rule ) ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['asset_id'] ] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * The confidence level of some findings, as the list shows it (Confidence::from(), also for rows stored
	 * before the label), read by primary key. Ids that do not exist are left out.
	 *
	 * @param int[] $ids Finding ids.
	 * @return array<int,string> Finding id => level.
	 */
	public function confidence_of( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$db  = $this->db();
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			foreach ( (array) $db->get_results( $db->prepare( "SELECT id, rule, evidence FROM {$this->t( 'findings' )} WHERE id IN ($in)", ...$chunk ), ARRAY_A ) as $row ) {
				$out[ (int) $row['id'] ] = Confidence::from( (string) $row['rule'], $this->dec( $row['evidence'] ) );
			}
		}
		return $out;
	}

	/**
	 * The status and title of some findings, read by primary key in one query per 500 ids. Ids that do not exist
	 * are left out.
	 *
	 * @param int[] $ids Finding ids.
	 * @return array<int,array{status:string,title:string}> Finding id => status and title.
	 */
	public function statuses_of( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$db  = $this->db();
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			foreach ( (array) $db->get_results( $db->prepare( "SELECT id, status, title FROM {$this->t( 'findings' )} WHERE id IN ($in)", ...$chunk ), ARRAY_A ) as $row ) {
				$out[ (int) $row['id'] ] = array(
					'status' => (string) $row['status'],
					'title'  => (string) $row['title'],
				);
			}
		}
		return $out;
	}

	/**
	 * All findings of one scan, or of a view (unpaginated).
	 *
	 * @param int|ScanView $scope Scan id, or the view to read.
	 * @return Finding[]
	 */
	public function all( $scope ): array {
		$filters = $scope instanceof ScanView ? array( 'view' => $scope ) : array( 'scan_id' => (int) $scope );
		return $this->query( $filters, 1, PHP_INT_MAX >> 32 )['items'];
	}

	/**
	 * Sets status. Ignoring remembers the fingerprint; accepting as intentional remembers it with its reason
	 * (kept in the evidence too, at most REASON_MAX characters), and any other status forgets both.
	 *
	 * @param int    $id     Finding id.
	 * @param string $status open, fixed, ignored or accepted (self::INTENTIONAL).
	 * @param string $reason Why it is intentional; only for self::INTENTIONAL.
	 */
	public function set_status( int $id, string $status, string $reason = '' ): void {
		$f = $this->get( $id );
		if ( ! $f ) {
			return;
		}
		$fp       = $f->fingerprint();
		$row      = array( 'status' => $status );
		$evidence = $f->evidence;
		if ( self::INTENTIONAL === $status ) {
			$evidence[ self::REASON_KEY ] = self::reason( $reason );
		} else {
			unset( $evidence[ self::REASON_KEY ] );
		}
		if ( self::WRONG === $status ) {
			$evidence[ self::NOTE_KEY ] = self::reason( $reason );
		} else {
			unset( $evidence[ self::NOTE_KEY ] );
		}
		if ( $evidence !== $f->evidence ) {
			$row['evidence'] = $this->enc( $evidence );
		}
		$this->db()->update( $this->t( 'findings' ), $row, array( 'id' => $id ) );
		$ignored = $this->ignored();
		if ( 'ignored' === $status && ! in_array( $fp, $ignored, true ) ) {
			$ignored[] = $fp;
		} elseif ( 'ignored' !== $status ) {
			$ignored = array_values( array_diff( $ignored, array( $fp ) ) );
		}
		update_option( self::IGNORED_OPTION, $ignored, false );
		$reasons = $this->intentional();
		if ( self::INTENTIONAL === $status ) {
			$reasons[ $fp ] = (string) $evidence[ self::REASON_KEY ];
		} else {
			unset( $reasons[ $fp ] );
		}
		update_option( self::INTENTIONAL_OPTION, $reasons, false );
		$notes = $this->wrong();
		if ( self::WRONG === $status ) {
			$notes[ $fp ] = (string) $evidence[ self::NOTE_KEY ];
			update_option( self::WRONG_OPTION, $notes, false );
		} elseif ( isset( $notes[ $fp ] ) ) {
			unset( $notes[ $fp ] );
			update_option( self::WRONG_OPTION, $notes, false );
		}
	}

	/**
	 * Reopens the other copies of a finding that a view holds while they are ignored or intentional: the copy a
	 * later scan made of an ignored finding is ignored by its fingerprint, so undoing the ignore reopens it too.
	 *
	 * @param int      $id   Finding id; FixService reopens this one itself.
	 * @param ScanView $view View, normally the current one.
	 */
	public function reopen_copies( int $id, ScanView $view ): void {
		$db = $this->db();
		$fp = $db->get_var( $db->prepare( "SELECT fingerprint FROM {$this->t( 'findings' )} WHERE id = %d", $id ) );
		if ( null === $fp ) {
			return;
		}
		// The view's SQL is prepared already, so only the rest goes through prepare().
		$rest = $db->prepare( " AND fingerprint = %s AND id <> %d AND status IN ('ignored', %s, %s)", (string) $fp, $id, self::INTENTIONAL, self::WRONG );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- view_sql() and $rest are prepared, the table name is ours.
		$ids = $db->get_col( "SELECT id FROM {$this->t( 'findings' )} WHERE {$this->view_sql( $view )}" . $rest );
		foreach ( (array) $ids as $copy ) {
			$this->set_status( (int) $copy, 'open' );
		}
	}

	/**
	 * A reason as stored: one line of plain text, at most REASON_MAX characters.
	 *
	 * @param string $reason Reason as typed.
	 */
	public static function reason( string $reason ): string {
		$reason = trim( sanitize_text_field( $reason ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, self::REASON_MAX ) : substr( $reason, 0, self::REASON_MAX );
	}

	/**
	 * Rewrites a finding the scan already reported: its severity, title and evidence. For a scanner that checks
	 * its findings after writing them (the builder live check).
	 *
	 * @param int                 $id       Finding id.
	 * @param string              $severity Severity.
	 * @param string              $title    Title.
	 * @param array<string,mixed> $evidence Evidence; keeps the same key.
	 */
	public function revise( int $id, string $severity, string $title, array $evidence ): void {
		$this->db()->update(
			$this->t( 'findings' ),
			array(
				'severity' => $severity,
				'title'    => $title,
				'evidence' => $this->enc( isset( $evidence['confidence'] ) ? self::confidence_first( $evidence, (string) $evidence['confidence'] ) : $evidence ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Evidence with the confidence level as its first key, so the stored JSON starts with
	 * {"confidence":"level" and the filter can match that prefix, never a nested "confidence" key.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @param string              $level    Level.
	 * @return array<string,mixed>
	 */
	private static function confidence_first( array $evidence, string $level ): array {
		unset( $evidence['confidence'] );
		return array( 'confidence' => $level ) + $evidence;
	}

	/**
	 * Deletes a finding a later check in the same scan proved false.
	 *
	 * @param int $id Finding id.
	 */
	public function delete( int $id ): void {
		$this->db()->delete( $this->t( 'findings' ), array( 'id' => $id ) );
	}

	/**
	 * Prepared WHERE term for confidence levels. Rows stamped with a level match on it; rows written before
	 * the label existed match on their rule's default (and the legacy evidence Confidence::LEGACY names).
	 *
	 * @param string[] $levels Levels.
	 */
	private function confidence_sql( array $levels ): string {
		$db    = $this->db();
		$terms = array();
		foreach ( array_values( array_intersect( Confidence::LEVELS, $levels ) ) as $level ) {
			// Strata writes the level as the first key (confidence_first()), so only the top-level key matches.
			$terms[] = $db->prepare( 'evidence LIKE %s', $db->esc_like( '{"confidence":"' . $level . '"' ) . '%' );
			$legacy  = array();
			foreach ( Confidence::RULES as $rule => $default ) {
				if ( isset( Confidence::LEGACY[ $rule ] ) ) {
					list( $key, $value ) = Confidence::LEGACY[ $rule ];
					$seen                = $db->prepare( 'evidence LIKE %s', '%' . $db->esc_like( '"' . $key . '":' . wp_json_encode( $value ) ) . '%' );
					if ( Confidence::CONFIRMED === $level ) {
						$legacy[] = $db->prepare( 'rule = %s', $rule ) . " AND $seen";
					}
					if ( $default === $level ) {
						$legacy[] = $db->prepare( 'rule = %s', $rule ) . " AND NOT $seen";
					}
				} elseif ( $default === $level ) {
					$legacy[] = $db->prepare( 'rule = %s', $rule );
				}
			}
			if ( Confidence::STORED === $level ) {
				$known    = array_keys( Confidence::RULES );
				$legacy[] = $db->prepare( 'rule NOT IN (' . implode( ',', array_fill( 0, count( $known ), '%s' ) ) . ')', ...$known );
			}
			if ( array() !== $legacy ) {
				$terms[] = '(evidence NOT LIKE \'{"confidence":"%\' AND ((' . implode( ') OR (', $legacy ) . ')))';
			}
		}
		return array() === $terms ? '1=0' : '(' . implode( ' OR ', $terms ) . ')';
	}

	/**
	 * Counts per scanner and severity for open findings.
	 *
	 * @param int|ScanView $scope Scan id, or the view to read.
	 * @return array<string, array<string,int>>
	 */
	public function counts( $scope ): array {
		$rows = $this->db()->get_results( "SELECT scanner, severity, COUNT(*) AS n FROM {$this->t( 'findings' )} WHERE {$this->scope_sql( $scope )} AND status = 'open' GROUP BY scanner, severity", ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (string) $row['scanner'] ][ (string) $row['severity'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Open findings per scanner and rule, with their total reach, for the health score.
	 *
	 * @param int|ScanView $scope Scan id, or the view to read.
	 * @return array<string,array<int,array{0:string,1:string,2:int,3:int}>> Scanner => list of (rule, severity, count, reach).
	 */
	public function rule_counts( $scope ): array {
		$rows = $this->db()->get_results( "SELECT scanner, rule, severity, COUNT(*) AS n, SUM(reach) AS reach FROM {$this->t( 'findings' )} WHERE {$this->scope_sql( $scope )} AND status = 'open' GROUP BY scanner, rule, severity", ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (string) $row['scanner'] ][] = array( (string) $row['rule'], (string) $row['severity'], (int) $row['n'], max( (int) $row['n'], (int) $row['reach'] ) );
		}
		return $out;
	}

	/**
	 * Prepared WHERE term for one scan, or for a view: one (scanner, scan) term per module, joined by OR.
	 * A view with no modules matches nothing.
	 *
	 * @param int|ScanView $scope Scan id, or the view to read.
	 */
	private function scope_sql( $scope ): string {
		if ( ! $scope instanceof ScanView ) {
			return $this->db()->prepare( 'scan_id = %d', (int) $scope );
		}
		return $this->view_sql( $scope );
	}

	/**
	 * Prepared WHERE term for the rows of a view. For each module and its scan: the rows the module's
	 * scanner wrote, minus rules another module owns, plus the rules this module owns under another
	 * scanner id. A view with no modules matches nothing.
	 *
	 * A module that a scan could not finish keeps an earlier scan as its source, and the view carries a marker
	 * that names the newest scan that tried it (ScanRepository::record_sources(), ScanView::stale_for()). The
	 * scan-error rows that scan wrote for the module are part of the view too, so the person sees why the area
	 * shows older results, also after later scans of other areas, until a scan completes the area. When the
	 * older scan wrote the same note (the same item was dropped then too), only the newer one is shown.
	 *
	 * Cost: a module read from the view's own scan, or from an older scan with no marker, is one term (two for
	 * a module that owns rules stored under another scanner id). Only a marked module adds one more term and
	 * one lookup on the (scan_id, fingerprint) key.
	 *
	 * @param ScanView $scope View.
	 * @param string   $alias Table alias, with no dot; empty for none.
	 */
	public function view_sql( ScanView $scope, string $alias = '' ): string {
		$db    = $this->db();
		$p     = '' === $alias ? '' : $alias . '.';
		$terms = array();
		foreach ( $scope->sources() as $module => $scan_id ) {
			$module = (string) $module;
			$term   = $db->prepare( "({$p}scanner = %s AND {$p}scan_id = %d", $module, $scan_id );
			$other  = ModuleCatalog::rules_owned_elsewhere( $module );
			if ( array() !== $other ) {
				$term .= ' AND ' . $db->prepare( "{$p}rule NOT IN (" . implode( ',', array_fill( 0, count( $other ), '%s' ) ) . ')', ...$other );
			}
			$term .= ')';
			$own   = ModuleCatalog::rules_of( $module );
			$base  = ModuleCatalog::scanner_of_rule_owner( $module );
			if ( array() !== $own && null !== $base ) {
				$term .= ' OR ' . $db->prepare( "({$p}scanner = %s AND {$p}scan_id = %d AND {$p}rule IN (" . implode( ',', array_fill( 0, count( $own ), '%s' ) ) . '))', $base, $scan_id, ...$own );
			}
			$marker = $scope->stale_for( $module );
			if ( null !== $marker ) {
				// The older scan may hold the same note (the same item was dropped then too): it is shown once,
				// as the scan the marker names wrote it. A lookup on the (scan_id, fingerprint) key, for
				// scan-error rows only. The outer row's column is always named in full: a bare `fingerprint`
				// inside the subquery would be the subquery's own column and compare it with itself.
				$outer   = '' === $alias ? $this->t( 'findings' ) . '.' : $p;
				$terms[] = '((' . $term . ') AND NOT (' . $db->prepare( "{$p}rule = 'scan-error' AND EXISTS (SELECT 1 FROM {$this->t( 'findings' )} note WHERE note.scan_id = %d AND note.fingerprint = {$outer}fingerprint AND note.scanner = %s AND note.rule = 'scan-error')", $marker['scan'], $module ) . '))';
				$terms[] = $db->prepare( "({$p}scanner = %s AND {$p}scan_id = %d AND {$p}rule = 'scan-error')", $module, $marker['scan'] );
				continue;
			}
			$terms[] = $term;
		}
		return array() === $terms ? '1=0' : '(' . implode( ' OR ', $terms ) . ')';
	}

	/**
	 * Moves a remembered ignore from one fingerprint to another, for a finding that changed identity
	 * (a renamed rule). The old fingerprint is removed, so this happens once.
	 *
	 * @param string $from Old fingerprint.
	 * @param string $to   New fingerprint.
	 * @return bool Whether the old fingerprint was ignored.
	 */
	public function move_ignored( string $from, string $to ): bool {
		$ignored = $this->ignored();
		if ( ! in_array( $from, $ignored, true ) ) {
			return false;
		}
		$ignored = array_values( array_diff( $ignored, array( $from ) ) );
		if ( ! in_array( $to, $ignored, true ) ) {
			$ignored[] = $to;
		}
		update_option( self::IGNORED_OPTION, $ignored, false );
		return true;
	}

	/**
	 * Moves what a person decided about a finding (ignored, or intentional with its reason) from one
	 * fingerprint to another, for a finding whose key changed while it stayed the same finding. The old
	 * fingerprint is forgotten, so this happens once: a second call finds nothing and writes nothing. A mark
	 * already on the new fingerprint, of either kind, is the newer decision and stays as it is.
	 *
	 * @param string $from Old fingerprint.
	 * @param string $to   New fingerprint.
	 * @return bool Whether the old fingerprint had a mark.
	 */
	public function move_marks( string $from, string $to ): bool {
		if ( $from === $to ) {
			return false;
		}
		$ignored     = $this->ignored();
		$reasons     = $this->intentional();
		$notes       = $this->wrong();
		$was_ignored = in_array( $from, $ignored, true );
		$had_reason  = isset( $reasons[ $from ] );
		$had_note    = isset( $notes[ $from ] );
		if ( ! $was_ignored && ! $had_reason && ! $had_note ) {
			return false;
		}
		$marked = in_array( $to, $ignored, true ) || isset( $reasons[ $to ] ) || isset( $notes[ $to ] );
		if ( $had_note ) {
			if ( ! $marked ) {
				$notes[ $to ] = $notes[ $from ];
			}
			unset( $notes[ $from ] );
			update_option( self::WRONG_OPTION, $notes, false );
		}
		if ( $was_ignored ) {
			$ignored = array_values( array_diff( $ignored, array( $from ) ) );
			// An intentional mark wins over an ignore when both are set (see add()), so the reason goes first.
			if ( ! $marked && ! $had_reason ) {
				$ignored[] = $to;
			}
			update_option( self::IGNORED_OPTION, $ignored, false );
		}
		if ( $had_reason ) {
			if ( ! $marked ) {
				$reasons[ $to ] = $reasons[ $from ];
			}
			unset( $reasons[ $from ] );
			update_option( self::INTENTIONAL_OPTION, $reasons, false );
		}
		return true;
	}

	/**
	 * Remembered ignored fingerprints.
	 *
	 * @return string[]
	 */
	private function ignored(): array {
		$v = get_option( self::IGNORED_OPTION, array() );
		return is_array( $v ) ? array_values( array_map( 'strval', $v ) ) : array();
	}

	/**
	 * Remembered intentional findings.
	 *
	 * @return array<string,string> Fingerprint => reason.
	 */
	private function intentional(): array {
		$v = get_option( self::INTENTIONAL_OPTION, array() );
		return is_array( $v ) ? array_map( 'strval', $v ) : array();
	}

	/**
	 * Remembered findings marked as wrong.
	 *
	 * @return array<string,string> Fingerprint => note.
	 */
	private function wrong(): array {
		$v = get_option( self::WRONG_OPTION, array() );
		return is_array( $v ) ? array_map( 'strval', $v ) : array();
	}

	/**
	 * Row to Finding.
	 *
	 * @param array<string,mixed> $row Row.
	 */
	private function hydrate( array $row ): Finding {
		$row['evidence'] = $this->dec( $row['evidence'] );
		if ( ! isset( $row['evidence']['key'] ) ) {
			$row['evidence']['key'] = (string) $row['fingerprint'];
		}
		return Finding::from_array( $row );
	}
}
