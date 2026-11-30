<?php
/**
 * Finding severity levels.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Severity constants and ordering.
 */
final class Severity {
	const CRITICAL = 'critical';
	const WARNING  = 'warning';
	const NOTICE   = 'notice';
	const INFO     = 'info';

	const RANKS = array(
		self::CRITICAL => 4,
		self::WARNING  => 3,
		self::NOTICE   => 2,
		self::INFO     => 1,
	);

	/**
	 * Numeric rank, higher is worse. Unknown values rank 0.
	 *
	 * @param string $severity Severity.
	 */
	public static function rank( string $severity ): int {
		return self::RANKS[ $severity ] ?? 0;
	}

	/**
	 * Whether the value is a known severity.
	 *
	 * @param string $severity Severity.
	 */
	public static function is_valid( string $severity ): bool {
		return isset( self::RANKS[ $severity ] );
	}
}
