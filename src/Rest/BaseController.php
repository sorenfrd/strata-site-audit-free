<?php
/**
 * Shared REST controller behavior.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Capabilities;
use Strata\Core\Container;
use Strata\Domain\ScanView;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Base controller: namespace, permissions, response helpers.
 */
abstract class BaseController {
	const NS = 'strata/v1';

	/** @var Container */
	protected $c;

	/**
	 * @param Container $c Container.
	 */
	public function __construct( Container $c ) {
		$this->c = $c;
	}

	/**
	 * Registers routes.
	 */
	abstract public function register_routes(): void;

	/**
	 * Permission callback for every route.
	 *
	 * @return bool|WP_Error
	 */
	public function permission() {
		if ( Capabilities::can_manage() ) {
			return true;
		}
		return new WP_Error(
			'strata_forbidden',
			__( 'You do not have permission to use Strata.', 'strata-site-audit' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * Registers a route with the shared permission callback.
	 *
	 * @param string               $route   Route.
	 * @param string               $methods Methods.
	 * @param callable             $cb      Callback.
	 * @param array<string, mixed> $args    Args schema.
	 */
	protected function route( string $route, string $methods, callable $cb, array $args = array() ): void {
		register_rest_route(
			self::NS,
			$route,
			array(
				'methods'             => $methods,
				'callback'            => $cb,
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * The byte order mark a CSV file starts with. A spreadsheet that opens a CSV without one reads it in the
	 * computer's own encoding and shows "café" as "cafÃ©". Programs that read CSV as UTF-8 skip it, and
	 * Strata's own redirect import does.
	 */
	const CSV_BOM = "\xEF\xBB\xBF";

	/**
	 * Answers this request with a file download instead of JSON. The hook serves this one response and then
	 * unhooks itself, so a later request in the same process (WP-CLI, tests, a persistent PHP worker) is never
	 * answered with this file.
	 *
	 * @param string               $body    File bytes, sent as is.
	 * @param array<string,string> $headers Headers, such as Content-Type and Content-Disposition.
	 */
	protected function serve_file( string $body, array $headers ): WP_REST_Response {
		$serve = null;
		$serve = static function ( $served, $result = null, $request = null, $server = null ) use ( $body, $headers, &$serve ) {
			remove_filter( 'rest_pre_serve_request', $serve, 10 );
			unset( $result, $request );
			if ( $served ) {
				return $served;
			}
			foreach ( $headers as $key => $value ) {
				if ( $server instanceof \WP_REST_Server ) {
					$server->send_header( $key, $value );
				} else {
					header( $key . ': ' . $value );
				}
			}
			echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download: CSV cells are guarded by their writers, JSON is encoded, PDF is binary.
			return true;
		};
		add_filter( 'rest_pre_serve_request', $serve, 10, 4 );
		return $this->ok( null );
	}

	/**
	 * Success response.
	 *
	 * @param mixed $data   Data.
	 * @param int   $status HTTP status.
	 */
	protected function ok( $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * Error response.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int                 $status  HTTP status.
	 * @param array<string,mixed> $data    Extra data for the client, such as a partial action id.
	 */
	protected function error( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( $code, $message, array_merge( $data, array( 'status' => $status ) ) );
	}

	/**
	 * Standard pagination args.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function paginate_args(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 50,
				'minimum' => 1,
				'maximum' => 100,
			),
		);
	}

	/**
	 * Paginated response with WordPress total headers.
	 *
	 * @param array<int,mixed> $items    Items.
	 * @param int              $total    Total.
	 * @param int              $per_page Per page.
	 */
	protected function paged( array $items, int $total, int $per_page ): WP_REST_Response {
		$res = new WP_REST_Response( $items, 200 );
		$res->header( 'X-WP-Total', (string) $total );
		$res->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / max( 1, $per_page ) ) ) );
		return $res;
	}

	/**
	 * The current view for a request: the view as of the scan given in `scan_id`, or the latest finished scan.
	 * A failed or cancelled scan given by id reads its own rows. Null when there is no such scan to read.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	protected function view( WP_REST_Request $req ): ?ScanView {
		$id    = (int) $req->get_param( 'scan_id' );
		$scans = $this->c->get( 'scans' );
		$view  = $id > 0 ? $scans->view_or_own( $id ) : $scans->view();
		// Areas whose module is no longer registered (a lapsed Pro license) are hidden.
		return null === $view ? null : $view->only( $this->c->get( 'modules' )->ids() );
	}

	/**
	 * The scan that holds a module's current results for a request, or null when the module was never
	 * scanned or there is no finished scan to read.
	 *
	 * @param WP_REST_Request $req    Request.
	 * @param string          $module Module id.
	 */
	protected function module_scan( WP_REST_Request $req, string $module ): ?int {
		$view = $this->view( $req );
		return null === $view ? null : $view->scan_for( $module );
	}
}
