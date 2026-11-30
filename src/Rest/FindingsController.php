<?php
/**
 * Findings endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\Recommendations;
use Strata\Health\Scoring;
use WP_REST_Request;

/**
 * GET /findings, POST /findings/{id}/ignore, POST /findings/{id}/recheck.
 */
final class FindingsController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/findings',
			'GET',
			array( $this, 'list' ),
			$this->paginate_args() + array(
				'scan_id'    => array( 'type' => 'integer' ),
				'scanner'    => array( 'type' => 'string' ),
				'area'       => array(
					'type' => 'string',
					'enum' => array_keys( Scoring::AREAS ),
				),
				'severity'   => array( 'type' => 'string' ),
				'confidence' => array(
					'type' => 'string',
					'enum' => array_merge( array( '', 'all' ), \Strata\Analysis\Confidence::LEVELS ),
				),
				'status'     => array(
					'type'    => 'string',
					'default' => 'open',
				),
				'rule'       => array( 'type' => 'string' ),
				'search'     => array( 'type' => 'string' ),
				'asset_id'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			)
		);
		$this->route(
			'/findings/(?P<id>\d+)/ignore',
			'POST',
			array( $this, 'ignore' ),
			array(
				'intentional' => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'reason'      => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		$this->route( '/findings/(?P<id>\d+)/recheck', 'POST', array( $this, 'recheck' ) );
	}

	/**
	 * Lists findings from the current view (the latest result per audit area, or as of the given scan).
	 * `area` narrows to one health score area (content, code, css, links, conflicts); `asset_id` to the
	 * findings about one asset (the media preview lists a file's issues this way).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function list( WP_REST_Request $req ) {
		$view = $this->view( $req );
		$per  = (int) $req['per_page'];
		if ( null === $view ) {
			return $this->paged( array(), 0, $per );
		}
		$filters = array( 'view' => $view );
		foreach ( array( 'scanner', 'search' ) as $k ) {
			if ( '' !== (string) $req->get_param( $k ) ) {
				$filters[ $k ] = (string) $req->get_param( $k );
			}
		}
		// A health score area is the scanners Scoring groups under it, so the list matches the area's counts.
		$area = (string) $req->get_param( 'area' );
		if ( '' !== $area ) {
			$scanners = Scoring::AREAS[ $area ];
			$only     = (string) $req->get_param( 'scanner' );
			if ( '' !== $only ) {
				$scanners = array_values( array_intersect( $scanners, array( $only ) ) );
			}
			$filters['scanner'] = $scanners;
			if ( array() === $filters['scanner'] ) {
				return $this->paged( array(), 0, $per );
			}
		}
		if ( (int) $req->get_param( 'asset_id' ) > 0 ) {
			$filters['asset_id'] = (int) $req->get_param( 'asset_id' );
		}
		foreach ( array( 'severity', 'status', 'rule' ) as $k ) {
			$v = (string) $req->get_param( $k );
			if ( '' !== $v && 'all' !== $v ) {
				$filters[ $k ] = array_map( 'trim', explode( ',', $v ) );
			}
		}
		// How sure Strata is: confirmed on the live site, found in stored data, or not checked.
		$confidence = (string) $req->get_param( 'confidence' );
		if ( '' !== $confidence && 'all' !== $confidence ) {
			$filters['confidence'] = $confidence;
		}
		$page = $this->c->get( 'findings' )->query( $filters, (int) $req['page'], $per );
		return $this->paged(
			Recommendations::payloads( $page['items'] ),
			$page['total'],
			$per
		);
	}

	/**
	 * Checks a link finding's address again now, through the fix service. When it loads, the finding is marked
	 * resolved and logged in Activity (Undo opens it again); otherwise nothing changes and the answer says what
	 * Strata saw.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recheck( WP_REST_Request $req ) {
		if ( null === $this->c->get( 'findings' )->get( (int) $req['id'] ) ) {
			return $this->error( 'strata_not_found', __( 'Finding not found.', 'strata-site-audit' ), 404 );
		}
		$r = $this->c->get( 'fixes' )->apply( (int) $req['id'], 'recheck' );
		if ( ! $r->ok && ! in_array( $r->code, array( \Strata\Fixes\Fixers\RecheckFixer::STILL_BROKEN, \Strata\Fixes\Fixers\RecheckFixer::NOT_CHECKED ), true ) ) {
			return $this->error( 'strata_recheck_failed', $r->message, 400 );
		}
		$facts = $r->ok ? $r->snapshot : $r->details;
		return $this->ok(
			array(
				'ok'        => true,
				'resolved'  => $r->ok,
				'status'    => (int) ( $facts['status'] ?? 0 ),
				'checked'   => (string) ( $facts['checked'] ?? '' ),
				'message'   => $r->message,
				'action_id' => $r->action_id,
			)
		);
	}

	/**
	 * Ignores a finding through the fix service so it can be undone; with `intentional` and a `reason`, accepts
	 * it as intentional.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ignore( WP_REST_Request $req ) {
		$args = (bool) $req->get_param( 'intentional' )
			? array(
				'intentional' => true,
				'reason'      => (string) $req->get_param( 'reason' ),
			)
			: array();
		$r    = $this->c->get( 'fixes' )->apply( (int) $req['id'], 'ignore', $args );
		if ( ! $r->ok ) {
			return $this->error( 'strata_ignore_failed', $r->message, 400 );
		}
		return $this->ok(
			array(
				'ok'        => true,
				'action_id' => $r->action_id,
			)
		);
	}
}
