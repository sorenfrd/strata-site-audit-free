<?php
/**
 * Strata's own redirects.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

/**
 * Redirects created by Strata when no redirect plugin is installed.
 */
class StrataRedirectRepository extends BaseRepository {
	const FLAG = 'strata_has_redirects';

	/**
	 * Longest source path a rule holds, in characters: the source_path column is varchar(255), and MySQL counts
	 * a varchar in characters of the column's character set (utf8mb4, or utf8 on an old database), not in bytes.
	 */
	const SOURCE_MAX = 255;

	/**
	 * Whether the path of an address is longer than a rule holds, counted in the form add() stores: decoded,
	 * below the home path, without the trailing slash, the host and the query.
	 *
	 * @param string $path Path or address.
	 */
	public static function too_long( string $path ): bool {
		return mb_strlen( self::normalize( $path ), 'UTF-8' ) > self::SOURCE_MAX;
	}

	/**
	 * Adds a redirect.
	 *
	 * @param string $source_path Path.
	 * @param string $target      Target URL or path.
	 * @param int    $code        HTTP code.
	 */
	public function add( string $source_path, string $target, int $code ): int {
		$id = $this->insert(
			'redirects',
			array(
				'source_path' => self::normalize( $source_path ),
				'target'      => $target,
				'code'        => in_array( $code, array( 301, 302, 307, 308 ), true ) ? $code : 301,
				'hits'        => 0,
				'created_at'  => $this->now(),
			)
		);
		$this->sync_flag();
		return $id;
	}

	/**
	 * One redirect.
	 *
	 * @param int $id Id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'redirects' )} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Changes the target.
	 *
	 * @param int    $id     Id.
	 * @param string $target Target.
	 */
	public function update_target( int $id, string $target ): void {
		$this->db()->update( $this->t( 'redirects' ), array( 'target' => $target ), array( 'id' => $id ) );
	}

	/**
	 * Deletes a redirect.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): void {
		$this->db()->delete( $this->t( 'redirects' ), array( 'id' => $id ) );
		$this->sync_flag();
	}

	/**
	 * All redirects.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function all(): array {
		$rows = $this->db()->get_results( "SELECT * FROM {$this->t( 'redirects' )} ORDER BY id ASC", ARRAY_A );
		return $rows ? $rows : array();
	}

	/**
	 * How many redirects there are, counted in the table.
	 */
	public function count(): int {
		return (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t( 'redirects' )}" );
	}

	/**
	 * Redirect whose source matches a request path, ignoring a trailing slash.
	 *
	 * @param string $path Request path.
	 * @return array<string,mixed>|null
	 */
	public function match( string $path ): ?array {
		$decoded = self::normalize( $path );
		// Rows saved before paths were decoded hold the escapes as typed (/caf%C3%A9): the encoded form matches them.
		$legacy = self::normalize_as_written( (string) wp_parse_url( self::encode( $decoded ), PHP_URL_PATH ), '' );
		// The column's collation may ignore case and accents (MySQL *_ci), so the query only narrows the rows and
		// the exact bytes are compared here: /Old-Page -> /old-page must not match a request for its own target.
		foreach ( $this->candidates( $decoded, $legacy ) as $row ) {
			if ( in_array( (string) $row['source_path'], array( $decoded, $legacy ), true ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Rows whose source path equals either path under the column's collation, lowest id first.
	 *
	 * @param string $decoded Decoded path.
	 * @param string $legacy  Path as saved before paths were decoded.
	 * @return array<int,array<string,mixed>>
	 */
	protected function candidates( string $decoded, string $legacy ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t( 'redirects' )} WHERE source_path IN ( %s, %s ) ORDER BY id ASC", $decoded, $legacy ), ARRAY_A );
		return $rows ? $rows : array();
	}

	/**
	 * A decoded path encoded the way browsers send it (each byte outside the safe set as %XX, uppercase).
	 *
	 * @param string $path Decoded path.
	 */
	private static function encode( string $path ): string {
		$parts = explode( '/', $path );
		foreach ( $parts as $i => $part ) {
			$parts[ $i ] = str_replace( '%252F', '%2F', rawurlencode( $part ) );
		}
		return implode( '/', $parts );
	}

	/**
	 * Counts a hit.
	 *
	 * @param int $id Id.
	 */
	public function hit( int $id ): void {
		$this->db()->query( $this->db()->prepare( "UPDATE {$this->t( 'redirects' )} SET hits = hits + 1 WHERE id = %d", $id ) );
	}

	/**
	 * Canonical stored form of a path: leading slash, no trailing slash (except root), no query.
	 *
	 * @param string $path Path.
	 */
	public static function normalize( string $path ): string {
		return self::normalize_as_written( self::decode( (string) wp_parse_url( $path, PHP_URL_PATH ) ), self::decode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) );
	}

	/**
	 * The path with every %XX escape decoded once, except %2F, which stays so a slash inside one segment is
	 * never read as a new segment. Browsers send /caf%C3%A9 for /café: both are stored and looked up as /café.
	 *
	 * @param string $path Path.
	 */
	public static function decode( string $path ): string {
		$out = preg_replace_callback(
			'/%([0-9A-Fa-f]{2})/',
			static function ( $m ) {
				return '2F' === strtoupper( $m[1] ) ? '%2F' : chr( (int) hexdec( $m[1] ) );
			},
			$path
		);
		if ( null === $out ) {
			return $path;
		}
		if ( 1 !== preg_match( '//u', $out ) ) {
			// The escapes are not UTF-8 (/caf%E9): MySQL refuses such a row, so the path stays as typed, with the
			// hex digits in one case.
			$typed = preg_replace_callback(
				'/%[0-9A-Fa-f]{2}/',
				static function ( $m ) {
					return strtoupper( $m[0] );
				},
				$path
			);
			// A byte that is not UTF-8 and came unescaped (a client sent /caf and the byte E9, or a page wrote the
			// address that way) is written as its escape too, so the path is stored and looked up in one form
			// that WordPress accepts: it refuses a row or a query that holds such a byte.
			return self::escape_invalid( null === $typed ? $path : $typed );
		}
		return $out;
	}

	/**
	 * The text with every byte that is not part of a well formed UTF-8 character written as %XX, the way a
	 * browser sends it; the characters around such a byte stay. Text that is UTF-8 is returned as it is. Never
	 * throws: when the pattern cannot run, the text is returned as it came.
	 *
	 * decode() calls it only for a path that is not UTF-8, so a path that is costs nothing here.
	 *
	 * @param string $text Path or address.
	 */
	public static function escape_invalid( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		// Each run of well formed UTF-8 is kept; any other single byte is escaped.
		$out = preg_replace_callback(
			'/(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++|([\x80-\xFF])/',
			static function ( $m ) {
				// The second group is set only for a byte outside a well formed run.
				return isset( $m[1] ) ? sprintf( '%%%02X', ord( $m[1] ) ) : $m[0];
			},
			$text
		);
		return is_string( $out ) ? $out : $text;
	}

	/**
	 * Leading slash, no trailing slash, no home sub-path; the bytes otherwise as given.
	 *
	 * @param string $p    Path.
	 * @param string $home Home path.
	 */
	private static function normalize_as_written( string $p, string $home ): string {
		$p = '/' . ltrim( $p, '/' );
		// Paths are stored relative to the site, so a sub-directory install matches the same rows.
		$home = untrailingslashit( $home );
		if ( '' !== $home && '/' !== $home && ( $p === $home || 0 === strpos( $p, $home . '/' ) ) ) {
			$p = '/' . ltrim( substr( $p, strlen( $home ) ), '/' );
		}
		return '/' === $p ? '/' : untrailingslashit( $p );
	}

	/**
	 * Keeps the front-end flag in sync with the table.
	 */
	private function sync_flag(): void {
		$n = (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t( 'redirects' )}" );
		update_option( self::FLAG, $n > 0 ? 1 : 0, true );
	}
}
