<?php
/**
 * CSV export.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanView;
use WP_REST_Request;

/**
 * GET /export/csv streams findings of the current view.
 */
final class ExportController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/export/csv', 'GET', array( $this, 'download' ), array( 'scan_id' => array( 'type' => 'integer' ) ) );
	}

	/**
	 * Sends the CSV and stops.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function download( WP_REST_Request $req ) {
		$view = $this->view( $req );
		if ( null === $view ) {
			return $this->error( 'strata_no_scan', __( 'Run a scan first.', 'strata-site-audit' ), 404 );
		}
		$scan = $view->newest();
		/**
		 * Filters the finding filters of a CSV export (Pro: only issues confirmed on the live site).
		 *
		 * @param array<string,mixed> $filters FindingRepository::query() filters, such as `confidence`.
		 * @param WP_REST_Request     $req     Request.
		 */
		$filters = (array) apply_filters( 'strata_export_filters', array(), $req );
		$csv     = self::csv( $view, $filters );
		/**
		 * Filters the download name of an export.
		 *
		 * @param string $name    File name.
		 * @param string $format  Export format.
		 * @param int    $scan_id Scan.
		 */
		$name = sanitize_file_name( (string) apply_filters( 'strata_export_filename', 'strata-findings-' . gmdate( 'Y-m-d' ) . '.csv', 'csv', $scan ) );
		return $this->serve_file(
			self::CSV_BOM . $csv,
			array(
				'Content-Type'        => 'text/csv; charset=utf-8',
				'Content-Disposition' => 'attachment; filename="' . $name . '"',
			)
		);
	}

	/**
	 * CSV text for the findings of a view: every status, with how sure Strata is (`confidence`) and the
	 * reason of a finding accepted as intentional (status `accepted`) or the note of one a person marked as
	 * wrong (status `wrong`).
	 *
	 * @param ScanView            $view    View.
	 * @param array<string,mixed> $filters Extra FindingRepository::query() filters, such as `confidence`.
	 */
	public static function csv( ScanView $view, array $filters = array() ): string {
		$repo  = \Strata\Core\Plugin::container()->get( 'findings' );
		$rows  = array( array( 'id', 'scanner', 'rule', 'severity', 'status', 'title', 'reach', 'key', 'confidence', 'reason' ) );
		$found = $repo->query( array( 'view' => $view ) + array_intersect_key( $filters, array_flip( array( 'confidence', 'status', 'severity' ) ) ), 1, PHP_INT_MAX >> 32 )['items'];
		foreach ( $found as $f ) {
			$rows[] = array( (string) $f->id, $f->scanner, $f->rule, $f->severity, $f->status, $f->title, (string) $f->reach, (string) $f->evidence['key'], \Strata\Analysis\Confidence::of( $f ), (string) ( $f->evidence[ \Strata\Repository\FindingRepository::REASON_KEY ] ?? $f->evidence[ \Strata\Repository\FindingRepository::NOTE_KEY ] ?? '' ) );
		}
		$out = '';
		foreach ( $rows as $row ) {
			$out .= implode( ',', array_map( array( self::class, 'cell' ), $row ) ) . "\n";
		}
		return $out;
	}

	/**
	 * One CSV cell, guarded against spreadsheet formula injection.
	 *
	 * @param string $v Value.
	 */
	public static function cell( string $v ): string {
		if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$v = "'" . $v;
		}
		if ( preg_match( '/[",\n\r]/', $v ) ) {
			$v = '"' . str_replace( '"', '""', $v ) . '"';
		}
		return $v;
	}
}
