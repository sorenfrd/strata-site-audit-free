<?php
/**
 * Swaps back only the links a Replace link fix wrote.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Undo for a place edited after a Replace link fix. The value may also hold links that pointed at the new address
 * before the fix (or that someone added since), and those must stay. Every address ValueRewriter looks at is
 * listed in order, in the value before the fix and in the value now. The value now is changed only when it holds
 * exactly the same addresses in the same order as the fix left: then each address the fix wrote goes back to the
 * exact text it had, and every other address is kept. Anything else (a link added, removed or changed since)
 * cannot be told apart for certain, so nothing is changed.
 *
 * Count and order can still match when the owner removed a link the fix wrote and added one of their own to
 * the new address. So each address the fix wrote also needs the text around it (CONTEXT bytes before and after,
 * as the fix left the value, replayed from the value before it) to be unchanged; one whose surroundings changed
 * is left as it is and counted in $skipped.
 */
final class LinkSwapBack {
	/** Bytes of text before and after each written address that must be unchanged for it to go back. */
	const CONTEXT = 40;

	/**
	 * The current value with only the fix's links swapped back, or null when that cannot be done for certain.
	 *
	 * @param string      $before  The value before the fix.
	 * @param string      $current The value now.
	 * @param string      $old     The address the fix replaced.
	 * @param string      $written The address the fix wrote.
	 * @param string      $base    Address relative links resolve against.
	 * @param string|null $after   Fingerprint of the value the fix left, checked against a replay of the fix.
	 * @param int         $skipped Set to how many written addresses were left because the text around them changed.
	 */
	public static function swap( string $before, string $current, string $old, string $written, string $base, ?string $after = null, int &$skipped = 0 ): ?string {
		$skipped = 0;
		$forward = new ValueRewriter( $old, $written, $base );
		$back    = new ValueRewriter( $written, $old, $base );
		$token   = bin2hex( random_bytes( 8 ) );

		// 1. Every address of interest in the value before the fix: 'w' the fix replaced, 'k' already the new one.
		$seen   = array();
		$marked = ValueRewriter::matching(
			static function ( string $raw ) use ( $forward, $back, $token, &$seen ) {
				if ( $forward->is_target( $raw ) ) {
					$seen[] = array( 'w', $raw, $forward->replacement( $raw ) );
				} elseif ( $back->is_target( $raw ) ) {
					$seen[] = array( 'k', $raw, trim( $raw ) );
				} else {
					return null;
				}
				return self::placeholder( $token, count( $seen ) - 1 );
			},
			$base
		)->rewrite( $before );
		if ( ! in_array( 'w', array_column( $seen, 0 ), true ) ) {
			return null;
		}

		// 2. The model must replay the fix exactly, or what follows would rest on a guess.
		$fixed    = $forward->rewrite( $before );
		$replayed = self::fill(
			$marked,
			$token,
			$base,
			static function ( int $i ) use ( $seen ) {
				return 'w' === $seen[ $i ][0] ? $seen[ $i ][2] : $seen[ $i ][1];
			}
		);
		if ( null === $replayed || $replayed !== $fixed || ( null !== $after && \Strata\Fixes\PlaceSnapshot::fingerprint( $fixed ) !== $after ) ) {
			return null;
		}

		// 3. The value now must hold the same addresses, in the same order, as the fix left.
		$now            = array();
		$current_marked = ValueRewriter::matching(
			static function ( string $raw ) use ( $back, $token, &$now ) {
				if ( ! $back->is_target( $raw ) ) {
					return null;
				}
				$now[] = $raw;
				return self::placeholder( $token, count( $now ) - 1 );
			},
			$base
		)->rewrite( $current );
		if ( count( $now ) !== count( $seen ) ) {
			return null;
		}
		foreach ( $seen as $i => $entry ) {
			if ( trim( $now[ $i ] ) !== $entry[2] ) {
				return null;
			}
		}

		// 4. Each written address goes back only where the text around it is still what the fix left.
		$then_at = self::places( $marked, $token );
		$now_at  = self::places( $current_marked, $token );
		$back_ok = array();
		foreach ( $seen as $i => $entry ) {
			if ( 'w' !== $entry[0] ) {
				continue;
			}
			$back_ok[ $i ] = isset( $then_at[ $i ], $now_at[ $i ] ) && $then_at[ $i ][0] === $now_at[ $i ][0] && self::same_context( $then_at[ $i ][1], $then_at[ $i ][2], $now_at[ $i ][1], $now_at[ $i ][2] );
			if ( ! $back_ok[ $i ] ) {
				++$skipped;
			}
		}
		if ( ! in_array( true, $back_ok, true ) ) {
			return null;
		}

		return self::fill(
			$current_marked,
			$token,
			$base,
			static function ( int $i ) use ( $seen, $now, $back_ok ) {
				return ! empty( $back_ok[ $i ] ) ? $seen[ $i ][1] : $now[ $i ];
			}
		);
	}

	/**
	 * Where each stand-in is: the path to the string that holds it, that string and its offsets in it. In JSON
	 * (Elementor data) the path names each element by its id, so a setting next to the link may change, but a
	 * link in another element (one added after the fix) never stands in for one the fix wrote. Anything else
	 * is one string with an empty path.
	 *
	 * @param string $marked Marked value.
	 * @param string $token  Token.
	 * @return array<int,array{0:string,1:string,2:array{0:int,1:int}}>
	 */
	private static function places( string $marked, string $token ): array {
		$data = preg_match( '/^\s*[\[{]/', $marked ) ? json_decode( $marked ) : null;
		if ( ! is_array( $data ) && ! is_object( $data ) ) {
			$out = array();
			foreach ( self::positions( $marked, $token ) as $i => $at ) {
				$out[ $i ] = array( '', $marked, $at );
			}
			return $out;
		}
		$out  = array();
		$walk = static function ( $node, string $path ) use ( &$walk, &$out, $token ) {
			if ( is_string( $node ) ) {
				foreach ( self::positions( $node, $token ) as $i => $at ) {
					$out[ $i ] = array( $path, $node, $at );
				}
				return;
			}
			if ( ! is_array( $node ) && ! is_object( $node ) ) {
				return;
			}
			foreach ( (array) $node as $k => $v ) {
				$id = is_object( $v ) && isset( $v->id, $v->elType ) && is_scalar( $v->id ) ? 'id:' . $v->id : (string) $k; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's key.
				$walk( $v, $path . '/' . $id );
			}
		};
		$walk( $data, '' );
		return $out;
	}

	/**
	 * Where each stand-in is in a marked value (it may be written with escaped slashes inside JSON).
	 *
	 * @param string $marked Marked value.
	 * @param string $token  Token.
	 * @return array<int,array{0:int,1:int}> Index => start and end offsets.
	 */
	private static function positions( string $marked, string $token ): array {
		$out = array();
		// Plain, with escaped slashes inside JSON, or rawurlencoded inside a WPBakery vc_link (url:https%3A%2F%2F...).
		$pattern = '#https:(?:\\\\?/){2}strata-swap\.invalid\\\\?/' . $token . '\\\\?/(\d+)|https%3A%2F%2Fstrata-swap\.invalid%2F' . $token . '%2F(\d+)#';
		if ( preg_match_all( $pattern, $marked, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m as $hit ) {
				$start               = (int) $hit[0][1];
				$index               = '' !== $hit[1][0] ? $hit[1][0] : $hit[2][0];
				$out[ (int) $index ] = array( $start, $start + strlen( $hit[0][0] ) );
			}
		}
		return $out;
	}

	/**
	 * Whether the text around a stand-in is the same in both values. Where the value the fix left starts or ends
	 * within the window, only the text it had there is compared, so text added at the very start or end since
	 * does not count as a change around the link.
	 *
	 * @param string              $then     Marked value as the fix left it.
	 * @param array{0:int,1:int}  $then_at  Stand-in offsets in it.
	 * @param string              $now      Marked value now.
	 * @param array{0:int,1:int}  $now_at   Stand-in offsets in it.
	 */
	private static function same_context( string $then, array $then_at, string $now, array $now_at ): bool {
		$from        = max( 0, $then_at[0] - self::CONTEXT );
		$then_before = (string) substr( $then, $from, $then_at[0] - $from );
		$from        = max( 0, $now_at[0] - self::CONTEXT );
		$now_before  = (string) substr( $now, $from, $now_at[0] - $from );
		$then_after  = (string) substr( $then, $then_at[1], self::CONTEXT );
		$now_after   = (string) substr( $now, $now_at[1], self::CONTEXT );
		// Both windows are at most CONTEXT long, so a full window must match exactly and a short one as a suffix
		// (before) or a prefix (after).
		$before_ok = '' === $then_before || substr( $now_before, -strlen( $then_before ) ) === $then_before;
		$after_ok  = 0 === strncmp( $now_after, $then_after, strlen( $then_after ) );
		return $before_ok && $after_ok;
	}

	/**
	 * A stand-in address no real link can match.
	 *
	 * @param string $token Random token for this run.
	 * @param int    $i     Index.
	 */
	private static function placeholder( string $token, int $i ): string {
		return 'https://strata-swap.invalid/' . $token . '/' . $i;
	}

	/**
	 * The marked value with each stand-in replaced, or null when one could not be (it would break the markup).
	 *
	 * @param string   $marked Marked value.
	 * @param string   $token  Token.
	 * @param string   $base   Base address.
	 * @param callable $pick   Address to write for stand-in $i: function ( int $i ): string.
	 */
	private static function fill( string $marked, string $token, string $base, callable $pick ): ?string {
		$pattern = '#^https://strata-swap\.invalid/' . $token . '/(\d+)$#';
		$out     = ValueRewriter::matching(
			static function ( string $raw ) use ( $pattern, $pick ) {
				return preg_match( $pattern, trim( $raw ), $m ) ? (string) $pick( (int) $m[1] ) : null;
			},
			$base
		)->rewrite( $marked );
		return is_string( $out ) && false === strpos( $out, $token ) ? $out : null;
	}
}
