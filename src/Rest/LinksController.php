<?php
/**
 * Links endpoint.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;

/**
 * GET /links.
 */
final class LinksController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/links',
			'GET',
			array( $this, 'list' ),
			$this->paginate_args() + array(
				'scan_id'      => array( 'type' => 'integer' ),
				'status_class' => array( 'type' => 'string' ),
				'internal'     => array( 'type' => 'string' ),
				'search'       => array( 'type' => 'string' ),
			)
		);
	}

	/**
	 * Crawled URLs.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function list( WP_REST_Request $req ) {
		$scan = $this->module_scan( $req, 'links' );
		$per  = (int) $req['per_page'];
		if ( null === $scan ) {
			return $this->paged( array(), 0, $per );
		}
		$filters = array(
			'status_class' => (string) $req->get_param( 'status_class' ),
			'search'       => (string) $req->get_param( 'search' ),
		);
		if ( '' !== (string) $req->get_param( 'internal' ) ) {
			$filters['internal'] = rest_sanitize_boolean( (string) $req->get_param( 'internal' ) );
		}
		$page = $this->c->get( 'links' )->query( $scan, $filters, (int) $req['page'], $per );
		return $this->paged( $page['items'], $page['total'], $per );
	}
}
