<?php
/**
 * Health endpoint.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanView;
use Strata\Health\Scoring;
use Strata\Health\Summary;
use WP_REST_Request;

/**
 * GET /health: overall score (Scoring::overall), area scores, fix-first list and source status from the current view (the latest result per audit area).
 *
 * It also says which areas show older results because the last scan that tried them could not finish:
 * `stale` (module id to since, results_at, area and scanner) and, per area, `stale_since`. That is no area
 * state and changes no score (Scoring::states() knows nothing of it). The admin takes the area and the
 * scanner of a marked module from here and keeps no list of its own.
 */
final class HealthController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/health', 'GET', array( $this, 'get' ), array( 'scan_id' => array( 'type' => 'integer' ) ) );
	}

	/**
	 * Health summary.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function get( WP_REST_Request $req ) {
		$view = $this->view( $req );
		if ( null === $view ) {
			$areas = Scoring::areas( array(), 1, 0, Scoring::states( null, array() ) );
			return $this->ok(
				array(
					'scan_id'       => null,
					'overall'       => Scoring::overall( $areas ),
					'overall_basis' => Scoring::overall_basis( $areas ),
					'areas'         => self::with_stale_since( $areas, array() ),
					'fix_first'     => array(),
					'sources'       => new \stdClass(),
					'stale'         => new \stdClass(),
					'previous'      => null,
				)
			);
		}
		$summary            = Summary::build( $this->c, $view );
		$stale              = $this->stale( $view );
		$summary['areas']   = self::with_stale_since( $summary['areas'], $stale );
		$summary['sources'] = (object) $summary['sources'];
		$summary['counts']  = (object) $summary['counts'];
		$summary['stale']   = (object) $stale;
		// The scan before, for "up 4 since the scan before": its health number as that scan left it, and when it
		// finished. Null for a site's first scan, and when either scan has no number.
		$summary['previous'] = null;
		$scans               = $this->c->get( 'scans' );
		$before              = null === $summary['overall'] ? null : $scans->previous_completed( $view->newest() );
		$earlier             = null === $before ? null : $scans->view( $before );
		$was                 = null === $earlier ? null : Summary::overall( $this->c, $earlier );
		if ( null !== $was ) {
			$summary['previous'] = array(
				'overall'     => $was,
				'finished_at' => (string) ( $scans->get( $before )['finished_at'] ?? '' ),
			);
		}
		return $this->ok( $summary );
	}

	/**
	 * The modules of a view that show older results because the last scan that tried them could not finish:
	 * module id to when the first such scan finished, when the scan whose results are shown finished (both
	 * GMT, Y-m-d H:i:s), and where the module's findings are listed: the health area and the scanner id
	 * (a Pro module that stores its findings with a Free one is listed there). One scan read per source scan
	 * of a marked module.
	 *
	 * @param ScanView $view View.
	 * @return array<string,array{since:string,results_at:?string,area:?string,scanner:string}>
	 */
	private function stale( ScanView $view ): array {
		$scans = $this->c->get( 'scans' );
		$dates = array();
		$out   = array();
		foreach ( $view->stale() as $module => $marker ) {
			$source = (int) $view->scan_for( (string) $module );
			if ( ! array_key_exists( $source, $dates ) ) {
				$scan             = $scans->get( $source );
				$dates[ $source ] = is_array( $scan ) && isset( $scan['finished_at'] ) ? (string) $scan['finished_at'] : null;
			}
			$out[ (string) $module ] = array(
				'since'      => $marker['since'],
				'results_at' => $dates[ $source ],
				'area'       => Scoring::area_of( (string) $module ),
				'scanner'    => Scoring::scanner_of( (string) $module ),
			);
		}
		return $out;
	}

	/**
	 * Adds `stale_since` to each area: the oldest `since` among the marked modules whose findings the area
	 * lists, or null.
	 *
	 * @param array<string,array<string,mixed>>                                                $areas Areas as Scoring::areas() returns them.
	 * @param array<string,array{since:string,results_at:?string,area:?string,scanner:string}> $stale Markers by module id.
	 * @return array<string,array<string,mixed>>
	 */
	private static function with_stale_since( array $areas, array $stale ): array {
		foreach ( array_keys( $areas ) as $area ) {
			$areas[ $area ]['stale_since'] = null;
		}
		foreach ( $stale as $entry ) {
			$area = $entry['area'];
			// The format sorts as text.
			if ( null !== $area && isset( $areas[ $area ] ) && ( null === $areas[ $area ]['stale_since'] || strcmp( $entry['since'], $areas[ $area ]['stale_since'] ) < 0 ) ) {
				$areas[ $area ]['stale_since'] = $entry['since'];
			}
		}
		return $areas;
	}
}
