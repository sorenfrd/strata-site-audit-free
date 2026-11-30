<?php
/**
 * Redirects endpoint.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Redirect\RedirectCsv;
use Strata\Adapters\Redirect\RedirectSources;
use Strata\Adapters\Redirect\RedirectTester;
use Strata\Analysis\HttpProbe;
use WP_REST_Request;

/**
 * GET /redirects: every rule from every redirect source. GET /redirects/export: the same rules as CSV.
 * POST /redirects/test: tests one chunk of rules from `offset` on (RedirectTester).
 */
final class RedirectsController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/redirects', 'GET', array( $this, 'list' ) );
		$this->route( '/redirects/export', 'GET', array( $this, 'export' ) );
		$this->route(
			'/redirects/test',
			'POST',
			array( $this, 'test' ),
			array(
				'offset' => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
			)
		);
	}

	/**
	 * Rules.
	 *
	 * @return \WP_REST_Response
	 */
	public function list() {
		$out = array();
		foreach ( $this->c->get( 'redirect_sources' )->redirects() as $r ) {
			$row                 = $r->to_array();
			$row['source_label'] = RedirectSources::LABELS[ $r->source ] ?? $r->source;
			$out[]               = $row;
		}
		return $this->ok( $out );
	}

	/**
	 * Sends every rule as a CSV file and stops.
	 *
	 * @return \WP_REST_Response
	 */
	public function export() {
		$csv  = RedirectCsv::export( $this->c->get( 'redirect_sources' )->redirects() );
		$name = sanitize_file_name( 'redirects-' . gmdate( 'Y-m-d' ) . '.csv' );
		return $this->serve_file(
			self::CSV_BOM . $csv,
			array(
				'Content-Type'        => 'text/csv; charset=utf-8',
				'Content-Disposition' => 'attachment; filename="' . $name . '"',
			)
		);
	}

	/**
	 * Tests one chunk of rules.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function test( WP_REST_Request $req ) {
		$settings = $this->c->get( 'settings' );
		$tester   = new RedirectTester( new HttpProbe( $settings ) );
		$out      = $tester->run(
			$this->c->get( 'redirect_sources' )->redirects(),
			(int) $req->get_param( 'offset' ),
			max( 0, (int) $settings->get( 'crawl_delay_ms' ) )
		);
		foreach ( $out['results'] as $i => $row ) {
			unset( $out['results'][ $i ]['busy'] );
		}
		return $this->ok( $out );
	}
}
