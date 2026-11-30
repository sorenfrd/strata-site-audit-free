<?php
/**
 * Action Scheduler wrapper.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules scan batches in the background.
 */
class JobQueue {
	const HOOK  = 'strata_run_batch';
	const GROUP = 'strata';

	/**
	 * Schedules the next batch for a scan.
	 *
	 * @param int $scan_id Scan.
	 */
	public function schedule( int $scan_id ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		// Only a pending action counts: this runs from inside the current
		// (in-progress) action, which must not block the next batch.
		if ( $this->has_pending( $scan_id ) ) {
			return;
		}
		as_enqueue_async_action( self::HOOK, array( $scan_id ), self::GROUP );
		$this->kick();
		// Action Scheduler refuses to dispatch its async runner while a runner holds a claim on the queue, so a
		// batch run by WP-Cron (or by the async runner itself) cannot wake the next one from inside the batch.
		// Repeating the kick at shutdown, after the claim is released, hands the chain back to async instead of
		// leaving every later batch to cron, which fires once a minute at best and only with traffic.
		if ( ! has_action( 'shutdown', array( $this, 'kick' ) ) ) {
			add_action( 'shutdown', array( $this, 'kick' ), 20 );
		}
	}

	/**
	 * Gets a scan whose chain broke going again: a batch the host killed stays in-progress with its claim on
	 * the queue, Action Scheduler refuses to dispatch its async runner while any claim is held, and its own
	 * cleanup only runs inside a queue run, which on a host without reliable WP-Cron may never come. This does
	 * that cleanup for Strata's own actions (an in-progress batch older than $dead_after seconds is marked
	 * failed, a pending one with a stale claim is released), queues a batch if none is waiting, and kicks the
	 * runner even when one was: a queued batch that nothing runs is the other way a chain stops.
	 *
	 * @param int $scan_id    Scan.
	 * @param int $dead_after Seconds after which an in-progress batch is taken for dead; longer than any batch.
	 */
	public function revive( int $scan_id, int $dead_after ): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( \ActionScheduler::class ) ) {
			return;
		}
		$store  = \ActionScheduler::store();
		$cutoff = as_get_datetime_object( max( 0, $dead_after ) . ' seconds ago' );
		$dead   = $store->query_actions(
			array(
				'hook'             => self::HOOK,
				'status'           => \ActionScheduler_Store::STATUS_RUNNING,
				'modified'         => $cutoff,
				'modified_compare' => '<=',
				'per_page'         => 20,
				'orderby'          => 'none',
			)
		);
		foreach ( $dead as $action_id ) {
			$store->mark_failure( (int) $action_id );
		}
		$stale = $store->query_actions(
			array(
				'hook'             => self::HOOK,
				'status'           => \ActionScheduler_Store::STATUS_PENDING,
				'modified'         => $cutoff,
				'modified_compare' => '<=',
				'claimed'          => true,
				'per_page'         => 20,
				'orderby'          => 'none',
			)
		);
		foreach ( $stale as $action_id ) {
			$store->unclaim_action( (int) $action_id );
		}
		$this->schedule( $scan_id );
		$this->kick();
	}

	/**
	 * Schedules the next batch after a delay (used when the scan is locked by another process).
	 *
	 * @param int $scan_id Scan.
	 * @param int $seconds Delay.
	 */
	public function schedule_later( int $scan_id, int $seconds ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || $this->has_pending( $scan_id ) ) {
			return;
		}
		as_schedule_single_action( time() + max( 1, $seconds ), self::HOOK, array( $scan_id ), self::GROUP );
	}

	/**
	 * Asks Action Scheduler to start its async runner now, so a scan started
	 * from the REST API progresses without WP-Cron or an admin page load.
	 */
	public function kick(): void {
		if ( ! class_exists( \ActionScheduler_AsyncRequest_QueueRunner::class ) || ! class_exists( \ActionScheduler::class ) ) {
			return;
		}
		/**
		 * Filters whether Strata wakes the Action Scheduler async runner after queueing a batch.
		 * Off under WP-CLI: the command runs the scan itself, and a web request started at the
		 * same time would work on the same scan (and, on a single-threaded dev server, deadlock).
		 *
		 * @param bool $dispatch Default true outside WP-CLI.
		 */
		if ( ! apply_filters( 'strata_dispatch_async_runner', ! ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}
		( new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler::store() ) )->maybe_dispatch();
	}

	/**
	 * Whether a batch for this scan is pending or running.
	 *
	 * @param int $scan_id Scan.
	 */
	public function has_active( int $scan_id ): bool {
		return array() !== $this->ids( $scan_id, array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ) );
	}

	/**
	 * Whether a batch for this scan is waiting to run.
	 *
	 * @param int $scan_id Scan.
	 */
	public function has_pending( int $scan_id ): bool {
		return array() !== $this->ids( $scan_id, \ActionScheduler_Store::STATUS_PENDING );
	}

	/**
	 * Action ids for this scan in the given status(es).
	 *
	 * @param int             $scan_id Scan.
	 * @param string|string[] $status  Status or statuses.
	 * @return int[]
	 */
	private function ids( int $scan_id, $status ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}
		return (array) as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $scan_id ),
				'group'    => self::GROUP,
				'status'   => $status,
				'per_page' => 1,
			),
			'ids'
		);
	}

	/**
	 * Removes pending batches for a scan.
	 *
	 * @param int $scan_id Scan.
	 */
	public function cancel( int $scan_id ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $scan_id ), self::GROUP );
		}
	}
}
