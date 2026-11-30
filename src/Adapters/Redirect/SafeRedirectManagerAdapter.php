<?php
/**
 * Safe Redirect Manager.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Redirect;

/**
 * Safe Redirect Manager (10up): redirect_rule posts with _redirect_rule_from, _redirect_rule_to,
 * _redirect_rule_status_code and _redirect_rule_from_regex meta. Verified against 10up/safe-redirect-manager.
 */
class SafeRedirectManagerAdapter extends ReadOnlySource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'srm';
	}

	/**
	 * Whether the plugin runs and rules exist (the posts stay after the plugin is deactivated).
	 */
	public function is_active(): bool {
		return PluginLoaded::check( 'srm' ) && array() !== $this->posts( 1 );
	}

	/**
	 * Redirects.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array {
		$out = array();
		if ( ! PluginLoaded::check( 'srm' ) ) {
			return $out;
		}
		foreach ( $this->posts( -1 ) as $p ) {
			$out[] = new Redirect(
				(string) get_post_meta( $p->ID, '_redirect_rule_from', true ),
				(string) get_post_meta( $p->ID, '_redirect_rule_to', true ),
				(int) ( '' !== (string) get_post_meta( $p->ID, '_redirect_rule_status_code', true ) ? get_post_meta( $p->ID, '_redirect_rule_status_code', true ) : 302 ),
				(bool) get_post_meta( $p->ID, '_redirect_rule_from_regex', true ),
				'srm',
				(string) $p->ID,
				'publish' === $p->post_status,
				admin_url( 'post.php?post=' . $p->ID . '&action=edit' )
			);
		}
		return $out;
	}

	/**
	 * Rule posts.
	 *
	 * @param int $limit Limit.
	 * @return \WP_Post[]
	 */
	private function posts( int $limit ): array {
		return get_posts(
			array(
				'post_type'      => 'redirect_rule',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => $limit,
				'orderby'        => 'menu_order ID',
				'order'          => 'ASC',
			)
		);
	}
}
