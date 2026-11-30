<?php
/**
 * CSS selector specificity.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Computes [ids, classes/attributes/pseudo-classes, elements/pseudo-elements] per Selectors Level 4.
 */
final class Specificity {
	const LEGACY_PSEUDO_ELEMENTS = array( 'before', 'after', 'first-line', 'first-letter' );

	/**
	 * Specificity of one complex selector.
	 *
	 * @param string $selector Selector.
	 * @return int[]
	 */
	public static function of( string $selector ): array {
		$s   = array( 0, 0, 0 );
		$len = strlen( $selector );
		$i   = 0;
		while ( $i < $len ) {
			$ch = $selector[ $i ];
			if ( '#' === $ch ) {
				++$s[0];
				$i = self::skip_ident( $selector, $i + 1 );
			} elseif ( '.' === $ch ) {
				++$s[1];
				$i = self::skip_ident( $selector, $i + 1 );
			} elseif ( '[' === $ch ) {
				++$s[1];
				$i = self::skip_bracket( $selector, $i );
			} elseif ( ':' === $ch ) {
				$double = isset( $selector[ $i + 1 ] ) && ':' === $selector[ $i + 1 ];
				$start  = $i + ( $double ? 2 : 1 );
				$end    = self::skip_ident( $selector, $start );
				$name   = strtolower( substr( $selector, $start, $end - $start ) );
				$i      = $end;
				$arg    = null;
				if ( $i < $len && '(' === $selector[ $i ] ) {
					$close = self::skip_parens( $selector, $i );
					$arg   = substr( $selector, $i + 1, $close - $i - 2 );
					$i     = $close;
				}
				if ( $double || in_array( $name, self::LEGACY_PSEUDO_ELEMENTS, true ) ) {
					++$s[2];
				} elseif ( 'where' === $name ) {
					continue;
				} elseif ( in_array( $name, array( 'is', 'not', 'has', 'matches', '-webkit-any', '-moz-any' ), true ) && null !== $arg ) {
					$max = array( 0, 0, 0 );
					foreach ( self::split_list( $arg ) as $part ) {
						$sp = self::of( $part );
						if ( self::compare( $sp, $max ) > 0 ) {
							$max = $sp;
						}
					}
					$s = array( $s[0] + $max[0], $s[1] + $max[1], $s[2] + $max[2] );
				} else {
					++$s[1];
				}
			} elseif ( ctype_alpha( $ch ) || '_' === $ch || ord( $ch ) > 127 ) {
				++$s[2];
				$i = self::skip_ident( $selector, $i );
			} else {
				++$i;
			}
		}
		return $s;
	}

	/**
	 * Compares two specificities: 1 when a wins, -1 when b wins, 0 when equal.
	 *
	 * @param int[] $a A.
	 * @param int[] $b B.
	 */
	public static function compare( array $a, array $b ): int {
		for ( $k = 0; $k < 3; $k++ ) {
			if ( $a[ $k ] !== $b[ $k ] ) {
				return $a[ $k ] > $b[ $k ] ? 1 : -1;
			}
		}
		return 0;
	}

	/**
	 * Index after an identifier.
	 *
	 * @param string $s Selector.
	 * @param int    $i Start.
	 */
	private static function skip_ident( string $s, int $i ): int {
		$len = strlen( $s );
		while ( $i < $len ) {
			$c = $s[ $i ];
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( ctype_alnum( $c ) || '-' === $c || '_' === $c || ord( $c ) > 127 ) {
				++$i;
				continue;
			}
			break;
		}
		return $i;
	}

	/**
	 * Index after a [...] attribute selector, respecting quotes.
	 *
	 * @param string $s Selector.
	 * @param int    $i Index of '['.
	 */
	private static function skip_bracket( string $s, int $i ): int {
		$len   = strlen( $s );
		$quote = null;
		for ( ++$i; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( null !== $quote ) {
				if ( $c === $quote ) {
					$quote = null;
				}
			} elseif ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( ']' === $c ) {
				return $i + 1;
			}
		}
		return $len;
	}

	/**
	 * Index after a balanced (...) group.
	 *
	 * @param string $s Selector.
	 * @param int    $i Index of '('.
	 */
	private static function skip_parens( string $s, int $i ): int {
		$depth = 0;
		$len   = strlen( $s );
		for ( ; $i < $len; $i++ ) {
			if ( '(' === $s[ $i ] ) {
				++$depth;
			} elseif ( ')' === $s[ $i ] ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i + 1;
				}
			}
		}
		return $len;
	}

	/**
	 * Splits a selector list on top-level commas.
	 *
	 * @param string $list List.
	 * @return string[]
	 */
	public static function split_list( string $list ): array {
		$out   = array();
		$depth = 0;
		$cur   = '';
		$len   = strlen( $list );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $list[ $i ];
			if ( '(' === $c || '[' === $c ) {
				++$depth;
			} elseif ( ')' === $c || ']' === $c ) {
				--$depth;
			}
			if ( ',' === $c && 0 === $depth ) {
				$out[] = trim( $cur );
				$cur   = '';
				continue;
			}
			$cur .= $c;
		}
		if ( '' !== trim( $cur ) ) {
			$out[] = trim( $cur );
		}
		return $out;
	}
}
