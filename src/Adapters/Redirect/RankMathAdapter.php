<?php
/**
 * Rank Math redirections.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- third-party tables, names from $wpdb.

use Strata\Domain\Redirect;

/**
 * Rank Math: {prefix}rank_math_redirections with serialized sources ({pattern, comparison}), url_to,
 * header_code and status (active|inactive). Verified against rankmath/seo-by-rank-math.
 */
class RankMathAdapter extends ReadOnlySource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'rank-math';
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'rank_math_redirections';
	}

	/**
	 * Whether the plugin runs and its table exists (the table stays after the plugin is deactivated).
	 */
	public function is_active(): bool {
		return PluginLoaded::check( 'rank-math' ) && $this->table_exists( $this->table() );
	}

	/**
	 * One Redirect per source pattern.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array {
		global $wpdb;
		if ( ! $this->is_active() ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT id, sources, url_to, header_code, status FROM {$this->table()} ORDER BY id ASC", ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$sources = maybe_unserialize( $row['sources'] );
			foreach ( is_array( $sources ) ? $sources : array() as $s ) {
				if ( empty( $s['pattern'] ) ) {
					continue;
				}
				$cmp     = (string) ( $s['comparison'] ?? 'exact' );
				$pattern = (string) $s['pattern'];
				$regex   = 'exact' !== $cmp;
				if ( 'contains' === $cmp ) {
					$pattern = preg_quote( $pattern, '@' );
				} elseif ( 'start' === $cmp ) {
					$pattern = '^' . preg_quote( ltrim( $pattern, '/' ), '@' );
				} elseif ( 'end' === $cmp ) {
					$pattern = preg_quote( $pattern, '@' ) . '$';
				}
				$out[] = new Redirect(
					$regex ? $pattern : self::slash( $pattern ),
					(string) $row['url_to'],
					(int) $row['header_code'],
					$regex,
					'rank-math',
					(string) $row['id'],
					'active' === $row['status'],
					admin_url( 'admin.php?page=rank-math-redirections' )
				);
			}
		}
		return $out;
	}
}
