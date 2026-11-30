<?php
/**
 * Health summary of a scan.
 *
 * @package Strata
 */

namespace Strata\Health;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\Recommendations;
use Strata\Core\Container;
use Strata\Domain\ScanView;
use Strata\Engine\ModuleCatalog;

/**
 * Area scores, fix-first list and source status for one scan. Shared by GET /health and reports.
 */
final class Summary {
	/**
	 * Summary of a view: scores and fix-first from the latest result per audit area.
	 * The scan id and date are those of the scan the view was taken at; source status and counts
	 * are merged from every scan in the view, newest last.
	 *
	 * @param Container $c    Container.
	 * @param ScanView  $view View.
	 * @return array{scan_id:int, finished_at:?string, site_pages:int, overall:?int, overall_basis:array{scored:int,total:int,state:string}, areas:array<string,mixed>, fix_first:array<int,array<string,mixed>>, sources:array<string,string>, counts:array<string,int>}
	 */
	/**
	 * The health number of a view alone, or null when no area of it has a score: what the Overview compares the
	 * current number with for the scan before. One count of the view's open findings and nothing else of build().
	 *
	 * @param Container $c    Container.
	 * @param ScanView  $view View.
	 */
	public static function overall( Container $c, ScanView $view ): ?int {
		return Scoring::overall( self::areas( $c, $view )['areas'] );
	}

	/**
	 * The area scores of a view, with what was read to make them.
	 *
	 * @param Container $c    Container.
	 * @param ScanView  $view View.
	 * @return array{scan_id:int,scan:mixed,sources:array<string,mixed>,counts:array<string,mixed>,pages:int,areas:array<string,mixed>}
	 */
	private static function areas( Container $c, ScanView $view ): array {
		$scan_id = $view->newest();
		$scans   = $c->get( 'scans' );
		$scan    = $scans->get( $scan_id );
		$sources = array();
		$counts  = array();
		$modules = array_keys( ModuleCatalog::all() );
		foreach ( $view->scan_ids() as $id ) {
			$row      = $id === $scan_id ? $scan : $scans->get( $id );
			$progress = is_array( $row ) ? (array) ( $row['progress'] ?? array() ) : array();
			foreach ( array( 'sources', 'counts' ) as $part ) {
				foreach ( (array) ( $progress[ $part ] ?? array() ) as $key => $value ) {
					// An entry named after a module counts only from the scan that holds that module's results.
					if ( in_array( (string) $key, $modules, true ) && $view->scan_for( (string) $key ) !== $id ) {
						continue;
					}
					if ( 'sources' === $part ) {
						$sources[ $key ] = $value;
					} else {
						$counts[ $key ] = $value;
					}
				}
			}
		}
		$pages    = self::site_pages();
		$findings = $c->get( 'findings' );
		$code     = array();
		foreach ( (array) $c->get( 'code_adapters' ) as $adapter ) {
			$code[] = $adapter->id();
		}
		return array(
			'scan_id' => $scan_id,
			'scan'    => $scan,
			'sources' => $sources,
			'counts'  => $counts,
			'pages'   => $pages,
			'areas'   => Scoring::areas( $findings->rule_counts( $view ), $pages, self::attachments(), Scoring::states( $view, $sources, $code ) ),
		);
	}

	/**
	 * Summary of a view: scores and fix-first from the latest result per audit area.
	 *
	 * @param Container $c    Container.
	 * @param ScanView  $view View.
	 * @return array{scan_id:int, finished_at:?string, site_pages:int, overall:?int, overall_basis:array{scored:int,total:int,state:string}, areas:array<string,mixed>, fix_first:array<int,array<string,mixed>>, sources:array<string,string>, counts:array<string,int>}
	 */
	public static function build( Container $c, ScanView $view ): array {
		$parts    = self::areas( $c, $view );
		$scan_id  = $parts['scan_id'];
		$scan     = $parts['scan'];
		$sources  = $parts['sources'];
		$counts   = $parts['counts'];
		$pages    = $parts['pages'];
		$areas    = $parts['areas'];
		$findings = $c->get( 'findings' );
		$open     = $findings->query(
			array(
				'view'     => $view,
				'status'   => 'open',
				'severity' => array( 'critical', 'warning', 'notice' ),
			),
			1,
			10
		)['items'];
		return array(
			'scan_id'       => $scan_id,
			'finished_at'   => is_array( $scan ) && isset( $scan['finished_at'] ) ? (string) $scan['finished_at'] : null,
			'site_pages'    => $pages,
			'overall'       => Scoring::overall( $areas ),
			'overall_basis' => Scoring::overall_basis( $areas ),
			'areas'         => $areas,
			'fix_first'     => Recommendations::payloads( Prioritizer::top( $open, 10 ) ),
			'sources'       => $sources,
			'counts'        => $counts,
		);
	}

	/**
	 * Files in the media library.
	 */
	private static function attachments(): int {
		return (int) ( wp_count_posts( 'attachment' )->inherit ?? 0 );
	}

	/**
	 * Published public posts.
	 */
	private static function site_pages(): int {
		$total = 0;
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			$total += (int) ( wp_count_posts( $type )->publish ?? 0 );
		}
		return $total;
	}
}
