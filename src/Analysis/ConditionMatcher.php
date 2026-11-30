<?php
/**
 * Elementor Theme Builder condition overlap.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Compares display conditions like include/singular/page/12.
 */
class ConditionMatcher {
	/**
	 * Whether two include conditions can match the same page.
	 * One must be a segment-wise prefix of the other (general matches everything).
	 *
	 * @param string $a Condition.
	 * @param string $b Condition.
	 */
	public function overlaps( string $a, string $b ): bool {
		$pa = $this->segments( $a );
		$pb = $this->segments( $b );
		if ( array( 'general' ) === $pa || array( 'general' ) === $pb ) {
			return true;
		}
		$n = min( count( $pa ), count( $pb ) );
		return array_slice( $pa, 0, $n ) === array_slice( $pb, 0, $n );
	}

	/**
	 * 1 for general, then one more per path segment.
	 *
	 * @param string $condition Condition.
	 */
	public function specificity( string $condition ): int {
		$segments = $this->segments( $condition );
		return array( 'general' ) === $segments ? 1 : count( $segments ) + 1;
	}

	/**
	 * First overlapping include pair between two templates, or null. An exclude on either template that
	 * equals the other's include removes that pair.
	 *
	 * @param string[] $a Conditions of template A.
	 * @param string[] $b Conditions of template B.
	 * @return array{0:string,1:string}|null
	 */
	public function template_overlap( array $a, array $b ): ?array {
		$inc_a = $this->filter( $a, 'include' );
		$inc_b = $this->filter( $b, 'include' );
		$exc_a = $this->filter( $a, 'exclude' );
		$exc_b = $this->filter( $b, 'exclude' );
		foreach ( $inc_a as $ca ) {
			foreach ( $inc_b as $cb ) {
				if ( ! $this->overlaps( $ca, $cb ) ) {
					continue;
				}
				if ( in_array( $this->path( $cb ), $exc_a, true ) || in_array( $this->path( $ca ), $exc_b, true ) ) {
					continue;
				}
				return array( $ca, $cb );
			}
		}
		return null;
	}

	/**
	 * Conditions of one kind, as full strings for include and bare paths for exclude.
	 *
	 * @param string[] $conditions Conditions.
	 * @param string   $kind       include or exclude.
	 * @return string[]
	 */
	private function filter( array $conditions, string $kind ): array {
		$out = array();
		foreach ( $conditions as $c ) {
			if ( 0 === strpos( $c, $kind . '/' ) ) {
				$out[] = 'include' === $kind ? $c : $this->path( $c );
			}
		}
		return $out;
	}

	/**
	 * Condition without its include/exclude prefix.
	 *
	 * @param string $condition Condition.
	 */
	private function path( string $condition ): string {
		return implode( '/', $this->segments( $condition ) );
	}

	/**
	 * Path segments without the include/exclude prefix.
	 *
	 * @param string $condition Condition.
	 * @return string[]
	 */
	private function segments( string $condition ): array {
		$parts = array_values(
			array_filter(
				explode( '/', trim( $condition, '/' ) ),
				static function ( $p ) {
					return '' !== $p;
				}
			)
		);
		if ( isset( $parts[0] ) && in_array( $parts[0], array( 'include', 'exclude' ), true ) ) {
			array_shift( $parts );
		}
		return $parts;
	}
}
