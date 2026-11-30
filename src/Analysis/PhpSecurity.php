<?php
/**
 * Whether the PHP a site runs has known, fixed security holes.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a PHP_VERSION_ID against the last critical PHP security release. No WordPress calls.
 *
 * FIXED holds, per supported branch, the first release with the fixes for CVE-2026-109618 and CVE-2026-109619
 * (PHP2Shell, released 2026-10-21). A branch older than every key gets no security fixes at all. A branch
 * newer than every key came out after the fixes and is fine. Update the table, RELEASED and ADVISORY when PHP
 * ships the next critical security release, and move SUPPORTED_FROM when a branch reaches its end of life.
 *
 * Linux distributions (Ubuntu, Debian, Red Hat) backport fixes without changing the version number, so a lower
 * number means the fixes may be missing, not that they are.
 */
final class PhpSecurity {
	const FIXED = array(
		'8.2' => 80235,
		'8.3' => 80336,
		'8.4' => 80427,
		'8.5' => 80512,
	);

	const SUPPORTED_FROM = 80200;

	/**
	 * The branch to move to from one without security fixes.
	 */
	const RECOMMENDED = '8.3';

	/**
	 * When the releases in FIXED came out. Part of the finding's key, so ignoring one advisory never hides the next.
	 */
	const RELEASED = '2026-10-21';

	const ADVISORY = 'CVE-2026-109618, CVE-2026-109619';

	/**
	 * What is wrong with a PHP version, or null when nothing known is.
	 *
	 * @param int $version_id PHP_VERSION_ID.
	 * @return array{state:string,fixed:string}|null `unpatched` with the release that fixes the branch, or
	 *                                               `unsupported` with the fixed release of the RECOMMENDED branch.
	 */
	public static function status( int $version_id ): ?array {
		if ( $version_id < self::SUPPORTED_FROM ) {
			return array(
				'state' => 'unsupported',
				'fixed' => self::label( self::FIXED[ self::RECOMMENDED ] ),
			);
		}
		$fixed = self::FIXED[ PhpCompat::label( $version_id ) ] ?? null;
		if ( null === $fixed || $version_id >= $fixed ) {
			return null;
		}
		return array(
			'state' => 'unpatched',
			'fixed' => self::label( $fixed ),
		);
	}

	/**
	 * 80306 to '8.3.6'.
	 *
	 * @param int $version_id PHP_VERSION_ID.
	 */
	public static function label( int $version_id ): string {
		return PhpCompat::label( $version_id ) . '.' . ( $version_id % 100 );
	}
}
