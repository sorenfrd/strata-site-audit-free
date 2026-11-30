<?php
/**
 * Database screen endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Database\Bin;
use Strata\Database\BuildUp;
use Strata\Database\Leftovers;
use WP_REST_Request;

/**
 * The Database screen reads the database live: there is no scan behind it.
 *
 * GET /database/leftovers (options, tables and scheduled events of plugins that are gone, and the autoload
 * summary), GET /database/buildup (every kind with its counts, and the logs installed plugins keep),
 * GET /database/trash (what was moved out, paged), POST /database/trash { kind, name } (move one item),
 * POST /database/trash/<id>/restore, POST /database/trash/<id>/delete, POST /database/autoload { name }
 * and POST /database/cleanup { kind, days, run } (one batch of a cleanup).
 */
final class DatabaseController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/database/leftovers', 'GET', array( $this, 'leftovers' ) );
		$this->route(
			'/database/buildup',
			'GET',
			array( $this, 'buildup' ),
			array(
				'days' => array(
					'type'    => 'integer',
					'default' => BuildUp::DEFAULT_AGE,
					'enum'    => BuildUp::AGES,
				),
			)
		);
		$this->route( '/database/trash', 'GET', array( $this, 'trash' ), $this->paginate_args() );
		$this->route(
			'/database/trash',
			'POST',
			array( $this, 'move' ),
			array(
				'kind' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( 'option', 'table', 'cron' ),
				),
				'name' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 191,
				),
			)
		);
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		$this->route( '/database/trash/(?P<id>\d+)/restore', 'POST', array( $this, 'restore' ), $id );
		$this->route( '/database/trash/(?P<id>\d+)/delete', 'POST', array( $this, 'delete' ), $id );
		$this->route(
			'/database/autoload',
			'POST',
			array( $this, 'autoload' ),
			array(
				'name' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 191,
				),
			)
		);
		$this->route(
			'/database/cleanup',
			'POST',
			array( $this, 'cleanup' ),
			array(
				'kind' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => BuildUp::KINDS,
				),
				'days' => array(
					'type'    => 'integer',
					'default' => BuildUp::DEFAULT_AGE,
					'enum'    => BuildUp::AGES,
				),
				'run'  => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
			)
		);
	}

	/**
	 * What removed plugins left behind.
	 */
	public function leftovers(): \WP_REST_Response {
		$l = new Leftovers();
		return $this->ok(
			array(
				'options'    => $l->options(),
				'tables'     => $l->tables(),
				'events'     => $l->events(),
				'autoload'   => $l->autoload(),
				// On a network a table can belong to more than one site.
				'can_tables' => ! is_multisite() || current_user_can( 'manage_network' ),
			)
		);
	}

	/**
	 * What the site collected, by kind.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function buildup( WP_REST_Request $req ): \WP_REST_Response {
		$days = BuildUp::age( (int) $req['days'] );
		return $this->ok(
			array(
				'days'  => $days,
				'ages'  => BuildUp::AGES,
				'kinds' => $this->build_up()->summary( $days ),
				'logs'  => $this->build_up()->logs(),
			)
		);
	}

	/**
	 * One page of the trash, newest first, with who moved each item.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function trash( WP_REST_Request $req ): \WP_REST_Response {
		$per   = (int) $req['per_page'];
		$page  = $this->c->get( 'db_trash' )->page( (int) $req['page'], $per );
		$names = array();
		$items = array();
		foreach ( $page['items'] as $item ) {
			$uid = (int) $item['user_id'];
			if ( ! isset( $names[ $uid ] ) ) {
				$user          = $uid > 0 ? get_userdata( $uid ) : false;
				$names[ $uid ] = $user ? (string) $user->display_name : '';
			}
			unset( $item['payload'] ); // An option's value can be large and can hold secrets: the list never needs it.
			$item['user'] = $names[ $uid ];
			$items[]      = $item;
		}
		return $this->paged( $items, $page['total'], $per );
	}

	/**
	 * Moves one leftover to the trash.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function move( WP_REST_Request $req ) {
		return $this->answer( $this->bin()->move( (string) $req['kind'], (string) $req['name'] ) );
	}

	/**
	 * Puts one item of the trash back.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( WP_REST_Request $req ) {
		return $this->answer( $this->bin()->restore( (int) $req['id'] ) );
	}

	/**
	 * Deletes one item of the trash for good.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( WP_REST_Request $req ) {
		return $this->answer( $this->bin()->delete( (int) $req['id'] ) );
	}

	/**
	 * Stops one option loading on every page.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function autoload( WP_REST_Request $req ) {
		return $this->answer( $this->bin()->stop_autoload( (string) $req['name'] ) );
	}

	/**
	 * One batch of a cleanup.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cleanup( WP_REST_Request $req ) {
		return $this->answer( $this->build_up()->clean( (string) $req['kind'], (int) $req['days'], (int) $req['run'] ) );
	}

	/**
	 * A result as a response: what was done, or a refusal with its reason.
	 *
	 * @param array<string,mixed> $result Result of the service.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function answer( array $result ) {
		if ( empty( $result['ok'] ) ) {
			return $this->error( 'strata_database_refused', (string) ( $result['message'] ?? '' ), 409 );
		}
		return $this->ok( $result );
	}

	/**
	 * The trash service.
	 */
	private function bin(): Bin {
		return $this->c->get( 'database_bin' );
	}

	/**
	 * The build-up service.
	 */
	private function build_up(): BuildUp {
		return $this->c->get( 'database_buildup' );
	}
}
