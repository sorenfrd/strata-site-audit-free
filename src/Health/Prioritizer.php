<?php
/**
 * Fix-first ordering.
 *
 * @package Strata
 */

namespace Strata\Health;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;
use Strata\Domain\Severity;

/**
 * Picks the findings worth fixing first.
 */
final class Prioritizer {
	/**
	 * Open, non-info findings by severity, then reach, then id.
	 *
	 * @param Finding[] $findings Findings.
	 * @param int       $n        How many.
	 * @return Finding[]
	 */
	public static function top( array $findings, int $n = 10 ): array {
		$open = array_values(
			array_filter(
				$findings,
				static function ( Finding $f ) {
					return 'open' === $f->status && Severity::INFO !== $f->severity;
				}
			)
		);
		usort(
			$open,
			static function ( Finding $a, Finding $b ) {
				return array( Severity::rank( $b->severity ), $b->reach, (int) $a->id ) <=> array( Severity::rank( $a->severity ), $a->reach, (int) $b->id );
			}
		);
		return array_slice( $open, 0, $n );
	}
}
