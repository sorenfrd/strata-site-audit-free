<?php
/**
 * Re-queues a scan that went quiet.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Container;

/**
 * Background batches chain through Action Scheduler's async runner; when that chain drops (a lost loopback
 * request, a host that only runs cron with traffic) nothing restarts it. While a scan is open this watchdog
 * runs on every request and on a one-minute cron event: a running scan with no batch queued, no batch holding
 * its lock and no progress for QUIET_SECONDS is queued again. A pause disarms it and a resume arms it again.
 */
final class Watchdog {
	const HOOK          = 'strata_watchdog';
	const OPTION        = 'strata_scan_open';
	const SCHEDULE      = 'strata_minute';
	const QUIET_SECONDS = 60;
	/** Transient set while a revive is fresh, so a quiet scan is not revived on every request. */
	const REVIVED = 'strata_revived';
	/** Seconds between revives of a quiet scan. */
	const REVIVE_EVERY = 30;

	/**
	 * Hooks: the cheap per-request check, the cron event, and the option that says a scan is open.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		// The event exists only while a scan is open and is cleared when it ends, so the short interval never
		// runs on an idle site.
		// phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				$schedules[ self::SCHEDULE ] = array(
					'interval' => 60,
					'display'  => __( 'Every minute while a Strata scan runs', 'strata-site-audit' ),
				);
				return $schedules;
			}
		);
		// phpcs:enable WordPress.WP.CronInterval.CronSchedulesInterval
		$arm = static function ( $scan_id ) {
			update_option( self::OPTION, (int) $scan_id, true );
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
			}
		};
		add_action( 'strata_scan_started', $arm );
		add_action( 'strata_scan_resumed', $arm );
		// Only the scan being watched clears the watchdog: strata_scan_cancelled fires a second time when a
		// running batch notices the cancel, possibly after a newer scan has started.
		$disarm = static function ( $scan_id ) {
			if ( (int) get_option( self::OPTION, 0 ) === (int) $scan_id ) {
				delete_option( self::OPTION );
				wp_clear_scheduled_hook( self::HOOK );
			}
		};
		foreach ( array( 'strata_scan_done', 'strata_scan_cancelled', 'strata_scan_failed', 'strata_scan_paused' ) as $hook ) {
			add_action( $hook, $disarm );
		}
		$check = static function () use ( $c ) {
			self::check( $c );
		};
		add_action( self::HOOK, $check );
		add_action( 'init', $check, 100 );
	}

	/**
	 * Queues a batch for the open scan when it has gone quiet. Returns whether it did.
	 *
	 * Costs one autoloaded option read when no scan is open. Skips the crawl's own requests (Strata-Audit user agent).
	 *
	 * @param Container $c Container.
	 */
	public static function check( Container $c ): bool {
		// The crawl's own requests run while a batch holds the scan, so the check could never act on them.
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( 0 === strpos( $agent, 'Strata-Audit/' ) ) {
			return false;
		}
		$scan_id = (int) get_option( self::OPTION, 0 );
		if ( $scan_id <= 0 ) {
			return false;
		}
		$scan = $c->get( 'scans' )->get( $scan_id );
		if ( ! $scan || ! in_array( $scan['status'], array( 'queued', 'running' ), true ) ) {
			// Finished, paused or gone (pruned): nothing to watch until the next start or resume.
			delete_option( self::OPTION );
			wp_clear_scheduled_hook( self::HOOK );
			return false;
		}
		$at = (int) ( $scan['progress']['progress_at'] ?? 0 );
		if ( $at > 0 && ( time() - $at ) < self::QUIET_SECONDS ) {
			return false;
		}
		if ( $c->get( 'runner' )->is_locked( $scan_id ) ) {
			// A batch holds the scan, so it is still working (a dead one's lock expires on its own).
			return false;
		}
		// A queued batch that nothing runs, or one the host killed mid-way, looks the same from here: no
		// progress and no lock. revive() clears what blocks the runner, queues a batch if none is waiting and
		// kicks. Once per REVIVE_EVERY seconds: this runs on every request while the scan is quiet.
		if ( get_transient( self::REVIVED ) ) {
			return false;
		}
		set_transient( self::REVIVED, $scan_id, self::REVIVE_EVERY );
		/** @var JobQueue $jobs */
		$jobs = $c->get( 'jobs' );
		$jobs->revive( $scan_id, ScanRunner::LOCK_TTL );
		return true;
	}
}
