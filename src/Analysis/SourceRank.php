<?php
/**
 * The one ranked order for which copy of conflicting code to keep.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the conflicts scanner (which copy its one-click fix disables) and Recommendations (which copy
 * the advice keeps), so the button can never disable the copy the advice says to keep.
 */
final class SourceRank {
	/**
	 * Lowest number is kept. A child theme file, then a parent theme file, then a plugin's own code, then a
	 * snippet plugin, then page builder code, then the Customizer or Additional CSS. Keys are `source` or
	 * `source:location`; sources not listed rank last.
	 */
	const ORDER = array(
		'theme:child'           => 0,
		'theme'                 => 1,
		'astra-hooks'           => 2,
		'code-snippets'         => 3,
		'wpcode'                => 3,
		'simple-css-js'         => 3,
		'elementor-custom-code' => 4,
		'elementor-css'         => 4,
		'elementor-html'        => 4,
		'customizer'            => 5,
	);

	/**
	 * Snippet scopes that run on one kind of request only, by `source:location`. Code Snippets runs its `admin`
	 * scope when is_admin() and its `front-end` scope when not (Evaluate_Functions::evaluate_db_snippets);
	 * WPCode runs `admin_only` when is_admin() and `frontend_only` when not (WPCode_Auto_Insert_Everywhere::run_snippets).
	 * Every other scope or location runs on both kinds, or cannot be told, so it counts as both.
	 */
	const REQUEST_KIND = array(
		'code-snippets:admin'     => 'admin',
		'code-snippets:front-end' => 'front',
		'wpcode:admin_only'       => 'admin',
		'wpcode:frontend_only'    => 'front',
	);

	/**
	 * The one kind of request a source runs on (`admin` or `front`), or an empty string when it runs on both.
	 *
	 * @param string $source   Source id.
	 * @param string $location Location within the source, such as the snippet scope.
	 */
	public static function request_kind( string $source, string $location = '' ): string {
		return self::REQUEST_KIND[ $source . ':' . $location ] ?? '';
	}

	/**
	 * Rank of one source.
	 *
	 * @param string $source   Source id.
	 * @param string $location Location within the source, such as child or parent for theme files.
	 */
	public static function rank( string $source, string $location = '' ): int {
		return self::ORDER[ $source . ':' . $location ] ?? self::ORDER[ $source ] ?? 99;
	}

	/**
	 * Index of the candidate to keep: an enabled copy over a disabled one (a row without `enabled` counts as
	 * enabled), then the best rank, then a copy that runs on both kinds of request over one
	 * that runs on one only (so keeping it never leaves a side without a copy), then the most `uses`, then the
	 * first listed. The last rule decides most ties today because the scanners do not count uses yet.
	 *
	 * The answer is a key of the array given, whatever its keys are (a list, a list with gaps, rows by name),
	 * so `$candidates[ keep_index( $candidates ) ]` is always the kept row. An empty array gives 0.
	 *
	 * @param array<int|string,array<string,mixed>> $candidates Rows with `source`, optional `location` and `uses`.
	 * @return int|string
	 */
	public static function keep_index( array $candidates ) {
		$best = null;
		foreach ( $candidates as $i => $c ) {
			if ( null === $best ) {
				$best = $i;
				continue;
			}
			$b    = $candidates[ $best ];
			$r    = self::rank( (string) ( $c['source'] ?? '' ), (string) ( $c['location'] ?? '' ) );
			$o    = self::rank( (string) ( $b['source'] ?? '' ), (string) ( $b['location'] ?? '' ) );
			$on_c = ! array_key_exists( 'enabled', $c ) || ! empty( $c['enabled'] );
			$on_b = ! array_key_exists( 'enabled', $b ) || ! empty( $b['enabled'] );
			if ( $on_c !== $on_b ) {
				$best = $on_c ? $i : $best;
				continue;
			}
			if ( $r !== $o ) {
				$best = $r < $o ? $i : $best;
				continue;
			}
			$both_c = '' === self::request_kind( (string) ( $c['source'] ?? '' ), (string) ( $c['location'] ?? '' ) );
			$both_b = '' === self::request_kind( (string) ( $b['source'] ?? '' ), (string) ( $b['location'] ?? '' ) );
			if ( $both_c !== $both_b ) {
				$best = $both_c ? $i : $best;
			} elseif ( (int) ( $c['uses'] ?? 0 ) > (int) ( $b['uses'] ?? 0 ) ) {
				$best = $i;
			}
		}
		return null === $best ? 0 : $best;
	}
}
