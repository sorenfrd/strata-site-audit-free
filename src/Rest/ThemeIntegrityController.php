<?php
/**
 * Parent theme integrity endpoint.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\ThemeIntegrity;
use WP_REST_Request;

/**
 * POST /theme-integrity runs the optional comparison against WordPress.org.
 */
final class ThemeIntegrityController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/theme-integrity',
			'POST',
			array( $this, 'run' ),
			array(
				'stylesheet' => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
	}

	/**
	 * Runs the check on the parent theme (or a given one) and records findings on the scan that holds the code inventory.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function run( WP_REST_Request $req ) {
		$slug    = sanitize_key( (string) $req->get_param( 'stylesheet' ) );
		$slug    = '' === $slug ? get_template() : $slug;
		$checker = new ThemeIntegrity();
		$result  = $checker->check( $slug );
		// The finding belongs to code-inventory, so it goes on the scan that holds that area's results.
		$view    = $this->c->get( 'scans' )->view();
		$scan_id = null === $view ? null : $view->scan_for( 'code-inventory' );
		// Intentional: with no code-inventory scan in the view there is nothing to attach a finding to, so the result is only returned.
		if ( null !== $scan_id && 'unavailable' !== $result['status'] ) {
			$checker->record( $scan_id, $slug, $result );
		}
		return $this->ok( $result );
	}
}
