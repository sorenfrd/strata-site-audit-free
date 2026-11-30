<?php
/**
 * Writes scan events to the activity log.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

use Strata\Repository\ActionRepository;
use Strata\Repository\ScanRepository;

/**
 * Listens to the scan lifecycle hooks and records each event as an activity row of type "scan".
 * Those rows have no fixer, so they can never be undone.
 */
final class ScanLog {
	const TYPE = 'scan';

	/** @var ActionRepository */
	private $actions;

	/** @var ScanRepository */
	private $scans;

	/**
	 * @param ActionRepository $actions Actions.
	 * @param ScanRepository   $scans   Scans.
	 */
	public function __construct( ActionRepository $actions, ScanRepository $scans ) {
		$this->actions = $actions;
		$this->scans   = $scans;
	}

	/**
	 * Attaches to the runner's hooks.
	 */
	public function register(): void {
		foreach ( array( 'started', 'paused', 'resumed', 'cancelled', 'done', 'failed' ) as $event ) {
			add_action(
				'strata_scan_' . $event,
				function ( $scan_id ) use ( $event ) {
					$this->record( (int) $scan_id, $event );
				},
				5
			);
		}
	}

	/**
	 * Records one event, unless the same event was the last one logged for that scan
	 * (strata_scan_cancelled fires again when a running batch notices the cancel).
	 *
	 * @param int    $scan_id Scan.
	 * @param string $event   Event name.
	 */
	public function record( int $scan_id, string $event ): void {
		$scan = $this->scans->get( $scan_id );
		if ( ! $scan ) {
			return;
		}
		// Only a cancel fires twice, so only a cancel needs the look back; every other event is written without
		// reading the table.
		if ( 'cancelled' === $event ) {
			$last = $this->actions->last_scan_event( $scan_id );
			if ( null !== $last && ( $last['snapshot']['event'] ?? '' ) === $event ) {
				return;
			}
		}
		$this->actions->log(
			get_current_user_id(),
			self::TYPE,
			self::label( $scan ),
			array(
				'event'   => $event,
				'scan_id' => $scan_id,
			),
			self::message( $scan, $event ),
			null
		);
	}

	/**
	 * "Full scan" or "Partial scan: Links, CSS".
	 *
	 * @param array<string,mixed> $scan Scan row.
	 */
	public static function label( array $scan ): string {
		$requested = (array) ( $scan['progress']['requested'] ?? array() );
		if ( 'partial' !== $scan['type'] || array() === $requested ) {
			return 'scheduled' === $scan['type'] ? __( 'Scheduled scan', 'strata-site-audit' ) : __( 'Full scan', 'strata-site-audit' );
		}
		$catalog = ModuleCatalog::all();
		$names   = array_map(
			static function ( $id ) use ( $catalog ) {
				return $catalog[ $id ]['label'] ?? $id;
			},
			$requested
		);
		/* translators: %s: names of audit areas. */
		return sprintf( __( 'Partial scan: %s', 'strata-site-audit' ), implode( ', ', $names ) );
	}

	/**
	 * The sentence shown for the event.
	 *
	 * @param array<string,mixed> $scan  Scan row.
	 * @param string              $event Event.
	 */
	private static function message( array $scan, string $event ): string {
		switch ( $event ) {
			case 'started':
				return __( 'Started', 'strata-site-audit' );
			case 'paused':
				return __( 'Paused', 'strata-site-audit' );
			case 'resumed':
				return __( 'Resumed', 'strata-site-audit' );
			case 'cancelled':
				return __( 'Cancelled', 'strata-site-audit' );
			case 'failed':
				return '' !== (string) ( $scan['error'] ?? '' )
					/* translators: %s: error message. */
					? sprintf( __( 'Failed: %s', 'strata-site-audit' ), (string) $scan['error'] )
					: __( 'Failed', 'strata-site-audit' );
			default:
				$seconds = array_sum( array_map( 'intval', (array) ( $scan['progress']['durations'] ?? array() ) ) );
				if ( $seconds >= 60 ) {
					/* translators: %d: minutes. */
					return sprintf( _n( 'Finished in %d minute', 'Finished in %d minutes', (int) round( $seconds / 60 ), 'strata-site-audit' ), (int) round( $seconds / 60 ) );
				}
				return __( 'Finished in under a minute', 'strata-site-audit' );
		}
	}
}
