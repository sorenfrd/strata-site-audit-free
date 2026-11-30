<?php
/**
 * Crawled URLs.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

/**
 * Stores every URL seen during a crawl and where it was found.
 */
class LinkRepository extends BaseRepository {
	/**
	 * Found-on entries kept per URL; the total is still counted. Keeps rows small for sitewide links.
	 */
	const MAX_FOUND_ON = 100;

	/**
	 * Most bytes a text column takes. MySQL refuses the whole row when one value is longer, or is not UTF-8
	 * (wpdb::process_fields), so a value is cut and cleaned here. content_type is varchar(100): a cut at 100
	 * bytes never holds more than 100 characters.
	 */
	const LIMITS = array(
		'final_url'    => 65535,
		'content_type' => 100,
		'error'        => 65535,
	);

	/**
	 * Makes a value fit a text column: valid UTF-8, cut at a character boundary.
	 *
	 * @param mixed $value Value as given.
	 * @param int   $bytes Most bytes to keep.
	 * @return mixed
	 */
	private static function fit( $value, int $bytes ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		return AssetRepository::cut( $value, $bytes );
	}

	/**
	 * The page a found-on entry is on, in one form for the crawl and the builder pass: the page address without
	 * scheme, fragment or trailing slash, lowercase host; the post id when the entry has no address.
	 *
	 * @param array<string,mixed> $entry Found-on entry.
	 */
	public static function page_key( array $entry ): string {
		$url = (string) ( $entry['url'] ?? '' );
		if ( '' !== $url ) {
			$url   = (string) strtok( $url, '#' );
			$parts = wp_parse_url( $url );
			if ( is_array( $parts ) ) {
				$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
				return strtolower( (string) ( $parts['host'] ?? '' ) ) . '/' . trim( (string) ( $parts['path'] ?? '' ), '/' ) . $query;
			}
			return $url;
		}
		return ! empty( $entry['post_id'] ) ? 'post:' . (int) $entry['post_id'] : (string) wp_json_encode( $entry );
	}

	/**
	 * Whether an entry that did not fit in a full list adds a page: only an entry on a page the list does not
	 * hold counts, so found_count beyond the list means there are pages Strata did not keep.
	 *
	 * @param array<int,array<string,mixed>> $kept     Kept entries.
	 * @param array<string,bool>|null        $pages    Page keys of the list, built on first use.
	 * @param array<string,mixed>            $entry    Entry.
	 * @param-out array<string,bool>         $pages
	 */
	private static function counts_past_cap( array $kept, ?array &$pages, array $entry ): bool {
		if ( null === $pages ) {
			$pages = array();
			foreach ( $kept as $one ) {
				$pages[ self::page_key( (array) $one ) ] = true;
			}
		}
		return ! isset( $pages[ self::page_key( $entry ) ] );
	}

	/**
	 * Inserts or updates a URL; found_on entries are merged without duplicates.
	 *
	 * @param int                 $scan_id Scan.
	 * @param string              $url     Absolute URL.
	 * @param array<string,mixed> $data    status, final_url, hops, content_type, error, found_on, internal.
	 */
	public function upsert( int $scan_id, string $url, array $data ): int {
		$existing = $this->get( $scan_id, $url );
		$row      = $this->columns( $data );
		$found    = $existing ? $existing['found_on'] : array();
		$count    = $existing ? (int) $existing['found_count'] : 0;
		$added    = false;
		$pages    = null;
		foreach ( (array) ( $data['found_on'] ?? array() ) as $entry ) {
			if ( in_array( $entry, $found, false ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- compare arrays by value.
				continue;
			}
			if ( count( $found ) < self::MAX_FOUND_ON ) {
				++$count;
				$found[] = $entry;
				$added   = true;
			} elseif ( self::counts_past_cap( $found, $pages, (array) $entry ) ) {
				++$count;
			}
		}
		if ( $added || ! $existing ) {
			$row['found_on'] = $this->enc( $found );
		}
		$row['found_count'] = $count;
		if ( $existing ) {
			$this->db()->update( $this->t( 'links' ), $row, array( 'id' => $existing['id'] ) );
			return (int) $existing['id'];
		}
		$row += array(
			'scan_id'  => $scan_id,
			'url'      => $url,
			'url_hash' => sha1( $url ),
			'hops'     => $this->enc( array() ),
			'internal' => 1,
		);
		return $this->insert( 'links', $row );
	}

	/**
	 * Same result as calling upsert() once per entry, in order, with a few queries per 200 URLs.
	 *
	 * @param int                                                     $scan_id Scan.
	 * @param array<int,array{url:string,data:array<string,mixed>}> $rows    Entries; a URL may repeat.
	 * @param string[]|null                                           $created Set to the URLs whose row this call inserted.
	 * @param-out string[] $created
	 * @return array<string,int> Row id by URL. A URL whose row could not be written is left out.
	 */
	public function upsert_many( int $scan_id, array $rows, ?array &$created = null ): array {
		$created = array();
		$by_url  = array();
		foreach ( $rows as $one ) {
			$by_url[ (string) $one['url'] ][] = (array) $one['data'];
		}
		$ids = array();
		foreach ( array_chunk( $by_url, 200, true ) as $chunk ) {
			$ids += $this->upsert_chunk( $scan_id, $chunk, $created );
		}
		$out = array();
		foreach ( array_keys( $by_url ) as $url ) {
			if ( isset( $ids[ (string) $url ] ) ) {
				$out[ (string) $url ] = $ids[ (string) $url ];
			}
		}
		return $out;
	}

	/**
	 * Merges up to 200 URLs: one read, one insert for new rows, then only the updates needed.
	 *
	 * @param int                                       $scan_id Scan.
	 * @param array<string,array<int,array<mixed>>>     $by_url  Data entries by URL, in order.
	 * @param string[]                                  $created URLs added, appended to.
	 * @return array<string,int>
	 */
	private function upsert_chunk( int $scan_id, array $by_url, array &$created ): array {
		$db     = $this->db();
		$table  = $this->t( 'links' );
		$hashes = array();
		foreach ( array_keys( $by_url ) as $url ) {
			$hashes[ sha1( (string) $url ) ] = (string) $url;
		}
		$existing = array();
		$in       = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$found    = $db->get_results( $db->prepare( "SELECT * FROM $table WHERE scan_id = %d AND url_hash IN ($in)", array_merge( array( $scan_id ), array_keys( $hashes ) ) ), ARRAY_A );
		foreach ( $found ? $found : array() as $row ) {
			if ( isset( $hashes[ $row['url_hash'] ] ) ) {
				$existing[ $hashes[ $row['url_hash'] ] ] = $row;
			}
		}

		$ids     = array();
		$inserts = array();
		$bumps   = array();
		foreach ( $by_url as $url => $entries ) {
			$url   = (string) $url;
			$old   = $existing[ $url ] ?? null;
			$cols  = array();
			$list  = $old ? $this->dec( $old['found_on'] ) : array();
			$was   = $old ? (int) $old['found_count'] : 0;
			$cnt   = $was;
			$add   = false;
			$pages = null;
			foreach ( $entries as $data ) {
				$cols = array_merge( $cols, $this->columns( $data ) );
				foreach ( (array) ( $data['found_on'] ?? array() ) as $entry ) {
					if ( in_array( $entry, $list, false ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- compare arrays by value.
						continue;
					}
					if ( count( $list ) < self::MAX_FOUND_ON ) {
						++$cnt;
						$list[] = $entry;
						$add    = true;
					} elseif ( self::counts_past_cap( $list, $pages, (array) $entry ) ) {
						++$cnt;
					}
				}
			}
			if ( null === $old ) {
				$inserts[ $url ] = array_merge(
					array(
						'scan_id'      => $scan_id,
						'url'          => $url,
						'url_hash'     => sha1( $url ),
						'internal'     => 1,
						'status'       => null,
						'final_url'    => null,
						'hops'         => $this->enc( array() ),
						'content_type' => null,
						'error'        => null,
					),
					$cols,
					array(
						'found_on'    => $this->enc( $list ),
						'found_count' => $cnt,
					)
				);
				continue;
			}
			$ids[ $url ] = (int) $old['id'];
			$changed     = array();
			foreach ( $cols as $col => $value ) {
				if ( $this->differs( $old[ $col ], $value ) ) {
					$changed[ $col ] = $value;
				}
			}
			if ( $add ) {
				$changed['found_on'] = $this->enc( $list );
			}
			if ( $changed ) {
				$changed['found_count'] = $cnt;
				$db->update( $table, $changed, array( 'id' => (int) $old['id'] ) );
			} elseif ( $cnt > $was ) {
				$bumps[ $cnt - $was ][] = (int) $old['id'];
			}
		}

		foreach ( $bumps as $by => $bump_ids ) {
			$in = implode( ',', array_fill( 0, count( $bump_ids ), '%d' ) );
			$db->query( $db->prepare( "UPDATE $table SET found_count = found_count + %d WHERE id IN ($in)", array_merge( array( (int) $by ), $bump_ids ) ) );
		}

		if ( $inserts ) {
			$names  = array_keys( reset( $inserts ) );
			$values = array();
			foreach ( $inserts as $row ) {
				$parts = array();
				$args  = array();
				foreach ( $names as $name ) {
					if ( null === $row[ $name ] ) {
						$parts[] = 'NULL';
						continue;
					}
					$parts[] = is_int( $row[ $name ] ) ? '%d' : '%s';
					$args[]  = $row[ $name ];
				}
				$values[] = $db->prepare( '(' . implode( ',', $parts ) . ')', $args );
			}
			// A refused INSERT is recovered below, so it should not print a database error.
			$quiet  = $db->suppress_errors( true );
			$result = $db->query( "INSERT INTO $table (" . implode( ',', $names ) . ') VALUES ' . implode( ',', $values ) );
			$db->suppress_errors( $quiet );
			if ( false === $result ) {
				// The database refuses the whole statement for one bad value or a row added since the read.
				return $ids + $this->upsert_each( $scan_id, array_intersect_key( $by_url, $inserts ), $created );
			}
			$new_hashes = array_map( 'sha1', array_keys( $inserts ) );
			$in         = implode( ',', array_fill( 0, count( $new_hashes ), '%s' ) );
			$back       = $db->get_results( $db->prepare( "SELECT id, url_hash FROM $table WHERE scan_id = %d AND url_hash IN ($in)", array_merge( array( $scan_id ), $new_hashes ) ), ARRAY_A );
			foreach ( $back ? $back : array() as $row ) {
				$ids[ $hashes[ $row['url_hash'] ] ] = (int) $row['id'];
			}
			foreach ( array_keys( $inserts ) as $url ) {
				if ( isset( $ids[ $url ] ) ) {
					$created[] = (string) $url;
				}
			}
		}
		return $ids;
	}

	/**
	 * Writes URLs one row at a time through upsert(), after a multi-row INSERT failed.
	 *
	 * @param int                                   $scan_id Scan.
	 * @param array<string,array<int,array<mixed>>> $by_url  Data entries by URL, in order.
	 * @param string[]                              $created URLs added, appended to.
	 * @return array<string,int> Row id by URL, only for URLs that have a row.
	 */
	private function upsert_each( int $scan_id, array $by_url, array &$created ): array {
		$ids = array();
		foreach ( $by_url as $url => $entries ) {
			$url = (string) $url;
			$had = $this->has( $scan_id, $url );
			foreach ( $entries as $data ) {
				$this->upsert( $scan_id, $url, $data );
			}
			$row = $this->get( $scan_id, $url );
			if ( null === $row ) {
				continue;
			}
			$ids[ $url ] = (int) $row['id'];
			if ( ! $had ) {
				$created[] = $url;
			}
		}
		return $ids;
	}

	/**
	 * Columns a data array sets, in stored form.
	 *
	 * @param array<string,mixed> $data Data as upsert() takes it.
	 * @return array<string,mixed>
	 */
	private function columns( array $data ): array {
		$row = array();
		foreach ( array( 'status', 'final_url', 'content_type', 'error' ) as $col ) {
			if ( array_key_exists( $col, $data ) ) {
				$row[ $col ] = isset( self::LIMITS[ $col ] ) ? self::fit( $data[ $col ], self::LIMITS[ $col ] ) : $data[ $col ];
			}
		}
		if ( array_key_exists( 'hops', $data ) ) {
			$row['hops'] = $this->enc( $data['hops'] );
		}
		if ( array_key_exists( 'internal', $data ) ) {
			$row['internal'] = $data['internal'] ? 1 : 0;
		}
		return $row;
	}

	/**
	 * Whether a new column value differs from the stored one.
	 *
	 * @param mixed $stored Value read from the table.
	 * @param mixed $value  New value.
	 */
	private function differs( $stored, $value ): bool {
		if ( null === $stored || null === $value ) {
			return $stored !== $value;
		}
		return (string) $stored !== (string) $value;
	}

	/**
	 * Whether the URL is known in this scan.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $url     URL.
	 */
	public function has( int $scan_id, string $url ): bool {
		return null !== $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t( 'links' )} WHERE scan_id = %d AND url_hash = %s", $scan_id, sha1( $url ) ) );
	}

	/**
	 * Which of the URLs already have a row in this scan.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $urls    URLs.
	 * @return array<string,true> Known URLs as keys.
	 */
	public function known( int $scan_id, array $urls ): array {
		$by_hash = array();
		foreach ( $urls as $url ) {
			$by_hash[ sha1( (string) $url ) ] = (string) $url;
		}
		$known = array();
		foreach ( array_chunk( array_keys( $by_hash ), 200 ) as $hashes ) {
			$in   = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
			$rows = $this->db()->get_col( $this->db()->prepare( "SELECT url_hash FROM {$this->t( 'links' )} WHERE scan_id = %d AND url_hash IN ($in)", array_merge( array( $scan_id ), $hashes ) ) );
			foreach ( $rows ? $rows : array() as $hash ) {
				$known[ $by_hash[ (string) $hash ] ] = true;
			}
		}
		return $known;
	}

	/**
	 * One URL row.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $url     URL.
	 * @return array<string,mixed>|null
	 */
	public function get( int $scan_id, string $url ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'links' )} WHERE scan_id = %d AND url_hash = %s", $scan_id, sha1( $url ) ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Whether any of the URLs has a row in this scan that answered 2xx. One query for the whole list, so asking
	 * about an address in its two slash forms costs what asking about one does.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $urls    URLs, a few.
	 */
	public function any_answered_ok( int $scan_id, array $urls ): bool {
		if ( array() === $urls ) {
			return false;
		}
		$hashes = array_map( 'sha1', array_map( 'strval', array_values( $urls ) ) );
		$in     = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		return null !== $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t( 'links' )} WHERE scan_id = %d AND url_hash IN ($in) AND status >= 200 AND status < 300 LIMIT 1", array_merge( array( $scan_id ), $hashes ) ) );
	}

	/**
	 * Filtered, paginated rows.
	 *
	 * @param int                 $scan_id  Scan.
	 * @param array<string,mixed> $filters  status_class (2xx..5xx, error, unchecked), internal, search.
	 * @param int                 $page     Page.
	 * @param int                 $per_page Per page.
	 * @return array{items: array<int,array<string,mixed>>, total: int}
	 */
	public function query( int $scan_id, array $filters, int $page = 1, int $per_page = 50 ): array {
		$db    = $this->db();
		$where = array( $db->prepare( 'scan_id = %d', $scan_id ) );
		$class = (string) ( $filters['status_class'] ?? '' );
		if ( preg_match( '/^([1-5])xx$/', $class, $m ) ) {
			$where[] = $db->prepare( 'status >= %d AND status < %d', (int) $m[1] * 100, (int) $m[1] * 100 + 100 );
		} elseif ( 'error' === $class ) {
			$where[] = 'status = 0';
		} elseif ( 'unchecked' === $class ) {
			$where[] = 'status IS NULL';
		} elseif ( 'broken' === $class ) {
			$where[] = '(status = 0 OR status >= 400)';
		}
		if ( array_key_exists( 'internal', $filters ) && null !== $filters['internal'] && '' !== $filters['internal'] ) {
			$where[] = $db->prepare( 'internal = %d', rest_sanitize_boolean( (string) $filters['internal'] ) ? 1 : 0 );
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[] = $db->prepare( 'url LIKE %s', '%' . $db->esc_like( (string) $filters['search'] ) . '%' );
		}
		$w      = implode( ' AND ', $where );
		$total  = (int) $db->get_var( "SELECT COUNT(*) FROM {$this->t( 'links' )} WHERE $w" );
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows   = $db->get_results( "SELECT * FROM {$this->t( 'links' )} WHERE $w ORDER BY id ASC LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset, ARRAY_A );
		return array(
			'items' => array_map( array( $this, 'hydrate' ), $rows ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * URLs in this scan.
	 *
	 * @param int $scan_id Scan.
	 */
	public function count( int $scan_id ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'links' )} WHERE scan_id = %d", $scan_id ) );
	}

	/**
	 * Count of internal URLs that have been probed.
	 *
	 * @param int $scan_id Scan.
	 */
	public function count_internal_probed( int $scan_id ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'links' )} WHERE scan_id = %d AND internal = 1 AND status IS NOT NULL", $scan_id ) );
	}

	/**
	 * Iterates every row in id order, in pages of 500.
	 *
	 * @param int $scan_id  Scan.
	 * @param int $after_id Only rows with a larger id, to resume an earlier pass.
	 * @return \Generator<int, array<string,mixed>>
	 */
	public function all( int $scan_id, int $after_id = 0 ): \Generator {
		$last = max( 0, $after_id );
		do {
			$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'links' )} WHERE scan_id = %d AND id > %d ORDER BY id ASC LIMIT 500", $scan_id, $last ), ARRAY_A );
			foreach ( $rows ? $rows : array() as $row ) {
				$last = (int) $row['id'];
				yield $this->hydrate( $row );
			}
			$more = $rows && 500 === count( $rows );
		} while ( $more );
	}

	/**
	 * Decodes a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	private function hydrate( array $row ): array {
		$row['id']       = (int) $row['id'];
		$row['scan_id']  = (int) $row['scan_id'];
		$row['status']   = null === $row['status'] ? null : (int) $row['status'];
		$row['internal'] = (bool) (int) $row['internal'];
		$row['hops']     = $this->dec( $row['hops'] );
		$row['found_on']    = $this->dec( $row['found_on'] );
		$row['found_count'] = (int) ( $row['found_count'] ?? 0 );
		unset( $row['url_hash'] );
		return $row;
	}
}
