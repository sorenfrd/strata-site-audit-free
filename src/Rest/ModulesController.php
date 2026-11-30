<?php
/**
 * REST: the audit areas and their last run.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Engine\ModuleCatalog;
use Strata\Engine\ModuleRegistry;
use Strata\Repository\FindingRepository;
use Strata\Repository\ScanRepository;

/**
 * GET /modules.
 */
final class ModulesController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/modules', 'GET', array( $this, 'list' ) );
	}

	/**
	 * Every module in run order: plan, availability, requirements and the newest finished run that included it.
	 * A Pro area that is not registered but has a finished run (the license lapsed) is marked needs_pro
	 * and has no last run.
	 *
	 * `last.stale` is null, or says that a newer scan tried the area and could not finish it, so the run shown
	 * is an older one: `since`, when the first such scan finished (GMT). It is what the area row reads; the
	 * scan id and the count stay with the scan (ScanView::stale_for()).
	 *
	 * @return \WP_REST_Response
	 */
	public function list() {
		/** @var ModuleRegistry $registry */
		$registry = $this->c->get( 'modules' );
		/** @var ScanRepository $scans */
		$scans = $this->c->get( 'scans' );
		/** @var FindingRepository $findings */
		$findings = $this->c->get( 'findings' );
		$out      = array();
		// Open issues per area come from the scan that holds that area's current results, grouped by the
		// module that owns each rule (a broken external link belongs to External links, not Links).
		$view   = $scans->view();
		$view   = null === $view ? null : $view->only( $registry->ids() );
		$counts = array();
		foreach ( null === $view ? array() : $findings->rule_counts( $view ) as $scanner => $rows ) {
			foreach ( $rows as $row ) {
				$module            = ModuleCatalog::module_of_finding( (string) $scanner, $row[0] );
				$by_sev            = $counts[ $module ] ?? array();
				$by_sev[ $row[1] ] = ( $by_sev[ $row[1] ] ?? 0 ) + $row[2];
				$counts[ $module ] = $by_sev;
			}
		}
		foreach ( ModuleCatalog::all() as $id => $info ) {
			$available = $registry->has( $id );
			$last      = null;
			$in_view   = null === $view ? null : $view->scan_for( $id );
			$scan      = null === $in_view ? $scans->latest_completed_with( $id ) : $scans->get( $in_view );
			// A Pro area that ran before the license lapsed: its results are no longer read, so no date.
			$needs_pro = ! $available && ModuleCatalog::is_pro( $id ) && ! empty( $scan );
			if ( $scan && ! $needs_pro ) {
				$scan_id = (int) $scan['id'];
				$by      = $counts[ $id ] ?? array();
				$marker  = null === $view ? null : $view->stale_for( $id );
				$last    = array(
					'scan_id'     => $scan_id,
					'finished_at' => (string) $scan['finished_at'],
					'duration'    => isset( $scan['progress']['durations'][ $id ] ) ? (int) $scan['progress']['durations'][ $id ] : null,
					'counts'      => array(
						'critical' => (int) ( $by['critical'] ?? 0 ),
						'warning'  => (int) ( $by['warning'] ?? 0 ),
						'notice'   => (int) ( $by['notice'] ?? 0 ),
					),
					'stale'       => null === $marker ? null : array( 'since' => $marker['since'] ),
				);
			}
			$out[] = array(
				'id'          => $id,
				'label'       => $info['label'],
				'description' => $info['description'],
				// The health score the area counts toward: the Overview groups its rows under the five scores.
				'area'        => \Strata\Health\Scoring::area_of( $id ),
				'pro'         => ModuleCatalog::is_pro( $id ),
				'available'   => $available,
				'needs_pro'   => $needs_pro,
				'requires'    => $info['requires'],
				'last'        => $last,
			);
		}
		return $this->ok( $out );
	}
}
