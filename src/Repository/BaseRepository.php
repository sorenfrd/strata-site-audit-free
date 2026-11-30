<?php
/**
 * Shared helpers for custom table repositories.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; table names come from Schema, values are prepared.

use Strata\Core\Schema;

/**
 * Base repository.
 */
abstract class BaseRepository {
	/**
	 * Prefixed table name.
	 *
	 * @param string $short Short name.
	 */
	protected function t( string $short ): string {
		return Schema::table( $short );
	}

	/**
	 * WordPress database.
	 *
	 * @return \wpdb
	 */
	protected function db() {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * JSON encode for storage.
	 *
	 * @param mixed $value Value.
	 */
	protected function enc( $value ): string {
		$json = wp_json_encode( $value );
		return false === $json ? 'null' : $json;
	}

	/**
	 * JSON decode to array.
	 *
	 * @param string|null $json JSON.
	 * @return array<mixed>
	 */
	protected function dec( ?string $json ): array {
		if ( null === $json || '' === $json ) {
			return array();
		}
		$value = json_decode( $json, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Current UTC time in MySQL format.
	 */
	protected function now(): string {
		return current_time( 'mysql', true );
	}

	/**
	 * Inserts a row and returns its id.
	 *
	 * @param string               $short Table.
	 * @param array<string, mixed> $data  Data.
	 */
	protected function insert( string $short, array $data ): int {
		// A failed insert leaves insert_id at the last good one, so check the result first.
		if ( false === $this->db()->insert( $this->t( $short ), $data ) ) {
			return 0;
		}
		return (int) $this->db()->insert_id;
	}
}
