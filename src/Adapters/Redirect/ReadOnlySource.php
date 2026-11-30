<?php
/**
 * Base for read-only redirect sources.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\RedirectSourceAdapter;

/**
 * Sources Strata reads but never writes.
 */
abstract class ReadOnlySource implements RedirectSourceAdapter {
	/**
	 * Not writable.
	 */
	public function writable(): bool {
		return false;
	}

	/**
	 * Not supported.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param int    $code Code.
	 * @throws \LogicException Always.
	 */
	public function create( string $from, string $to, int $code ): string {
		throw new \LogicException( 'Read-only redirect source.' );
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @param string $to        To.
	 * @throws \LogicException Always.
	 */
	public function update_target( string $native_id, string $to ): bool {
		throw new \LogicException( 'Read-only redirect source.' );
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @throws \LogicException Always.
	 */
	public function delete( string $native_id ): bool {
		throw new \LogicException( 'Read-only redirect source.' );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	protected function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Adds a leading slash to relative paths.
	 *
	 * @param string $path Path or URL.
	 */
	protected static function slash( string $path ): string {
		$path = trim( $path );
		if ( '' === $path || preg_match( '#^[a-z]+://#i', $path ) || '/' === $path[0] ) {
			return $path;
		}
		return '/' . $path;
	}
}
