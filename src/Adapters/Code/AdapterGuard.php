<?php
/**
 * Isolates adapter failures.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CodeSourceAdapter;

/**
 * Runs adapter calls so one broken source never stops a scan.
 */
final class AdapterGuard {
	/**
	 * Runs $fn and returns its result, or null after passing the error reason to $on_error.
	 *
	 * @param CodeSourceAdapter $adapter  Adapter (for context).
	 * @param callable          $fn       Work.
	 * @param callable          $on_error fn( string $reason ).
	 * @return mixed
	 */
	public static function run( CodeSourceAdapter $adapter, callable $fn, callable $on_error ) {
		unset( $adapter );
		try {
			return $fn();
		} catch ( \Throwable $e ) {
			$on_error( $e->getMessage() );
			return null;
		}
	}
}
