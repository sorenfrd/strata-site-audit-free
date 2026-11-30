<?php
/**
 * Fixes and action log endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\FixResult;
use Strata\Fixes\FixService;
use WP_REST_Request;

/**
 * POST /fixes, POST /actions/{id}/undo, GET /actions.
 */
final class FixesController extends BaseController {
	/**
	 * The `args` parameter of every route that takes fix arguments. `alt` (Add alt text) is declared, so the
	 * REST API turns away anything but text of at most 250 characters before a fixer runs; the fixer keeps its
	 * own check for WP-CLI and other callers. The arguments of the other fixes pass as they are sent.
	 */
	const ARGS = array(
		'type'       => 'object',
		'default'    => array(),
		'properties' => array(
			'alt' => array(
				'type'      => 'string',
				'maxLength' => \Strata\Fixes\Fixers\SetAltTextFixer::MAX,
			),
		),
	);

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/fixes',
			'POST',
			array( $this, 'apply' ),
			array(
				'finding_id' => array(
					'type'     => 'integer',
					'required' => true,
				),
				'fix_type'   => array(
					'type'     => 'string',
					'required' => true,
				),
				'args'       => self::ARGS,
			)
		);
		$this->route( '/actions/(?P<id>\d+)/undo', 'POST', array( $this, 'undo' ) );
		$this->route( '/actions', 'GET', array( $this, 'list' ), $this->paginate_args() );
	}

	/**
	 * Applies a fix.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply( WP_REST_Request $req ) {
		$result = $this->c->get( 'fixes' )->apply( (int) $req['finding_id'], (string) $req['fix_type'], (array) $req->get_param( 'args' ) );
		if ( ! $result->ok ) {
			$status = FixResult::ALREADY_RESOLVED === $result->code ? 409 : 400;
			$data   = null !== $result->action_id ? array( 'action_id' => $result->action_id ) : array();
			return $this->error( 'strata_fix_failed', $result->message, $status, $data );
		}
		return $this->ok(
			array(
				'ok'        => true,
				'message'   => $result->message,
				'action_id' => $result->action_id,
			)
		);
	}

	/**
	 * Undoes an action.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( WP_REST_Request $req ) {
		$result = $this->c->get( 'fixes' )->undo( (int) $req['id'] );
		if ( ! $result->ok ) {
			return $this->error( 'strata_undo_failed', $result->message, 400 );
		}
		// `remaining` is over 0 when the Undo put back part of a long record and left the rest to the next
		// request (a queue of images): the admin asks again until it is 0.
		return $this->ok(
			array(
				'ok'        => true,
				'message'   => $result->message,
				'remaining' => max( 0, (int) ( $result->details['remaining'] ?? 0 ) ),
			)
		);
	}

	/**
	 * Action log, newest first.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function list( WP_REST_Request $req ) {
		$per  = (int) $req['per_page'];
		$page = $this->c->get( 'actions' )->list( (int) $req['page'], $per );
		$out  = array();
		$open = $this->c->get( 'actions' )->open_in_batches( array_column( $page['items'], 'batch_id' ) );
		foreach ( $page['items'] as $a ) {
			$user  = get_userdata( (int) $a['user_id'] );
			$out[] = array(
				'id'         => $a['id'],
				'fix_type'   => $a['fix_type'],
				'target'     => $a['target'],
				'result'     => $a['result'],
				'created_at' => $a['created_at'],
				'undone_at'  => $a['undone_at'],
				'finding_id' => $a['finding_id'],
				'batch_id'   => $a['batch_id'],
				'batch_open' => null === $a['batch_id'] ? 0 : ( $open[ $a['batch_id'] ] ?? 0 ),
				'can_undo'   => FixService::undoable( (string) $a['fix_type'] ),
				'user'       => $user ? $user->display_name : ( 'scan' === $a['fix_type'] || ( \Strata\Database\Bin::TYPE === $a['fix_type'] && 0 === (int) $a['user_id'] ) ? __( 'Automatic', 'strata-site-audit' ) : '' ),
				'event'      => 'scan' === $a['fix_type'] ? (string) ( $a['snapshot']['event'] ?? '' ) : null,
				'scan_id'    => 'scan' === $a['fix_type'] ? (int) ( $a['snapshot']['scan_id'] ?? 0 ) : null,
			);
		}
		return $this->paged( $out, $page['total'], $per );
	}
}
