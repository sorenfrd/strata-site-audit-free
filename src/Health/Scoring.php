<?php
/**
 * Health scores.
 *
 * @package Strata
 */

namespace Strata\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Scores each area 0 to 100 from weighted open findings, normalized by site size.
 */
final class Scoring {
	const AREAS = array(
		'content'   => array( 'builder-inventory', 'media', 'shortcodes' ),
		'code'      => array( 'code-inventory' ),
		'css'       => array( 'css-analysis' ),
		'links'     => array( 'links', 'pages' ),
		'conflicts' => array( 'conflicts' ),
	);

	/** Area states: results to score, no results yet, or a source the area needs could not be read. */
	const SCANNED     = 'scanned';
	const NOT_SCANNED = 'not_scanned';
	const FAILED      = 'failed';

	/** Sources (scan progress `sources` keys) each area needs; code areas add the code adapters' ids. */
	const AREA_SOURCES = array(
		'content' => array( 'shortcodes' ),
		'links'   => array( 'loopback' ),
	);

	const WEIGHTS = array(
		'critical' => 10,
		'warning'  => 3,
		'notice'   => 1,
		'info'     => 0,
	);

	/**
	 * Score for severity counts.
	 *
	 * @param array<string,int> $severity_counts Severity => count.
	 * @param int               $site_pages      Published pages and posts.
	 */
	public static function score( array $severity_counts, int $site_pages ): int {
		$penalty = 0;
		foreach ( $severity_counts as $sev => $n ) {
			$penalty += ( self::WEIGHTS[ $sev ] ?? 0 ) * (int) $n;
		}
		$normalized = $penalty / max( 1.0, sqrt( max( 0, $site_pages ) ) );
		return (int) round( 100 * exp( -$normalized / 25 ) );
	}

	/** Findings of one rule beyond this many add nothing more: breadth of problems matters, not volume. */
	const RULE_CAP = 25;

	/**
	 * State of every area in a view: not_scanned until every module of the area (but a companion of another
	 * one) has results in it, failed when
	 * a source the area needs could not be read, scanned otherwise.
	 *
	 * @param \Strata\Domain\ScanView|null $view         View, or null for none.
	 * @param array<string,mixed>           $sources      Source => status ('ok', 'unreadable: why', ...).
	 * @param string[]                      $code_sources Ids of the code sources (the code area needs them).
	 * @return array<string,string>
	 */
	public static function states( ?\Strata\Domain\ScanView $view, array $sources, array $code_sources = array() ): array {
		$needs         = self::AREA_SOURCES;
		$needs['code'] = $code_sources;
		$out           = array();
		foreach ( self::AREAS as $area => $modules ) {
			$state = self::SCANNED;
			foreach ( $modules as $module ) {
				if ( self::companion_in( $module, $modules ) ) {
					// It runs with every scan of the module it accompanies, so that module's scan is enough (a
					// scan from before the companion existed still scores the area).
					continue;
				}
				if ( null === $view || null === $view->scan_for( $module ) ) {
					$state = self::NOT_SCANNED;
					break;
				}
			}
			if ( self::SCANNED === $state ) {
				foreach ( $needs[ $area ] ?? array() as $source ) {
					if ( 0 === strpos( (string) ( $sources[ $source ] ?? '' ), 'unreadable' ) ) {
						$state = self::FAILED;
						break;
					}
				}
			}
			$out[ $area ] = $state;
		}
		return $out;
	}

	/**
	 * The health area a module's findings count in, or null when it has none. AREAS groups scanner ids, and a
	 * Pro module that stores its findings under the scanner id of a Free module (ModuleCatalog::RULE_OWNERS)
	 * is not named there: its area is that scanner's.
	 *
	 * @param string $module Module id.
	 */
	public static function area_of( string $module ): ?string {
		$scanner = self::scanner_of( $module );
		foreach ( self::AREAS as $area => $scanners ) {
			if ( in_array( $scanner, $scanners, true ) ) {
				return (string) $area;
			}
		}
		return null;
	}

	/**
	 * The scanner id a module's findings are listed under: its own, or the Free module's it stores them with.
	 *
	 * @param string $module Module id.
	 */
	public static function scanner_of( string $module ): string {
		$stored = \Strata\Engine\ModuleCatalog::scanner_of_rule_owner( $module );
		return null === $stored ? $module : $stored;
	}

	/**
	 * Whether a module is a companion (ModuleCatalog::COMPANIONS) of another module of the same area.
	 *
	 * @param string   $module  Module id.
	 * @param string[] $modules Modules of the area.
	 */
	private static function companion_in( string $module, array $modules ): bool {
		foreach ( $modules as $other ) {
			if ( $other !== $module && in_array( $module, \Strata\Engine\ModuleCatalog::companions( $other ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Area scores. An area that is not scanned, or whose scan failed, has no score (null): "No open issues"
	 * would claim something Strata never checked.
	 *
	 * @param array<string,mixed>       $by_scanner  Scanner => list of rules as array{0:string,1:string,2:int,3:int}
	 *                                               (rule, severity, open count, total reach), or the older
	 *                                               scanner => severity => count map.
	 * @param int                       $site_pages  Pages on the site; normalizes everything but media.
	 * @param int                       $attachments Media library size; normalizes the media scanner. 0 falls back to pages.
	 * @param array<string,string>|null $states      Area => state from states(); null scores every area.
	 * @return array<string,array{score:?int,counts:array<string,int>,state:string}>
	 */
	public static function areas( array $by_scanner, int $site_pages, int $attachments = 0, ?array $states = null ): array {
		$out = array();
		foreach ( self::AREAS as $area => $scanners ) {
			$counts  = array();
			$penalty = 0.0;
			foreach ( $scanners as $s ) {
				$rows = $by_scanner[ $s ] ?? array();
				$size = 'media' === $s && $attachments > 0 ? $attachments : $site_pages;
				$norm = max( 1.0, sqrt( max( 0, $size ) ) );
				foreach ( self::rules_of( $rows ) as $r ) {
					list( , $sev, $n, $reach ) = $r;
					$counts[ $sev ]            = ( $counts[ $sev ] ?? 0 ) + $n;
					$weight                    = self::WEIGHTS[ $sev ] ?? 0;
					if ( 0 === $weight || $n <= 0 ) {
						continue;
					}
					// Capped volume plus a slow-growing term for how many places the problem reaches.
					$penalty += $weight * ( min( $n, self::RULE_CAP ) + log1p( max( 0, $reach - $n ) ) ) / $norm;
				}
			}
			$state        = null === $states ? self::SCANNED : (string) ( $states[ $area ] ?? self::NOT_SCANNED );
			$out[ $area ] = array(
				'score'  => self::SCANNED === $state ? (int) round( 100 * exp( -$penalty / 25 ) ) : null,
				'counts' => $counts,
				'state'  => $state,
			);
		}
		return $out;
	}

	/**
	 * Overall health: the plain mean of the scores of the areas that have one, rounded; null when none has.
	 * Every scored area weighs the same, so the number moves as much for a fix in CSS as for one in Links.
	 *
	 * @param array<string,array{score:?int}> $areas Area scores as returned by areas().
	 */
	public static function overall( array $areas ): ?int {
		$scores = array();
		foreach ( $areas as $area ) {
			if ( isset( $area['score'] ) ) {
				$scores[] = (int) $area['score'];
			}
		}
		if ( array() === $scores ) {
			return null;
		}
		return (int) round( array_sum( $scores ) / count( $scores ) );
	}

	/**
	 * What the overall number stands on: how many areas have a score, out of how many, and the overall state.
	 * The state is scanned when any area has a score, failed when none has and an area's scan failed (so the
	 * screen says "Scan failed", not "Not scanned yet"), not_scanned otherwise.
	 *
	 * @param array<string,array{score:?int,state?:string}> $areas Area scores as returned by areas().
	 * @return array{scored:int,total:int,state:string}
	 */
	public static function overall_basis( array $areas ): array {
		$scored = 0;
		$failed = false;
		foreach ( $areas as $area ) {
			if ( isset( $area['score'] ) ) {
				++$scored;
			} elseif ( self::FAILED === ( $area['state'] ?? '' ) ) {
				$failed = true;
			}
		}
		$state = $scored > 0 ? self::SCANNED : ( $failed ? self::FAILED : self::NOT_SCANNED );
		return array(
			'scored' => $scored,
			'total'  => count( $areas ),
			'state'  => $state,
		);
	}

	/**
	 * Normalizes either input shape to rule rows.
	 *
	 * @param array<mixed> $rows Rule rows or a severity map.
	 * @return array<int,array{0:string,1:string,2:int,3:int}>
	 */
	private static function rules_of( array $rows ): array {
		$out = array();
		foreach ( $rows as $k => $v ) {
			if ( is_array( $v ) ) {
				$out[] = array( (string) ( $v[0] ?? '' ), (string) ( $v[1] ?? '' ), (int) ( $v[2] ?? 0 ), (int) ( $v[3] ?? ( $v[2] ?? 0 ) ) );
			} elseif ( is_string( $k ) ) {
				// Legacy severity => count: one anonymous rule per severity, reach equal to count.
				$out[] = array( $k, $k, (int) $v, (int) $v );
			}
		}
		return $out;
	}
}
