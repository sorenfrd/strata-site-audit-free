<?php
/**
 * Inventory of assets and their usages.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

use Strata\Domain\Asset;
use Strata\Domain\Usage;

/**
 * Stores assets and where they are used.
 */
class AssetRepository extends BaseRepository {
	/**
	 * Adds an asset.
	 *
	 * @param int   $scan_id Scan.
	 * @param Asset $a       Asset.
	 */
	public function add( int $scan_id, Asset $a ): int {
		$key = self::storable_key( $a->key );
		// INSERT IGNORE on the (scan_id, hash) key: a retried batch that re-adds the same asset keeps the
		// first row. The hash is hex, so MySQL's case-insensitive collations cannot merge distinct keys.
		$this->db()->query(
			$this->db()->prepare(
				"INSERT IGNORE INTO {$this->t( 'assets' )} (scan_id, kind, source, asset_key, label, meta, hash) VALUES (%d, %s, %s, %s, %s, %s, %s)",
				$scan_id,
				$a->kind,
				$a->source,
				$key,
				mb_substr( $a->label, 0, 255 ),
				$this->enc( (object) $a->meta ),
				self::hash_of( $a->kind, $key )
			)
		);
		$id = (int) $this->db()->insert_id;
		if ( $id > 0 && $this->db()->rows_affected > 0 ) {
			return $id;
		}
		$found = $this->find( $scan_id, $a->kind, $a->key );
		return $found ? (int) $found->id : 0;
	}

	/**
	 * asset_key is varchar(191); MySQL without strict mode would truncate a longer key silently and
	 * nothing would find it again. Keys over the limit keep a readable prefix plus a hash.
	 *
	 * @param string $key Natural key.
	 */
	public static function storable_key( string $key ): string {
		return strlen( $key ) <= 191 ? $key : self::cut( $key, 150 ) . ':' . md5( $key );
	}

	/**
	 * The first bytes of a string, backed off to a character boundary so the cut never splits a UTF-8 character.
	 * Invalid bytes in the text are dropped first (scrub()), so a bad byte in the middle never costs the text after it.
	 *
	 * @param string    $text  Text.
	 * @param int       $bytes Most bytes to keep.
	 * @param bool|null $mb    Whether to use mbstring; null uses it when it exists (a test seam).
	 */
	public static function cut( string $text, int $bytes, ?bool $mb = null ): string {
		$text = self::scrub( $text, $mb );
		if ( $mb ?? function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $text, 0, $bytes, 'UTF-8' );
		}
		$cut = substr( $text, 0, $bytes );
		// Drop a trailing partial character, one byte at a time, until what is left is valid UTF-8.
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}
		return $cut;
	}

	/**
	 * The text with every byte that is not part of valid UTF-8 removed. Done here, not by WordPress, whose
	 * wp_check_invalid_utf8() depends on the WordPress version and on the blog charset.
	 *
	 * @param string    $text Text.
	 * @param bool|null $mb   Whether to use mbstring; null uses it when it exists (a test seam).
	 */
	public static function scrub( string $text, ?bool $mb = null ): string {
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		if ( $mb ?? function_exists( 'mb_scrub' ) ) {
			// mb_scrub() puts a substitute character where a byte was dropped: set none for this call so it removes.
			$was = mb_substitute_character();
			mb_substitute_character( 'none' );
			try {
				return mb_scrub( $text, 'UTF-8' );
			} finally {
				mb_substitute_character( $was );
			}
		}
		$valid = '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/';
		preg_match_all( $valid, $text, $found );
		return implode( '', $found[0] );
	}

	/**
	 * Binary-safe identity of an asset within a scan.
	 *
	 * @param string $kind Kind.
	 * @param string $key  Stored key.
	 */
	public static function hash_of( string $kind, string $key ): string {
		return sha1( $kind . '|' . $key );
	}

	/**
	 * Source text of a code unit, kept in a companion code_source asset so unit lists stay light.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $unit_key Code unit key.
	 */
	public function code_of( int $scan_id, string $unit_key ): string {
		$src = $this->find( $scan_id, 'code_source', $unit_key );
		return $src ? (string) ( $src->meta['code'] ?? '' ) : '';
	}

	/**
	 * The source text a scan stored for a code unit, from the newest scan whose copy has exactly this
	 * fingerprint (CodeBlocks::hash), or null when no stored copy matches (none kept, or cut short).
	 *
	 * @param string $unit_key  Code unit key.
	 * @param string $code_hash Fingerprint of the code the scan saw.
	 */
	public function scanned_code( string $unit_key, string $code_hash ): ?string {
		if ( '' === $code_hash ) {
			return null;
		}
		$rows = $this->db()->get_col( $this->db()->prepare( "SELECT meta FROM {$this->t( 'assets' )} WHERE hash = %s ORDER BY scan_id DESC LIMIT 5", self::hash_of( 'code_source', self::storable_key( $unit_key ) ) ) );
		foreach ( $rows as $json ) {
			$code = (string) ( $this->dec( is_string( $json ) ? $json : null )['code'] ?? '' );
			if ( \Strata\Analysis\CodeBlocks::hash( $code ) === $code_hash ) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * Source text for a code unit asset id (same scan, same key).
	 *
	 * @param int $unit_asset_id code_unit asset id.
	 */
	public function code_for_unit( int $unit_asset_id ): string {
		// By the unit's own key through find(), which compares the binary hash: joined on the key column, MySQL
		// (whose collation ignores case) could answer with the source of `Header.php` for `header.php`.
		$unit = $this->db()->get_row( $this->db()->prepare( "SELECT scan_id, asset_key FROM {$this->t( 'assets' )} WHERE id = %d", $unit_asset_id ), ARRAY_A );
		return is_array( $unit ) ? $this->code_of( (int) $unit['scan_id'], (string) $unit['asset_key'] ) : '';
	}

	/**
	 * Returns the id of an existing asset with this kind and key, or adds it.
	 *
	 * @param int   $scan_id Scan.
	 * @param Asset $a       Asset.
	 */
	public function find_or_add( int $scan_id, Asset $a ): int {
		$found = $this->find( $scan_id, $a->kind, $a->key );
		return $found ? (int) $found->id : $this->add( $scan_id, $a );
	}

	/**
	 * Replaces an asset's meta. Returns false when the database refused the update.
	 *
	 * @param int                 $id   Asset id.
	 * @param array<string,mixed> $meta Meta.
	 */
	public function update_meta( int $id, array $meta ): bool {
		return false !== $this->db()->update( $this->t( 'assets' ), array( 'meta' => $this->enc( (object) $meta ) ), array( 'id' => $id ) );
	}

	/**
	 * Id of one asset by key, without reading its meta; 0 when there is none.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @param string $key     Key.
	 */
	public function find_id( int $scan_id, string $kind, string $key ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t( 'assets' )} WHERE scan_id = %d AND hash = %s LIMIT 1", $scan_id, self::hash_of( $kind, self::storable_key( $key ) ) ) );
	}

	/**
	 * Ids of the assets of a kind with these keys, in one query whatever the number of keys. Keys the scan
	 * does not hold are absent. Every key is one value in the query, so callers must bound the list (the trash
	 * route sends at most MediaTrash::PER_REQUEST ids).
	 *
	 * @param int      $scan_id Scan.
	 * @param string   $kind    Kind.
	 * @param string[] $keys    Keys.
	 * @return array<string,int> Asset id by key.
	 */
	public function find_ids( int $scan_id, string $kind, array $keys ): array {
		$by_hash = array();
		foreach ( $keys as $key ) {
			$by_hash[ self::hash_of( $kind, self::storable_key( (string) $key ) ) ] = (string) $key;
		}
		if ( array() === $by_hash ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $by_hash ), '%s' ) );
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT id, hash FROM {$this->t( 'assets' )} WHERE scan_id = %d AND hash IN ($in)", $scan_id, ...array_map( 'strval', array_keys( $by_hash ) ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			if ( isset( $by_hash[ (string) $row['hash'] ] ) ) {
				$out[ $by_hash[ (string) $row['hash'] ] ] = (int) $row['id'];
			}
		}
		return $out;
	}

	/**
	 * The meta of the assets of a kind with these keys, in one query whatever the number of keys. Keys the scan
	 * does not hold are absent. Every key is one value in the query and every meta is read whole, so callers
	 * bound the list and ask only for a kind whose meta is small (a code unit keeps its code in another asset).
	 *
	 * @param int      $scan_id Scan.
	 * @param string   $kind    Kind.
	 * @param string[] $keys    Keys.
	 * @return array<string,array<string,mixed>> Meta by key.
	 */
	public function meta_of( int $scan_id, string $kind, array $keys ): array {
		$by_hash = array();
		foreach ( $keys as $key ) {
			$by_hash[ self::hash_of( $kind, self::storable_key( (string) $key ) ) ] = (string) $key;
		}
		if ( array() === $by_hash ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $by_hash ), '%s' ) );
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT hash, meta FROM {$this->t( 'assets' )} WHERE scan_id = %d AND hash IN ($in)", $scan_id, ...array_map( 'strval', array_keys( $by_hash ) ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			if ( isset( $by_hash[ (string) $row['hash'] ] ) ) {
				$out[ $by_hash[ (string) $row['hash'] ] ] = $this->dec( $row['meta'] );
			}
		}
		return $out;
	}

	/**
	 * Asset by id.
	 *
	 * @param int $id Asset id.
	 */
	public function get( int $id ): ?Asset {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Assets by id, in the order asked. Ids that do not exist are left out.
	 *
	 * @param int[] $ids Asset ids.
	 * @return Asset[]
	 */
	public function get_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE id IN ($in)", ...$ids ), ARRAY_A );
		$found = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$found[ (int) $row['id'] ] = $this->hydrate( $row );
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$out[] = $found[ $id ];
			}
		}
		return $out;
	}

	/**
	 * Assets of a kind.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @return Asset[]
	 */
	public function by_kind( int $scan_id, string $kind ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s ORDER BY id ASC", $scan_id, $kind ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Assets of one kind, in pages of 50, as a generator: for large kinds that must not all sit in memory.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @param int    $size    Rows per query.
	 * @return iterable<Asset>
	 */
	public function each_by_kind( int $scan_id, string $kind, int $size = 50 ): iterable {
		$after = 0;
		while ( true ) {
			$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s AND id > %d ORDER BY id ASC LIMIT " . max( 1, $size ), $scan_id, $kind, $after ), ARRAY_A );
			if ( ! $rows ) {
				return;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				yield $this->hydrate( $row );
			}
		}
	}

	/**
	 * Up to $limit assets of a kind after an asset id, lowest ids first: one page of a cursor walk.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @param int    $after   Asset id the previous page ended on; 0 to start.
	 * @param int    $limit   Rows.
	 * @return Asset[]
	 */
	public function page_by_kind( int $scan_id, string $kind, int $after, int $limit ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s AND id > %d ORDER BY id ASC LIMIT %d", $scan_id, $kind, $after, max( 1, $limit ) ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * The hashes shared by more than one asset of a kind, read from the `"hash":"<32 hex>"` entry of the asset
	 * meta (media assets), grouped in SQL. Ordered by the lowest asset id of each group, so pages are stable.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @param int    $offset  Groups to skip.
	 * @param int    $limit   Groups to return.
	 * @return string[]
	 */
	public function shared_meta_hashes( int $scan_id, string $kind, int $offset, int $limit ): array {
		$db  = $this->db();
		$sql = "SELECT SUBSTRING(meta, LOCATE('\"hash\":\"', meta) + 8, 32) AS h, MIN(id) AS first FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s AND meta LIKE %s AND meta NOT LIKE %s GROUP BY h HAVING COUNT(*) > 1 ORDER BY first ASC LIMIT %d OFFSET %d";
		return array_map( 'strval', (array) $db->get_col( $db->prepare( $sql, $scan_id, $kind, '%' . $db->esc_like( '"hash":"' ) . '%', '%' . $db->esc_like( '"hash":""' ) . '%', max( 1, $limit ), max( 0, $offset ) ) ) );
	}

	/**
	 * Assets of a kind whose meta hash is one of the given hashes (see shared_meta_hashes()), lowest ids first.
	 *
	 * @param int      $scan_id Scan.
	 * @param string   $kind    Kind.
	 * @param string[] $hashes  Hashes.
	 * @return Asset[]
	 */
	public function by_meta_hashes( int $scan_id, string $kind, array $hashes ): array {
		$hashes = array_values( array_unique( array_map( 'strval', $hashes ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$db   = $this->db();
		$in   = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$sql  = "SELECT * FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s AND meta LIKE %s AND SUBSTRING(meta, LOCATE('\"hash\":\"', meta) + 8, 32) IN ($in) ORDER BY id ASC";
		$rows = $db->get_results( $db->prepare( $sql, $scan_id, $kind, '%' . $db->esc_like( '"hash":"' ) . '%', ...$hashes ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Listing rows of a scan's code units, read with only the columns a row needs and without the code or
	 * the PHP facts (only how many hooks they add). A language narrows the read in SQL, so the CSS screen
	 * never decodes PHP units and their facts.
	 *
	 * @param int    $scan_id  Scan.
	 * @param string $language Only units of this language, or '' for all.
	 * @return array<int,array{id:int, key:string, label:string, source:string, meta:array<string,mixed>, hooks:int}>
	 */
	public function code_unit_rows( int $scan_id, string $language = '' ): array {
		$db    = $this->db();
		$lang  = '' === $language ? '' : $db->prepare( ' AND meta LIKE %s', '%' . $db->esc_like( '"language":' . (string) wp_json_encode( $language ) ) . '%' );
		$out   = array();
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $lang is prepared above.
			$rows = (array) $db->get_results( $db->prepare( "SELECT id, source, asset_key, label, meta FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = 'code_unit' AND id > %d$lang ORDER BY id ASC LIMIT 500", $scan_id, $after ), ARRAY_A );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$meta  = $this->dec( $row['meta'] );
				$facts = is_array( $meta['facts'] ?? null ) ? $meta['facts'] : array();
				unset( $meta['code'], $meta['facts'] );
				if ( '' !== $language && ( $meta['language'] ?? '' ) !== $language ) {
					continue;
				}
				$out[] = array(
					'id'     => (int) $row['id'],
					'key'    => (string) $row['asset_key'],
					'label'  => (string) $row['label'],
					'source' => (string) $row['source'],
					'meta'   => $meta,
					'hooks'  => count( (array) ( $facts['hooks_added'] ?? array() ) ),
				);
			}
			$full = 500 === count( $rows );
		} while ( $full );
		return $out;
	}

	/**
	 * A scan's code units as assets for the cross-unit checks, read in pages of 500 with only the columns an
	 * asset needs. The PHP facts are kept for PHP units only (other units have none worth decoding).
	 *
	 * @param int $scan_id Scan.
	 * @return Asset[]
	 */
	public function code_unit_assets( int $scan_id ): array {
		$out   = array();
		$after = 0;
		do {
			$rows = (array) $this->db()->get_results( $this->db()->prepare( "SELECT id, kind, source, asset_key, label, meta FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = 'code_unit' AND id > %d ORDER BY id ASC LIMIT 500", $scan_id, $after ), ARRAY_A );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$meta  = $this->dec( $row['meta'] );
				unset( $meta['code'] );
				if ( 'php' !== ( $meta['language'] ?? '' ) ) {
					unset( $meta['facts'] );
				}
				$out[] = new Asset( 'code_unit', (string) $row['source'], (string) $row['asset_key'], (string) $row['label'], $meta, (int) $row['id'] );
			}
			$full = 500 === count( $rows );
		} while ( $full );
		return $out;
	}

	/**
	 * How many assets of a kind the scan has.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 */
	public function count_by_kind( int $scan_id, string $kind ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t( 'assets' )} WHERE scan_id = %d AND kind = %s", $scan_id, $kind ) );
	}

	/**
	 * One asset by key.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @param string $key     Key.
	 */
	public function find( int $scan_id, string $kind, string $key ): ?Asset {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'assets' )} WHERE scan_id = %d AND hash = %s LIMIT 1", $scan_id, self::hash_of( $kind, self::storable_key( $key ) ) ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Records a usage.
	 *
	 * @param int   $scan_id Scan.
	 * @param Usage $u       Usage.
	 */
	public function add_usage( int $scan_id, Usage $u ): void {
		$context = $this->enc( (object) $u->context );
		// INSERT IGNORE: the same use recorded twice (a retried batch) is one row.
		$this->db()->query(
			$this->db()->prepare(
				"INSERT IGNORE INTO {$this->t( 'usages' )} (scan_id, asset_id, object_type, object_id, context, ctx_hash) VALUES (%d, %d, %s, %d, %s, %s)",
				$scan_id,
				$u->asset_id,
				$u->object_type,
				$u->object_id,
				$context,
				md5( $context )
			)
		);
	}

	/**
	 * Records several usages, in one INSERT IGNORE per 200 rows: the same rows as add_usage() per usage, so a
	 * use recorded twice is still one row. An empty list sends no query.
	 *
	 * @param int     $scan_id Scan.
	 * @param Usage[] $usages  Usages.
	 */
	public function add_usages( int $scan_id, array $usages ): void {
		foreach ( array_chunk( $usages, 200 ) as $chunk ) {
			$rows = array();
			$args = array();
			foreach ( $chunk as $u ) {
				$context = $this->enc( (object) $u->context );
				$rows[]  = '(%d, %d, %s, %d, %s, %s)';
				array_push( $args, $scan_id, $u->asset_id, $u->object_type, $u->object_id, $context, md5( $context ) );
			}
			$this->db()->query( $this->db()->prepare( "INSERT IGNORE INTO {$this->t( 'usages' )} (scan_id, asset_id, object_type, object_id, context, ctx_hash) VALUES " . implode( ', ', $rows ), ...$args ) );
		}
	}

	/**
	 * The most used assets of a kind whose key starts with a prefix, with their usage counts: most used first,
	 * then lowest id. Assets with no usage are left out. Counted in SQL.
	 *
	 * @param int    $scan_id    Scan.
	 * @param string $kind       Kind.
	 * @param string $key_prefix Literal start of the asset key.
	 * @param int    $offset     Assets to skip.
	 * @param int    $limit      Assets to return.
	 * @return array<int,int> Usage count by asset id, in order.
	 */
	public function most_used( int $scan_id, string $kind, string $key_prefix, int $offset, int $limit ): array {
		$db   = $this->db();
		$sql  = "SELECT a.id AS id, COUNT(*) AS n FROM {$this->t( 'assets' )} a INNER JOIN {$this->t( 'usages' )} u ON u.asset_id = a.id WHERE a.scan_id = %d AND a.kind = %s AND a.asset_key LIKE %s GROUP BY a.id ORDER BY n DESC, a.id ASC LIMIT %d OFFSET %d";
		$rows = $db->get_results( $db->prepare( $sql, $scan_id, $kind, $db->esc_like( $key_prefix ) . '%', max( 1, $limit ), max( 0, $offset ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Usages of an asset.
	 *
	 * @param int $asset_id Asset.
	 * @return Usage[]
	 */
	public function usages( int $asset_id ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'usages' )} WHERE asset_id = %d ORDER BY id ASC", $asset_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[] = new Usage( (int) $row['asset_id'], (string) $row['object_type'], (int) $row['object_id'], $this->dec( $row['context'] ) );
		}
		return $out;
	}

	/**
	 * Every usage of every asset of a kind in one scan, grouped by asset id.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Asset kind.
	 * @return array<int, Usage[]>
	 */
	public function usages_by_asset( int $scan_id, string $kind ): array {
		$sql  = "SELECT u.* FROM {$this->t( 'usages' )} u INNER JOIN {$this->t( 'assets' )} a ON a.id = u.asset_id WHERE a.scan_id = %d AND a.kind = %s ORDER BY u.id ASC";
		$rows = $this->db()->get_results( $this->db()->prepare( $sql, $scan_id, $kind ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['asset_id'] ][] = new Usage( (int) $row['asset_id'], (string) $row['object_type'], (int) $row['object_id'], $this->dec( $row['context'] ) );
		}
		return $out;
	}

	/**
	 * How many uses each asset of a kind has, how many of them show its alt text, and how many are an img tag
	 * of it with an empty alt (`alt_empty`, the pages Add alt text can fill), without reading the usage rows
	 * into memory. Assets with no use are absent.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Asset kind.
	 * @return array<int, array{uses:int, needs_alt:int, alt_empty:int}>
	 */
	public function usage_summary( int $scan_id, string $kind ): array {
		$sql  = "SELECT u.asset_id AS id, COUNT(*) AS n, SUM(CASE WHEN u.context LIKE %s THEN 1 ELSE 0 END) AS alt, SUM(CASE WHEN u.context LIKE %s THEN 1 ELSE 0 END) AS alt_empty FROM {$this->t( 'usages' )} u INNER JOIN {$this->t( 'assets' )} a ON a.id = u.asset_id WHERE a.scan_id = %d AND a.kind = %s GROUP BY u.asset_id";
		$rows = $this->db()->get_results( $this->db()->prepare( $sql, '%' . $this->db()->esc_like( '"needs_alt":true' ) . '%', '%' . $this->db()->esc_like( '"alt_empty":true' ) . '%', $scan_id, $kind ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = array(
				'uses'      => (int) $row['n'],
				'needs_alt' => (int) $row['alt'],
				'alt_empty' => (int) $row['alt_empty'],
			);
		}
		return $out;
	}

	/**
	 * usage_summary() for the given assets only.
	 *
	 * @param int[] $asset_ids Asset ids.
	 * @return array<int, array{uses:int, needs_alt:int, alt_empty:int}>
	 */
	public function usage_summary_of( array $asset_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql  = "SELECT asset_id AS id, COUNT(*) AS n, SUM(CASE WHEN context LIKE %s THEN 1 ELSE 0 END) AS alt, SUM(CASE WHEN context LIKE %s THEN 1 ELSE 0 END) AS alt_empty FROM {$this->t( 'usages' )} WHERE asset_id IN ($in) GROUP BY asset_id";
		$rows = $this->db()->get_results( $this->db()->prepare( $sql, '%' . $this->db()->esc_like( '"needs_alt":true' ) . '%', '%' . $this->db()->esc_like( '"alt_empty":true' ) . '%', ...$ids ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = array(
				'uses'      => (int) $row['n'],
				'needs_alt' => (int) $row['alt'],
				'alt_empty' => (int) $row['alt_empty'],
			);
		}
		return $out;
	}

	/**
	 * Usages of the given assets, grouped by asset id, each group in usage order.
	 *
	 * @param int[] $asset_ids Asset ids.
	 * @return array<int, Usage[]>
	 */
	public function usages_of( array $asset_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'usages' )} WHERE asset_id IN ($in) ORDER BY id ASC", ...$ids ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['asset_id'] ][] = new Usage( (int) $row['asset_id'], (string) $row['object_type'], (int) $row['object_id'], $this->dec( $row['context'] ) );
		}
		return $out;
	}

	/**
	 * The first usages of an asset: post usages of published posts, then other posts, then other usages,
	 * each group by usage id. One query, with the limit in SQL.
	 *
	 * @param int $asset_id Asset.
	 * @param int $limit    Rows.
	 * @return Usage[]
	 */
	public function first_usages( int $asset_id, int $limit ): array {
		$db   = $this->db();
		$sql  = "SELECT u.* FROM {$this->t( 'usages' )} u LEFT JOIN {$db->posts} p ON u.object_type = 'post' AND p.ID = u.object_id WHERE u.asset_id = %d ORDER BY CASE WHEN u.object_type = 'post' AND p.post_status = 'publish' THEN 0 WHEN u.object_type = 'post' THEN 1 ELSE 2 END ASC, u.id ASC LIMIT %d";
		$rows = $db->get_results( $db->prepare( $sql, $asset_id, max( 1, $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[] = new Usage( (int) $row['asset_id'], (string) $row['object_type'], (int) $row['object_id'], $this->dec( $row['context'] ) );
		}
		return $out;
	}

	/**
	 * first_usages() for several assets in one query: up to $limit usages of each, in the same order. Every
	 * asset is its own limited subquery and the subqueries are joined with UNION ALL, so no more than $limit rows
	 * of an asset come back. The limit applies after the order, though: every usage row of an asset is read and
	 * sorted to find its first ones, so the cost follows the usages of the assets asked for, and a caller asks
	 * only for the assets whose usages it needs. Assets with no usage are absent.
	 *
	 * @param int[] $asset_ids Asset ids. The caller bounds the list (one page of a walk): each id is a subquery.
	 * @param int   $limit     Rows per asset.
	 * @return array<int, Usage[]> Usages by asset id.
	 */
	public function first_usages_of( array $asset_ids, int $limit ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$db    = $this->db();
		$parts = array();
		$args  = array();
		foreach ( $ids as $i => $id ) {
			$parts[] = "SELECT * FROM ( SELECT u.*, CASE WHEN u.object_type = 'post' AND p.post_status = 'publish' THEN 0 WHEN u.object_type = 'post' THEN 1 ELSE 2 END AS place_rank FROM {$this->t( 'usages' )} u LEFT JOIN {$db->posts} p ON u.object_type = 'post' AND p.ID = u.object_id WHERE u.asset_id = %d ORDER BY place_rank ASC, u.id ASC LIMIT %d ) AS first_{$i}";
			$args[]  = $id;
			$args[]  = max( 1, $limit );
		}
		$rows = $db->get_results( $db->prepare( implode( ' UNION ALL ', $parts ), ...$args ), ARRAY_A );
		$rows = $rows ? $rows : array();
		// UNION ALL promises no order, so each asset's rows are put in the order first_usages() gives them.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( (int) $a['asset_id'], (int) $a['place_rank'], (int) $a['id'] ) <=> array( (int) $b['asset_id'], (int) $b['place_rank'], (int) $b['id'] );
			}
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['asset_id'] ][] = new Usage( (int) $row['asset_id'], (string) $row['object_type'], (int) $row['object_id'], $this->dec( $row['context'] ) );
		}
		return $out;
	}

	/**
	 * Distinct posts, other places and total uses per asset, in one grouped query. The use count is read from
	 * the context, where "uses" is the first key. Assets with no usage are absent.
	 *
	 * @param int[] $asset_ids Asset ids.
	 * @return array<int, array{posts:int, others:int, uses:int}>
	 */
	public function usage_totals_of( array $asset_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $asset_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql  = "SELECT asset_id AS id, COUNT(DISTINCT CASE WHEN object_type = 'post' THEN object_id END) AS posts, SUM(CASE WHEN object_type <> 'post' THEN 1 ELSE 0 END) AS others, SUM( 0 + SUBSTR( context, INSTR( context, '\"uses\":' ) + 7, 12 ) ) AS uses FROM {$this->t( 'usages' )} WHERE asset_id IN ($in) GROUP BY asset_id";
		$rows = $this->db()->get_results( $this->db()->prepare( $sql, ...$ids ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = array(
				'posts'  => (int) $row['posts'],
				'others' => (int) $row['others'],
				'uses'   => (int) $row['uses'],
			);
		}
		return $out;
	}

	/**
	 * Ids of the assets of a kind, in one scan, that have a usage on one object.
	 *
	 * @param int    $scan_id     Scan.
	 * @param string $kind        Asset kind.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return int[] Lowest ids first.
	 */
	public function asset_ids_on( int $scan_id, string $kind, string $object_type, int $object_id ): array {
		$sql = "SELECT DISTINCT a.id FROM {$this->t( 'assets' )} a INNER JOIN {$this->t( 'usages' )} u ON u.asset_id = a.id WHERE a.scan_id = %d AND a.kind = %s AND u.object_type = %s AND u.object_id = %d ORDER BY a.id ASC";
		return array_map( 'intval', (array) $this->db()->get_col( $this->db()->prepare( $sql, $scan_id, $kind, $object_type, $object_id ) ) );
	}

	/**
	 * Assets of the given kinds used only in posts, none of them published, with the statuses of those posts
	 * (each once, in the order of the usages). One query counts uses and published uses per asset; a second
	 * reads the statuses of the assets it finds.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $kinds   Asset kinds.
	 * @return array<int, string[]> Statuses by asset id, lowest ids first.
	 */
	public function unpublished_only( int $scan_id, array $kinds ): array {
		$kinds = array_values( array_map( 'strval', $kinds ) );
		if ( array() === $kinds ) {
			return array();
		}
		$db    = $this->db();
		$in    = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$posts = $db->posts;
		$sql   = "SELECT a.id FROM {$this->t( 'assets' )} a INNER JOIN {$this->t( 'usages' )} u ON u.asset_id = a.id LEFT JOIN {$posts} p ON p.ID = u.object_id AND u.object_type = 'post' WHERE a.scan_id = %d AND a.kind IN ($in) GROUP BY a.id HAVING SUM(CASE WHEN u.object_type = 'post' THEN 1 ELSE 0 END) = COUNT(*) AND SUM(CASE WHEN p.post_status = 'publish' THEN 1 ELSE 0 END) = 0 ORDER BY a.id ASC";
		$ids   = array_map( 'intval', (array) $db->get_col( $db->prepare( $sql, $scan_id, ...$kinds ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array_fill_keys( $ids, array() );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql = "SELECT u.asset_id, p.post_status FROM {$this->t( 'usages' )} u LEFT JOIN {$posts} p ON p.ID = u.object_id WHERE u.asset_id IN ($in) ORDER BY u.id ASC";
		foreach ( (array) $db->get_results( $db->prepare( $sql, ...$ids ), ARRAY_A ) as $row ) {
			$status = (string) ( $row['post_status'] ?? '' );
			$id     = (int) $row['asset_id'];
			if ( ! in_array( $status, $out[ $id ], true ) ) {
				$out[ $id ][] = $status;
			}
		}
		return $out;
	}

	/**
	 * Usage count per asset id of a kind, including zeros.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $kind    Kind.
	 * @return array<int,int>
	 */
	public function usage_counts( int $scan_id, string $kind ): array {
		$sql  = "SELECT a.id AS id, COUNT(u.id) AS n FROM {$this->t( 'assets' )} a LEFT JOIN {$this->t( 'usages' )} u ON u.asset_id = a.id WHERE a.scan_id = %d AND a.kind = %s GROUP BY a.id";
		$rows = $this->db()->get_results( $this->db()->prepare( $sql, $scan_id, $kind ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Paginated assets of a kind with usage counts.
	 *
	 * @param int    $scan_id  Scan.
	 * @param string $kind     Kind.
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @param string $search   Label search.
	 * @return array{items: array<int,array<string,mixed>>, total: int}
	 */
	public function query( int $scan_id, string $kind, int $page = 1, int $per_page = 50, string $search = '', bool $unused_only = false ): array {
		$where = $this->db()->prepare( 'a.scan_id = %d AND a.kind = %s', $scan_id, $kind );
		if ( '' !== $search ) {
			$where .= $this->db()->prepare( ' AND a.label LIKE %s', '%' . $this->db()->esc_like( $search ) . '%' );
		}
		if ( $unused_only ) {
			$where .= " AND NOT EXISTS (SELECT 1 FROM {$this->t( 'usages' )} u2 WHERE u2.asset_id = a.id)";
		}
		$total  = (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t( 'assets' )} a WHERE $where" );
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows   = $this->db()->get_results( "SELECT a.*, (SELECT COUNT(*) FROM {$this->t( 'usages' )} u WHERE u.asset_id = a.id) AS usage_count FROM {$this->t( 'assets' )} a WHERE $where ORDER BY a.label ASC, a.id ASC LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset, ARRAY_A );
		$items  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$item                = $this->hydrate( $row )->to_array();
			$item['usage_count'] = (int) $row['usage_count'];
			$items[]             = $item;
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Row to Asset.
	 *
	 * @param array<string,mixed> $row Row.
	 */
	private function hydrate( array $row ): Asset {
		return new Asset( (string) $row['kind'], (string) $row['source'], (string) $row['asset_key'], (string) $row['label'], $this->dec( $row['meta'] ), (int) $row['id'] );
	}
}
