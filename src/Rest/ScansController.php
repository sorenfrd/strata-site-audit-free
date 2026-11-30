<?php
/**
 * Scans endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;

/**
 * Start, inspect, pause, resume and cancel scans.
 */
final class ScansController extends BaseController {
	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/scans',
			'POST',
			array( $this, 'start' ),
			array(
				'modules' => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'string' ),
					'default' => array(),
				),
			)
		);
		$this->route( '/scans/current', 'GET', array( $this, 'current' ) );
		$this->route( '/scans/latest', 'GET', array( $this, 'latest' ) );
		$this->route( '/scans/(?P<id>\d+)/(?P<action>pause|resume|cancel)', 'POST', array( $this, 'control' ) );
	}

	/**
	 * POST /scans.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( WP_REST_Request $req ) {
		$runner = $this->c->get( 'runner' );
		try {
			$id = $runner->start( array_map( 'strval', (array) $req->get_param( 'modules' ) ), '', 'admin' );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'strata_bad_module', __( 'Unknown module.', 'strata-site-audit' ), 400 );
		} catch ( \RuntimeException $e ) {
			return $this->error( 'strata_scan_running', __( 'A scan is already in progress.', 'strata-site-audit' ), 409 );
		}
		return $this->ok( $runner->status( $id ), 201 );
	}

	/**
	 * GET /scans/current.
	 *
	 * @return \WP_REST_Response
	 */
	public function current() {
		$scan = $this->c->get( 'scans' )->current();
		if ( ! $scan ) {
			return $this->ok( null, 204 );
		}
		// A running scan whose batch action was lost (a fatal, a cleared queue)
		// gets a new one, so polling alone is enough to keep it moving.
		if ( in_array( $scan['status'], array( 'queued', 'running' ), true ) ) {
			$jobs = $this->c->get( 'jobs' );
			if ( ! $jobs->has_active( (int) $scan['id'] ) && ! $this->c->get( 'runner' )->is_locked( (int) $scan['id'] ) ) {
				$jobs->schedule( (int) $scan['id'] );
			}
		}
		return $this->ok( $this->c->get( 'runner' )->status( (int) $scan['id'] ) );
	}

	/**
	 * GET /scans/latest: the latest finished scan.
	 *
	 * @return \WP_REST_Response
	 */
	public function latest() {
		$id = $this->c->get( 'scans' )->latest_completed();
		if ( null === $id ) {
			return $this->ok( null, 204 );
		}
		return $this->ok( $this->c->get( 'runner' )->status( $id ) );
	}

	/**
	 * POST /scans/{id}/{action}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function control( WP_REST_Request $req ) {
		$id     = (int) $req['id'];
		$runner = $this->c->get( 'runner' );
		if ( null === $runner->status( $id ) ) {
			return $this->error( 'strata_not_found', __( 'Scan not found.', 'strata-site-audit' ), 404 );
		}
		switch ( (string) $req['action'] ) {
			case 'pause':
				$changed = $runner->pause( $id );
				break;
			case 'resume':
				$changed = $runner->resume( $id );
				break;
			default:
				$changed = $runner->cancel( $id );
		}
		if ( ! $changed ) {
			return $this->error( 'strata_scan_finished', __( 'This scan has already finished.', 'strata-site-audit' ), 409 );
		}
		return $this->ok( $runner->status( $id ) );
	}
}
