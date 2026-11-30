<?php
/**
 * Settings endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;

/**
 * GET /settings, POST /settings.
 */
final class SettingsController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/settings', 'GET', array( $this, 'get' ) );
		$this->route( '/settings', 'POST', array( $this, 'update' ) );
	}

	/**
	 * Current settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get() {
		return $this->ok( $this->payload( $this->c->get( 'settings' )->all() ) );
	}

	/**
	 * Saves settings.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function update( WP_REST_Request $req ) {
		$values = $req->get_json_params();
		if ( ! is_array( $values ) || array() === $values ) {
			$values = $req->get_body_params();
		}
		return $this->ok( $this->payload( $this->c->get( 'settings' )->update( (array) $values ) ) );
	}

	/**
	 * Settings with the effective crawl limit and plan, passed through strata_settings_payload.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return array<string,mixed>
	 */
	private function payload( array $settings ): array {
		$features = $this->c->get( 'features' );
		$payload  = array(
			'settings'              => $settings,
			'effective_crawl_limit' => $features->crawl_limit( (int) $settings['crawl_limit'] ),
			'is_pro'                => $features->is_pro(),
		);
		$filtered = apply_filters( 'strata_settings_payload', $payload );
		return is_array( $filtered ) ? $filtered : $payload;
	}
}
