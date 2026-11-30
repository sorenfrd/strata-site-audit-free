<?php
/**
 * Environment endpoint.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Environment;

/**
 * GET /environment: what about this server changes what Strata can do (see Environment). Empty on a server
 * with nothing to say. It makes no request: the loopback answer is the one the links area of the current
 * view recorded.
 */
final class EnvironmentController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/environment', 'GET', array( $this, 'get' ) );
	}

	/**
	 * The checks.
	 *
	 * @return \WP_REST_Response
	 */
	public function get() {
		$scans = $this->c->get( 'scans' );
		$view  = $scans->view();
		$links = null === $view ? null : $view->scan_for( 'links' );
		$scan  = null === $links ? null : $scans->get( $links );
		$seen  = is_array( $scan ) ? ( $scan['progress']['sources']['loopback'] ?? null ) : null;
		return $this->ok(
			array(
				'checks' => ( new Environment() )->checks( (bool) $this->c->get( 'features' )->is_pro(), is_string( $seen ) ? $seen : null ),
			)
		);
	}
}
