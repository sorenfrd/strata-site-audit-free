<?php
/**
 * Media trash endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Fixes\MediaTrash;
use WP_REST_Request;

/**
 * GET /media/trash (one page of trashed files), GET /media/trash/ids (all of them, for Empty trash) and
 * POST /media/trash/delete { ids } (at most MediaTrash::PER_REQUEST files deleted for good).
 */
final class TrashController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/media/trash', 'GET', array( $this, 'list' ), $this->paginate_args() );
		$this->route( '/media/trash/ids', 'GET', array( $this, 'ids' ) );
		$this->route(
			'/media/trash/delete',
			'POST',
			array( $this, 'delete' ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'items'    => array( 'type' => 'integer' ),
					'minItems' => 1,
					'maxItems' => MediaTrash::PER_REQUEST,
				),
			)
		);
	}

	/**
	 * One page of trashed files.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function list( WP_REST_Request $req ): \WP_REST_Response {
		$per  = (int) $req['per_page'];
		$page = $this->service()->page( (int) $req['page'], $per );
		return $this->paged( $page['items'], $page['total'], $per );
	}

	/**
	 * Every trashed file id.
	 */
	public function ids(): \WP_REST_Response {
		return $this->ok( array( 'ids' => $this->service()->ids() ) );
	}

	/**
	 * Deletes the given trashed files for good.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function delete( WP_REST_Request $req ): \WP_REST_Response {
		return $this->ok( $this->service()->delete( (array) $req['ids'] ) );
	}

	/**
	 * The service.
	 */
	private function service(): MediaTrash {
		return $this->c->get( 'media_trash' );
	}
}
