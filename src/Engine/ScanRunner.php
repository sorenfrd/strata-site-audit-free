<?php
/**
 * Runs scans in budgeted batches.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\BatchScanner;
use Strata\Contracts\ResumableDiscover;
use Strata\Contracts\ResumableFinalize;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;
use Strata\Repository\QueueRepository;
use Strata\Repository\ScanRepository;

/**
 * Drives scanners through discover, process and finalize, one budgeted batch at a time.
 */
class ScanRunner {
	const ORDER         = array( 'code-inventory', 'builder-inventory', 'shortcodes', 'addon-usage', 'media', 'links', 'external-links', 'pages', 'css-analysis', 'dead-selectors', 'conflicts' );
	const MAX_ATTEMPTS  = 3;
	const STALL_SECONDS = 600;
	/** Seconds after which a batch or start lock is considered abandoned: twice RESUME_DEAD_SECONDS, so a live batch keeps its lock. */
	const LOCK_TTL = 300;
	/**
	 * Seconds after which Resume takes a batch that is still marked in-progress for dead. A crawl batch runs
	 * batch_seconds (60 at most) plus the round in flight when that runs out (crawl timeout, 60 at most). Only
	 * the first batch of a request that has finished nothing may go further, to finish one URL it already
	 * started: a few more requests at the crawl timeout in the rare case of a redirect chain on a host that slow.
	 * Sitemaps are read as queue items inside the same limit, and the one-item retry after a batch throws stops at
	 * the budget (its first item always runs when nothing else finished), so every network step and every batch of
	 * items is bounded. Resumable discover and finalize steps stop at the deadline; a discover or finalize that
	 * cannot stop part way starts only while half the budget is left (or as a batch's first work).
	 * Below LOCK_TTL because the user is asking.
	 */
	const RESUME_DEAD_SECONDS = 150;
	/** Seconds before a batch that found the scan locked tries again. */
	const LOCK_RETRY_SECONDS = 30;
	/** Consecutive batches that did no work before the scan is failed. */
	const MAX_IDLE_BATCHES = 2;
	const INFLIGHT         = 'strata_inflight';
	/** WP-Cron event that prunes old scans after a scan finishes, outside the batch. */
	const PRUNE_HOOK = 'strata_prune';
	/** Option holding how many scans the pending prune keeps; set when a scan finishes, cleared by the prune. */
	const PRUNE_OPTION = 'strata_prune_due';

	/**
	 * Option: the newest scan that closed while the site had Pro. Scans up to it are the history made with
	 * Pro: they stay when the licence ends, and Free's limit counts only the scans made since.
	 */
	const PRO_HISTORY = 'strata_pro_history_to';
	/**
	 * Why a module's results in a scan are incomplete, as kept in progress['incomplete'] (module id => reason):
	 * a queue item was dropped after MAX_ATTEMPTS, a discover or finalize step failed or was given up, or the
	 * module was no longer registered. REQUIRES is followed by the id of an incomplete module this one reads
	 * from. See mark_incomplete().
	 */
	const DROPPED_ITEM = 'item';
	const FAILED_STEP  = 'step';
	const MISSING      = 'missing';
	const REQUIRES     = 'requires:';

	/** @var ScanRepository */
	private $scans;
	/** @var QueueRepository */
	private $queue;
	/** @var JobQueue */
	private $jobs;
	/** @var ModuleRegistry */
	private $modules;
	/** @var callable */
	private $context_factory;
	/** @var callable */
	private $budget_factory;

	/**
	 * @param ScanRepository  $scans           Scans.
	 * @param QueueRepository $queue           Queue.
	 * @param JobQueue        $jobs            Background jobs.
	 * @param ModuleRegistry  $modules         Scanners.
	 * @param callable        $context_factory fn( int $scan_id ): ScanContext.
	 * @param callable        $budget_factory  fn(): Budget.
	 */
	public function __construct( ScanRepository $scans, QueueRepository $queue, JobQueue $jobs, ModuleRegistry $modules, callable $context_factory, callable $budget_factory ) {
		$this->scans           = $scans;
		$this->queue           = $queue;
		$this->jobs            = $jobs;
		$this->modules         = $modules;
		$this->context_factory = $context_factory;
		$this->budget_factory  = $budget_factory;
	}

	/**
	 * Registered module ids in run order.
	 *
	 * @return string[]
	 */
	public function module_ids(): array {
		return $this->modules->ids();
	}

	/**
	 * Starts a scan and schedules its first batch.
	 *
	 * @param string[] $modules Module ids; empty means all.
	 * @param string   $type    Scan type; empty means 'full' or 'partial' from $modules.
	 * @param string   $origin  Who started it: admin (the Strata screen), cli, or empty.
	 * @throws \InvalidArgumentException On unknown modules.
	 * @throws \RuntimeException When a scan is already open.
	 */
	public function start( array $modules = array(), string $type = '', string $origin = '' ): int {
		$requested = array_values( array_unique( array_map( 'strval', $modules ) ) );
		$modules   = $this->expand( $requested );
		if ( ! $this->lock( 'strata_scan_start' ) ) {
			throw new \RuntimeException( 'A scan is already in progress' );
		}
		try {
			if ( null !== $this->scans->current() ) {
				throw new \RuntimeException( 'A scan is already in progress' );
			}
			// The fallback for a prune WP-Cron never ran (cron off and no traffic since the last scan).
			$this->prune_due();
			$id = $this->create( $modules, $type, $requested, $origin );
		} finally {
			$this->unlock( 'strata_scan_start' );
		}
		$this->jobs->schedule( $id );
		/**
		 * Fires when a scan has been created and queued.
		 *
		 * @param int $scan_id Scan.
		 */
		do_action( 'strata_scan_started', $id );
		return $id;
	}

	/**
	 * The modules a partial scan runs: the ones asked for plus everything they require and their registered
	 * companions (see ModuleCatalog::COMPANIONS), in run order.
	 * An empty list means every module and stays empty.
	 *
	 * @param string[] $modules Module ids.
	 * @throws \InvalidArgumentException On an unknown module.
	 * @return string[]
	 */
	public function expand( array $modules ): array {
		$wanted = array();
		$stack  = array_values( $modules );
		while ( array() !== $stack ) {
			$id = (string) array_pop( $stack );
			if ( ! $this->modules->has( $id ) ) {
				throw new \InvalidArgumentException( 'Unknown module.' );
			}
			if ( isset( $wanted[ $id ] ) ) {
				continue;
			}
			$wanted[ $id ] = true;
			foreach ( $this->modules->get( $id )->requires() as $dep ) {
				$stack[] = (string) $dep;
			}
			foreach ( ModuleCatalog::companions( $id ) as $companion ) {
				if ( $this->modules->has( $companion ) ) {
					$stack[] = $companion;
				}
			}
		}
		if ( array() === $wanted ) {
			return array();
		}
		return array_values(
			array_filter(
				$this->modules->ids(),
				static function ( $id ) use ( $wanted ) {
					return isset( $wanted[ $id ] );
				}
			)
		);
	}

	/**
	 * Inserts the scan row and its initial progress.
	 *
	 * @param string[] $modules   Modules to run, already expanded.
	 * @param string   $type      Scan type.
	 * @param string[] $requested Modules the caller asked for.
	 * @param string   $origin    Who started it, stored in progress.
	 */
	private function create( array $modules, string $type, array $requested = array(), string $origin = '' ): int {
		$ordered = array_values(
			array_filter(
				$this->modules->ids(),
				static function ( $id ) use ( $modules ) {
					return empty( $modules ) || in_array( $id, $modules, true );
				}
			)
		);
		if ( '' === $type ) {
			$type = empty( $modules ) ? 'full' : 'partial';
		}
		$id = $this->scans->create( $type, $ordered );
		$this->scans->set_progress(
			$id,
			array(
				'current'     => $ordered[0] ?? null,
				'phase'       => 'discover',
				'done'        => array(),
				'requested'   => $requested,
				'origin'      => $origin,
				'counts'      => new \stdClass(),
				'totals'      => new \stdClass(),
				'started'     => new \stdClass(),
				'durations'   => new \stdClass(),
				'sources'     => new \stdClass(),
				'incomplete'  => new \stdClass(),
				'progress_at' => time(),
			)
		);
		return $id;
	}

	/**
	 * Asks for old scans to be pruned now that a scan has closed: finished, failed or cancelled. A scan that
	 * did not finish asks too, or a site whose scans all fail or are cancelled would keep every one of them
	 * and their rows until a scan finishes. Asking twice for one scan (the cancelled hook fires again when a
	 * running batch stops) still queues one event.
	 *
	 * @param int              $scan_id Scan that closed.
	 * @param ScanContext|null $ctx     Its context when the caller has one.
	 */
	private function prune_after( int $scan_id, ?ScanContext $ctx = null ): void {
		$ctx  = null === $ctx ? ( $this->context_factory )( $scan_id ) : $ctx;
		$keep = $ctx->features()->keep_scans( (int) $ctx->settings()->get( 'keep_scans' ) );
		if ( $ctx->features()->is_pro() ) {
			// With Pro every scan is one history, pruned to the number it is set to keep.
			update_option( self::PRO_HISTORY, max( $scan_id, (int) get_option( self::PRO_HISTORY, 0 ) ), false );
			$this->schedule_prune( $keep );
			return;
		}
		// Without it, the scans made with Pro are left as they are.
		$this->schedule_prune( $keep, (int) get_option( self::PRO_HISTORY, 0 ) );
	}

	/**
	 * Asks for old scans to be pruned, keeping $keep: records the number and queues the WP-Cron event. The
	 * record is "keep" or "keep:above"; a version that reads it as a number still reads the first.
	 *
	 * @param int $keep  Finished scans to keep.
	 * @param int $above The scans up to this id are left alone, 0 for none.
	 */
	private function schedule_prune( int $keep, int $above = 0 ): void {
		update_option( self::PRUNE_OPTION, max( 1, $keep ) . ( $above > 0 ? ':' . $above : '' ), false );
		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_single_event( time(), self::PRUNE_HOOK );
		}
	}

	/**
	 * Runs the prune a finished scan asked for, if it has not run yet. The WP-Cron callback, and called
	 * again when a scan starts.
	 */
	public function prune_due(): void {
		$due  = explode( ':', (string) get_option( self::PRUNE_OPTION, '0' ) );
		$keep = (int) $due[0];
		if ( $keep <= 0 ) {
			return;
		}
		delete_option( self::PRUNE_OPTION );
		$this->scans->prune( $keep, (int) ( $due[1] ?? 0 ) );
	}

	/**
	 * Takes a named lock. Returns false when another process holds a fresh one.
	 *
	 * Uses INSERT IGNORE on the options table (as WordPress core does for
	 * upgrade locks) so two processes can never both succeed.
	 *
	 * @param string $name Option name.
	 */
	private function lock( string $name ): bool {
		global $wpdb;
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$token = (string) time();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $token ) );
			if ( $added ) {
				$this->tokens[ $name ] = $token;
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( (int) $held > 0 && ( time() - (int) $held ) <= self::LOCK_TTL ) {
				return false;
			}
			// Stale (its owner died): remove exactly that value, so two takers cannot both win, and try once more.
			$this->unlock( $name, $held );
		}
		return false;
	}

	/** @var array<string,string> Lock values this instance wrote, by option name. */
	private $tokens = array();

	/**
	 * Releases a named lock, but only if it still holds the value this process wrote
	 * (or the value given), so a slow process never releases a lock someone else took over.
	 *
	 * @param string      $name  Option name.
	 * @param string|null $token Value to release; defaults to the one lock() wrote.
	 */
	private function unlock( string $name, ?string $token = null ): void {
		global $wpdb;
		$token = $token ?? ( $this->tokens[ $name ] ?? '' );
		unset( $this->tokens[ $name ] );
		if ( '' === $token ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Whether another process holds this scan's lock right now (fresh, not stale).
	 *
	 * @param int $scan_id Scan.
	 */
	public function is_locked( int $scan_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'strata_scan_lock_' . $scan_id ) );
		return $held > 0 && ( time() - $held ) <= self::LOCK_TTL;
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param int|string $scan_id Scan.
	 */
	public function handle_job( $scan_id ): void {
		$this->locked_out = false;
		if ( $this->run_batch( (int) $scan_id ) ) {
			if ( $this->locked_out() ) {
				// Another process holds the scan (or a dead one left its lock for up to LOCK_TTL).
				// Retrying at once would spin through Action Scheduler as fast as it can.
				$this->jobs->schedule_later( (int) $scan_id, self::LOCK_RETRY_SECONDS );
				return;
			}
			$this->jobs->schedule( (int) $scan_id );
		}
	}

	/** @var bool Set by run_batch() when it found the scan locked by someone else. */
	private $locked_out = false;

	/**
	 * Whether the last run_batch() call found the scan locked by another process.
	 */
	private function locked_out(): bool {
		return $this->locked_out;
	}

	/**
	 * Runs work until the budget is spent. Returns true when more work remains.
	 *
	 * @param int $scan_id Scan.
	 */
	public function run_batch( int $scan_id ): bool {
		$scan = $this->scans->get( $scan_id );
		if ( ! $scan || ! in_array( $scan['status'], array( 'queued', 'running' ), true ) ) {
			return false;
		}
		$lock = 'strata_scan_lock_' . $scan_id;
		if ( ! $this->lock( $lock ) ) {
			// Another process is working on this scan; let it finish and try later.
			$this->locked_out = true;
			return true;
		}
		try {
			return $this->run_locked_batch( $scan, $scan_id );
		} finally {
			$this->unlock( $lock );
		}
	}

	/**
	 * The body of run_batch(), with the scan lock held.
	 *
	 * @param array<string,mixed> $scan    Scan row.
	 * @param int                 $scan_id Scan id.
	 */
	private function run_locked_batch( array $scan, int $scan_id ): bool {
		if ( 'queued' === $scan['status'] && ! $this->scans->transition( $scan_id, 'running', array( 'queued' ) ) ) {
			// Cancelled or paused before this batch could start it.
			return false;
		}
		$progress = $this->normalize_progress( $scan['progress'], $scan['modules'] );
		$ctx      = ( $this->context_factory )( $scan_id );
		foreach ( (array) $progress['sources'] as $source => $status ) {
			// Statuses recorded by earlier batches, so a finalize resumed in a later request sees them.
			$ctx->set_source_status( (string) $source, (string) $status );
		}
		$ctx->set_incomplete( $progress['incomplete'] );
		/** @var Budget $budget */
		$budget = ( $this->budget_factory )();
		$start  = $this->position( $progress, $scan_id );

		$out_time  = false; // A batch scanner left items for the next batch.
		$finished  = false; // This request has finished at least one item.
		$attempted = false; // An item failed an attempt in this request: work, though nothing finished.
		$checked   = null;  // The module last checked against the modules it reads from.

		$this->recover_inflight( $scan_id, $ctx, $progress );

		while ( true ) {
			$current = $progress['current'];
			if ( null === $current ) {
				$this->save( $scan_id, $progress, $ctx );
				// What the scan holds is put on record before it is marked done: no batch runs for a done scan,
				// so a request the host stops between the two lines could never write it afterwards, and readers
				// would guess (and count an area the scan could not finish as read). Only a finished scan's
				// record is read, and it is written again below once the scan has its finishing time.
				$this->scans->record_sources( $scan_id, $this->modules->ids(), $this->held_back( $progress ) );
				$finished = $this->scans->finish( $scan_id );
				if ( null === $finished ) {
					// The database refused the update; the next batch tries again.
					return true;
				}
				if ( ! $finished ) {
					// Closed elsewhere while the last module was finishing. Keep that status.
					$now = $this->scans->get( $scan_id );
					if ( $now && 'cancelled' === $now['status'] ) {
						/** This action is documented in src/Engine/ScanRunner.php */
						do_action( 'strata_scan_cancelled', $scan_id );
					}
					return false;
				}
				$this->scans->record_sources( $scan_id, $this->modules->ids(), $this->held_back( $progress ) );
				do_action( 'strata_scan_done', $scan_id );
				// Deleting old scans can take long on a big site: WP-Cron does it, never this batch.
				$this->prune_after( $scan_id, $ctx );
				return false;
			}
			if ( $out_time || $budget->spent() ) {
				$moved                    = $attempted || $this->progressed( $start, $this->position( $progress, $scan_id ) );
				$progress['idle_batches'] = $moved ? 0 : (int) $progress['idle_batches'] + 1;
				$this->save( $scan_id, $progress, $ctx );
				if ( $progress['idle_batches'] >= self::MAX_IDLE_BATCHES ) {
					return ! $this->fail_scan( $scan_id, $ctx, $current, __( 'The scan could not make progress. Raise the PHP memory limit or lower the limits in Settings, then run it again.', 'strata-site-audit' ) );
				}
				return true;
			}
			if ( ! $this->still_running( $scan_id ) ) {
				$this->save( $scan_id, $progress, $ctx );
				$now = $this->scans->get( $scan_id );
				if ( $now && 'cancelled' === $now['status'] ) {
					/** This action is documented in src/Engine/ScanRunner.php */
					do_action( 'strata_scan_cancelled', $scan_id );
				}
				return false;
			}
			if ( ! $this->modules->has( $current ) ) {
				// Registered when the scan started, gone now (a Pro license lapsed, a plugin folder removed).
				$ctx->report(
					new Finding(
						$current,
						'scan-error',
						'info',
						__( 'Part of the scan could not finish', 'strata-site-audit' ),
						array(
							'key'     => $current . ':missing',
							'stage'   => 'module',
							'message' => __( 'This part of the scan is no longer available on this site and was skipped.', 'strata-site-audit' ),
						)
					)
				);
				$progress['done'][]      = $current;
				$progress['skipped'][]   = $current;
				$progress['current']     = $this->next_module( $current, $scan['modules'] );
				$progress['phase']       = 'discover';
				$progress['progress_at'] = time();
				$this->mark_incomplete( $progress, $ctx, $current, self::MISSING );
				$this->save( $scan_id, $progress, $ctx );
				continue;
			}
			$scanner = $this->modules->get( $current );
			if ( $checked !== $current ) {
				// Once per module in a request, not per item: the modules it reads from ran before it.
				$checked = $current;
				$this->inherit_incomplete( $scan_id, $progress, $ctx, $current );
			}

			if ( 'discover' === $progress['phase'] ) {
				if ( $scanner instanceof ResumableDiscover ) {
					$cursor = (int) ( $progress['discover_cursor'][ $current ] ?? 0 );
					$next   = null;
					if ( $this->begin_step( $scan_id, $progress, $ctx, 'discover', $cursor ) ) {
						try {
							// Real time, like process_batch(), so the scanner can compare it with microtime().
							$ctx->set_deadline( microtime( true ) + $budget->remaining() );
							$ctx->set_must_progress( ! $finished );
							$step  = $scanner->discover_step( $ctx, $cursor );
							$items = array();
							foreach ( (array) ( $step['items'] ?? array() ) as $payload ) {
								$items[] = (array) $payload;
							}
							$this->queue->push_many( $scan_id, $current, $items );
							$next = isset( $step['cursor'] ) ? (int) $step['cursor'] : null;
						} catch ( \Throwable $e ) {
							$this->report_error( $ctx, $current, 'discover', $e );
							$this->keep_earlier_results( $progress, $ctx, $current );
							$next = null;
						}
						$ctx->set_deadline( null );
					}
					$progress['step'] = null;
					if ( null !== $next ) {
						// Out of time: keep the cursor so the next batch, or a retry of a killed one, resumes here.
						$finished                                = $finished || $next !== $cursor;
						$progress['discover_cursor'][ $current ] = $next;
						$progress['progress_at']                 = time();
						$out_time                                = true;
						$this->save( $scan_id, $progress, $ctx );
						continue;
					}
					unset( $progress['discover_cursor'][ $current ] );
				} else {
					if ( ! $this->may_start( $budget, $start, $progress, $scan_id, $attempted ) ) {
						// A discover cannot stop part way: leave it to a batch with time for it.
						$out_time = true;
						continue;
					}
					$buffer = array();
					if ( $this->begin_step( $scan_id, $progress, $ctx, 'discover' ) ) {
						if ( (int) $progress['step']['attempts'] > 1 ) {
							// The batch that died inside this discover may have queued part of its items.
							$this->queue->clear( $scan_id, $current );
						}
						try {
							foreach ( $scanner->discover( $ctx ) as $payload ) {
								$buffer[] = (array) $payload;
								if ( count( $buffer ) >= QueueRepository::INSERT_ROWS ) {
									$this->queue->push_many( $scan_id, $current, $buffer );
									$buffer = array();
								}
							}
						} catch ( \Throwable $e ) {
							$this->report_error( $ctx, $current, 'discover', $e );
							$this->keep_earlier_results( $progress, $ctx, $current );
						}
					}
					$progress['step'] = null;
					// Items found before a failure are queued, as they were when each was pushed on its own.
					$this->queue->push_many( $scan_id, $current, $buffer );
				}
				$progress['totals'][ $current ]  = $this->queue->count( $scan_id, $current );
				$progress['started'][ $current ] = time(); // The rate clock: processing starts now.
				$progress['phase']               = 'process';
				$progress['progress_at']         = time();
				$this->save( $scan_id, $progress, $ctx );
				continue;
			}

			if ( $scanner instanceof BatchScanner ) {
				$items = $this->untried_or_one( $this->queue->next_many( $scan_id, $current, max( 1, $scanner->batch_size( $ctx ) ) ) );
			} else {
				$item  = $this->queue->next( $scan_id, $current );
				$items = null === $item ? array() : array( $item );
			}
			if ( array() !== $items ) {
				$this->mark_inflight( $scan_id, $items );
				$forced = ! $finished; // The first item retried one by one must run if nothing has finished yet.
				try {
					$left = array();
					if ( $scanner instanceof BatchScanner ) {
						// Real time, whatever clock the budget uses, so probes can compare it with microtime().
						$ctx->set_deadline( microtime( true ) + $budget->remaining() );
						$ctx->set_must_progress( ! $finished );
						$left = array_map( 'intval', $scanner->process_batch( $items, $ctx ) );
						$ctx->set_deadline( null );
					} else {
						$scanner->process( $items[0], $ctx );
					}
					$done = 0;
					foreach ( $items as $item ) {
						if ( in_array( $item->id, $left, true ) ) {
							continue; // Stays queued for the next batch, with no attempt counted.
						}
						$this->queue->delete( $item->id );
						++$done;
					}
					$out_time                       = array() !== $left;
					$finished                       = $finished || $done > 0;
					$progress['counts'][ $current ] = (int) ( $progress['counts'][ $current ] ?? 0 ) + $done;
				} catch ( \Throwable $e ) {
					$ctx->set_deadline( null );
					if ( count( $items ) > 1 ) {
						// Retry one at a time, so one bad item does not cost its healthy neighbours an attempt.
						// Past the budget the rest stay queued with their attempts unchanged; the first retry
						// still runs when this request has finished nothing, so the batch moves forward.
						$retried = 0;
						foreach ( $items as $item ) {
							if ( $budget->spent() && ( $retried > 0 || ! $forced ) ) {
								break;
							}
							++$retried;
							$this->mark_inflight( $scan_id, array( $item ) );
							try {
								$scanner->process( $item, $ctx );
								$this->queue->delete( $item->id );
								$progress['counts'][ $current ] = (int) ( $progress['counts'][ $current ] ?? 0 ) + 1;
								$finished                       = true;
							} catch ( \Throwable $single ) {
								$this->fail_item( $item->id, $item->payload, $current, $ctx, $single->getMessage(), $progress );
								$attempted = true;
							}
						}
					} else {
						$this->fail_item( $items[0]->id, $items[0]->payload, $current, $ctx, $e->getMessage(), $progress );
						$attempted = true;
					}
				}
				delete_option( self::INFLIGHT );
				$progress['progress_at'] = time();
				continue;
			}

			if ( $scanner instanceof ResumableFinalize ) {
				$cursor = (int) ( $progress['finalize_cursor'][ $current ] ?? 0 );
				$next   = null;
				if ( $this->begin_step( $scan_id, $progress, $ctx, 'finalize', $cursor ) ) {
					try {
						// Real time, like process_batch(), so the scanner can compare it with microtime().
						$ctx->set_deadline( microtime( true ) + $budget->remaining() );
						$ctx->set_must_progress( ! $finished );
						$next = $scanner->finalize_step( $ctx, $cursor );
					} catch ( \Throwable $e ) {
						$this->report_error( $ctx, $current, 'finalize', $e );
						$this->keep_earlier_results( $progress, $ctx, $current );
						$next = null;
					}
					$ctx->set_deadline( null );
				}
				$progress['step'] = null;
				if ( null !== $next ) {
					// Out of time: keep the cursor so the next batch, or a retry of a killed one, resumes here.
					$finished                                = $finished || $next !== $cursor;
					$progress['finalize_cursor'][ $current ] = $next;
					$progress['progress_at']                 = time();
					$out_time                                = true;
					$this->save( $scan_id, $progress, $ctx );
					continue;
				}
				unset( $progress['finalize_cursor'][ $current ] );
			} else {
				if ( ! $this->may_start( $budget, $start, $progress, $scan_id, $attempted ) ) {
					// A finalize that cannot stop part way: leave it to a batch with time for it.
					$out_time = true;
					continue;
				}
				if ( $this->begin_step( $scan_id, $progress, $ctx, 'finalize' ) ) {
					try {
						// This finalize cannot stop part way, but a scanner may use the time left for slow
						// work it can skip (the builder live check); the start rule above left half the budget.
						$ctx->set_deadline( microtime( true ) + $budget->remaining() );
						$scanner->finalize( $ctx );
					} catch ( \Throwable $e ) {
						$this->report_error( $ctx, $current, 'finalize', $e );
						$this->keep_earlier_results( $progress, $ctx, $current );
					}
					$ctx->set_deadline( null );
				}
				$progress['step'] = null;
			}
			$progress['durations'][ $current ] = max( 0, time() - (int) ( $progress['started'][ $current ] ?? time() ) );
			$progress['done'][]                = $current;
			$progress['current']               = $this->next_module( $current, $scan['modules'] );
			$progress['phase']                 = 'discover';
			$progress['progress_at']           = time();
			$this->save( $scan_id, $progress, $ctx );
		}
	}

	/**
	 * Runs every batch inline (CLI).
	 *
	 * @param int $scan_id Scan.
	 */
	public function run_to_completion( int $scan_id ): void {
		$scan = $this->scans->get( $scan_id );
		if ( $scan && 'paused' === $scan['status'] ) {
			return;
		}
		// This process drives the scan; a background batch would run alongside it.
		$this->jobs->cancel( $scan_id );
		do {
			$this->locked_out = false;
			$more             = $this->run_batch( $scan_id );
			if ( $more && $this->locked_out() ) {
				sleep( 2 ); // A web request is mid-batch on this scan; do not hammer the database.
			}
			// A long-lived process keeps every post it touched in the object cache.
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			} else {
				wp_cache_flush();
			}
		} while ( $more );
	}

	/**
	 * Pauses an open scan. Returns false when the scan has already finished.
	 *
	 * @param int $scan_id Scan.
	 */
	public function pause( int $scan_id ): bool {
		if ( ! $this->scans->transition( $scan_id, 'paused', ScanRepository::OPEN_STATUSES ) ) {
			return false;
		}
		$this->jobs->cancel( $scan_id );
		$this->shift_clock( $scan_id, 'pause' );
		/** Fires when a scan is paused. @param int $scan_id Scan. */
		do_action( 'strata_scan_paused', $scan_id );
		return true;
	}

	/**
	 * Resumes a paused or stalled scan. Returns false when the scan has already finished.
	 *
	 * @param int $scan_id Scan.
	 */
	public function resume( int $scan_id ): bool {
		if ( ! $this->scans->transition( $scan_id, 'running', ScanRepository::OPEN_STATUSES ) ) {
			return false;
		}
		$this->shift_clock( $scan_id, 'resume' );
		$this->jobs->revive( $scan_id, self::RESUME_DEAD_SECONDS );
		/** Fires when a paused or stalled scan is resumed. @param int $scan_id Scan. */
		do_action( 'strata_scan_resumed', $scan_id );
		return true;
	}

	/**
	 * Keeps paused time out of the stage rate: a pause stamps paused_at, a resume moves the current
	 * stage's start forward by the time spent paused.
	 *
	 * Runs without the scan lock (a batch may hold it for a minute), so it reads the stored progress right
	 * before it writes and changes only paused_at, the current stage's start and progress_at; every other key
	 * goes back as it was read. A batch at work saves its own keys later and takes paused_at from here (save()).
	 *
	 * @param int    $scan_id Scan.
	 * @param string $what    'pause' or 'resume'.
	 */
	private function shift_clock( int $scan_id, string $what ): void {
		$scan = $this->scans->get( $scan_id );
		if ( ! $scan ) {
			return;
		}
		$p = $scan['progress'];
		if ( 'pause' === $what ) {
			$p['paused_at'] = time();
		} else {
			$paused_at = (int) ( $p['paused_at'] ?? 0 );
			$current   = (string) ( $p['current'] ?? '' );
			if ( $paused_at > 0 && '' !== $current && isset( $p['started'][ $current ] ) ) {
				$p['started'][ $current ] = (int) $p['started'][ $current ] + max( 0, time() - $paused_at );
			}
			unset( $p['paused_at'] );
			// The stall clock restarts too: the header shows the scan running, and only says it stopped
			// making progress again if nothing happens for another STALL_SECONDS.
			$p['progress_at'] = time();
		}
		$this->scans->set_progress( $scan_id, $p );
	}

	/**
	 * Cancels an open scan and drops its queue. Returns false when the scan has already finished.
	 *
	 * @param int $scan_id Scan.
	 */
	public function cancel( int $scan_id ): bool {
		if ( ! $this->scans->transition( $scan_id, 'cancelled', ScanRepository::OPEN_STATUSES ) ) {
			return false;
		}
		$this->queue->clear( $scan_id );
		$this->jobs->cancel( $scan_id );
		/**
		 * Fires when a scan is cancelled, and again when a batch that was running at that moment stops.
		 *
		 * @param int $scan_id Scan.
		 */
		do_action( 'strata_scan_cancelled', $scan_id );
		$this->prune_after( $scan_id );
		return true;
	}

	/**
	 * Scan state with a stalled flag and queue size.
	 *
	 * @param int $scan_id Scan.
	 * @return array<string,mixed>|null
	 */
	public function status( int $scan_id ): ?array {
		$scan = $this->scans->get( $scan_id );
		if ( ! $scan ) {
			return null;
		}
		unset( $scan['progress']['step'], $scan['progress']['incomplete'], $scan['progress']['stale'] ); // The engine's own bookkeeping, not part of the answer.
		$at                = (int) ( $scan['progress']['progress_at'] ?? 0 );
		$current           = (string) ( $scan['progress']['current'] ?? '' );
		$scan['stalled']   = in_array( $scan['status'], array( 'running', 'queued' ), true ) && $at > 0 && ( time() - $at ) > self::STALL_SECONDS;
		$scan['queued']    = $this->queue->count( $scan_id );
		$scan['remaining'] = '' === $current ? 0 : $this->queue->count( $scan_id, $current ); // Still queued for the running stage; the crawl keeps adding to it.
		$scan['now']       = time();
		return $scan;
	}

	/**
	 * Narrows a batch so that an item which already failed an attempt is never handed over with others.
	 *
	 * A batch the host kills charges every item in it one attempt (recover_inflight()), because nothing says
	 * which one did it. Handed over together again, the same items would die together twice more and all be
	 * dropped for the one that kills the worker. So the untried items at the front of the batch go together,
	 * and when there is none, the first item goes alone: a healthy item is charged at most once, and only the
	 * item that keeps killing or failing reaches MAX_ATTEMPTS. The queue reads untried items first, so the
	 * split needs no query of its own.
	 *
	 * @param WorkItem[] $items Items as queued, fewest attempts first.
	 * @return WorkItem[]
	 */
	private function untried_or_one( array $items ): array {
		$untried = array();
		foreach ( $items as $item ) {
			if ( $item->attempts > 0 ) {
				break;
			}
			$untried[] = $item;
		}
		return array() === $untried ? array_slice( $items, 0, 1 ) : $untried;
	}

	/**
	 * Records the items being processed, so a fatal error counts as one failed attempt for each.
	 *
	 * @param int        $scan_id Scan.
	 * @param WorkItem[] $items   Items.
	 */
	private function mark_inflight( int $scan_id, array $items ): void {
		update_option(
			self::INFLIGHT,
			array(
				'scan'  => $scan_id,
				'items' => array_map(
					static function ( WorkItem $i ): int {
						return $i->id;
					},
					$items
				),
			),
			false
		);
	}

	/**
	 * Treats every item left in flight by a fatal error as one failed attempt. Accepts the older
	 * single-item format (`item`) as well as the item list (`items`).
	 *
	 * @param int                 $scan_id  Scan.
	 * @param ScanContext         $ctx      Context.
	 * @param array<string,mixed> $progress Progress; fail_item() writes it when an item is dropped.
	 */
	private function recover_inflight( int $scan_id, ScanContext $ctx, array &$progress ): void {
		$inflight = get_option( self::INFLIGHT );
		if ( ! is_array( $inflight ) || (int) ( $inflight['scan'] ?? 0 ) !== $scan_id ) {
			return;
		}
		delete_option( self::INFLIGHT );
		$ids = isset( $inflight['items'] ) ? (array) $inflight['items'] : array( $inflight['item'] ?? 0 );
		global $wpdb;
		$table = \Strata\Core\Schema::table( 'queue' );
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT scanner, payload FROM %i WHERE id = %d', $table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $row ) {
				$payload = json_decode( (string) $row['payload'], true );
				$this->fail_item( $id, is_array( $payload ) ? $payload : array(), (string) $row['scanner'], $ctx, 'The previous batch stopped while processing this item.', $progress );
			}
		}
	}

	/**
	 * Records one failed attempt; drops the item after MAX_ATTEMPTS.
	 *
	 * A dropped item means its module did not read everything, so the module is recorded as incomplete. That
	 * is saved, and the note written, before the item leaves the queue: a batch that dies in between finds the
	 * item again and drops it again (the same note is one row), so a dropped item never goes without its
	 * record or without the note that says why the area is held back.
	 *
	 * @param int                 $item_id  Item.
	 * @param array<string,mixed> $payload  Payload.
	 * @param string              $scanner  Scanner.
	 * @param ScanContext         $ctx      Context.
	 * @param string              $message  Error.
	 * @param array<string,mixed> $progress Progress; its 'incomplete' key is written when the item is dropped.
	 */
	private function fail_item( int $item_id, array $payload, string $scanner, ScanContext $ctx, string $message, array &$progress ): void {
		$attempts = $this->queue->bump_attempts( $item_id );
		if ( $attempts < self::MAX_ATTEMPTS ) {
			return;
		}
		if ( $this->mark_incomplete( $progress, $ctx, $scanner, self::DROPPED_ITEM ) ) {
			$this->save( $ctx->scan_id(), $progress, $ctx );
		}
		$ctx->report(
			new Finding(
				$scanner,
				'scan-error',
				'info',
				__( 'An item could not be scanned', 'strata-site-audit' ),
				array(
					'key'     => $scanner . ':' . sha1( (string) wp_json_encode( $payload ) ),
					'payload' => $payload,
					'message' => $message,
				)
			)
		);
		$this->queue->delete( $item_id );
	}

	/**
	 * Counts an attempt at a discover or finalize step in the stored progress before the step runs. The caller
	 * clears it once the step returns, so the count only grows when a step kills its batch (out of memory, a
	 * time limit, a killed worker) and the watchdog or a resume runs the same step again. The count belongs to
	 * one (module, phase, cursor): a resumable step that moved its cursor starts a new count.
	 *
	 * Returns false, with a finding for the module, when the step already had MAX_ATTEMPTS; the caller then
	 * skips it, the way it goes on after a step that threw. Either way the module's results in this scan are
	 * incomplete, so the scan does not become the source of its area (see keep_earlier_results()).
	 *
	 * A retry also stamps progress_at: the engine is recovering, which is not a stall.
	 *
	 * @param int                 $scan_id  Scan.
	 * @param array<string,mixed> $progress Progress; its 'step' key is written.
	 * @param ScanContext         $ctx      Context.
	 * @param string              $phase    'discover' or 'finalize'.
	 * @param int                 $cursor   Cursor of a resumable step; 0 otherwise.
	 */
	private function begin_step( int $scan_id, array &$progress, ScanContext $ctx, string $phase, int $cursor = 0 ): bool {
		$module = (string) $progress['current'];
		$step   = array(
			'module' => $module,
			'phase'  => $phase,
			'cursor' => $cursor,
		);
		$last   = (array) $progress['step'];
		$tried  = array_intersect_key( $last, $step ) === $step ? (int) ( $last['attempts'] ?? 0 ) : 0;
		if ( $tried >= self::MAX_ATTEMPTS ) {
			$this->report_error( $ctx, $module, $phase, new \RuntimeException( __( 'This step stopped the scan several times in a row and was skipped.', 'strata-site-audit' ) ) );
			$this->keep_earlier_results( $progress, $ctx, $module );
			return false;
		}
		if ( $tried > 0 ) {
			$progress['progress_at'] = time();
		}
		$step['attempts'] = $tried + 1;
		$progress['step'] = $step;
		$this->save( $scan_id, $progress, $ctx );
		return true;
	}

	/**
	 * Notes that a module's discover or finalize did not finish (it threw, or it was given up after it killed
	 * MAX_ATTEMPTS batches). The module still runs to its end, but its results in this scan are incomplete, so
	 * ScanRepository::record_sources() keeps the earlier scan as the source of its area, unless that scan was
	 * itself incomplete for the module (see held_back()). The scan-error finding is shown beside those earlier
	 * results (FindingRepository::view_sql()).
	 *
	 * @param array<string,mixed> $progress Progress; its 'skipped' and 'incomplete' keys are written.
	 * @param ScanContext         $ctx      Context.
	 * @param string              $module   Module id.
	 */
	private function keep_earlier_results( array &$progress, ScanContext $ctx, string $module ): void {
		if ( ! in_array( $module, (array) $progress['skipped'], true ) ) {
			$progress['skipped'][] = $module;
		}
		$this->mark_incomplete( $progress, $ctx, $module, self::FAILED_STEP );
	}

	/**
	 * Records that a module did not read everything it should have in this scan, with a short reason. This
	 * is the one record of it: progress['incomplete'], module id => reason. The first reason stays, except
	 * that a module's own ScanContext::UNREAD gives way to any other. The context is told at once, so the
	 * module's own finalize can ask (ScanContext::incomplete()) before it reports that something is unused or
	 * not found.
	 *
	 * When the scan finishes, such a module does not become the source of its area while an earlier scan
	 * that was complete for it has it (held_back(), ScanRepository::record_sources()); the one exception is
	 * in absorb_declared().
	 *
	 * @param array<string,mixed> $progress Progress; its 'incomplete' key is written.
	 * @param ScanContext         $ctx      Context.
	 * @param string              $module   Module id.
	 * @param string              $reason   One of the reason constants.
	 * @return bool Whether this call recorded it.
	 */
	private function mark_incomplete( array &$progress, ScanContext $ctx, string $module, string $reason ): bool {
		$had = $progress['incomplete'][ $module ] ?? null;
		if ( null !== $had && ( ScanContext::UNREAD !== $had || ScanContext::UNREAD === $reason ) ) {
			return false;
		}
		$progress['incomplete'][ $module ] = $reason;
		$ctx->set_incomplete( $progress['incomplete'] );
		return true;
	}

	/**
	 * Takes over what the scanners said about their own results (ScanContext::declare_incomplete()), so one
	 * record holds every incomplete module. Runs with every save.
	 *
	 * A module that did not run its check (ScanContext::SKIPPED) is treated like one whose step failed: its
	 * earlier results stay, and one note says so. A module that finished and left out what it could not tell
	 * (ScanContext::UNREAD) wrote its own notice and its own record of the unread part, which the fixers read
	 * from the area's source scan; so that scan must become the source, and the record here only keeps what
	 * the module no longer lists from counting as resolved (ScanRepository::incomplete_in()).
	 *
	 * @param array<string,mixed> $progress Progress; its 'incomplete' key is written.
	 * @param ScanContext         $ctx      Context.
	 */
	private function absorb_declared( array &$progress, ScanContext $ctx ): void {
		foreach ( $ctx->declared_incomplete() as $module => $said ) {
			list( $reason, $why ) = $said;
			if ( ! $this->mark_incomplete( $progress, $ctx, (string) $module, $reason ) || ScanContext::SKIPPED !== $reason ) {
				continue;
			}
			$message = __( 'This check did not run in this scan.', 'strata-site-audit' );
			if ( '' !== $why ) {
				/* translators: %s: why a check was skipped, as a short phrase. */
				$message = sprintf( __( 'This check did not run in this scan: %s.', 'strata-site-audit' ), $why );
			}
			$ctx->report(
				new Finding(
					(string) $module,
					'scan-error',
					'info',
					__( 'Part of the scan could not finish', 'strata-site-audit' ),
					array(
						'key'     => $module . ':skipped',
						'stage'   => 'skipped',
						'message' => $message,
					)
				)
			);
		}
	}

	/**
	 * Records a module as incomplete when a module it reads from (ModuleCatalog::reads()) is: it worked on
	 * partial rows, so what it found, and above all what it did not find, cannot replace its earlier results.
	 * The module still runs. One note says why, written after the record is saved.
	 *
	 * @param int                 $scan_id  Scan.
	 * @param array<string,mixed> $progress Progress; its 'incomplete' key is written.
	 * @param ScanContext         $ctx      Context.
	 * @param string              $module   Module about to run or running.
	 */
	private function inherit_incomplete( int $scan_id, array &$progress, ScanContext $ctx, string $module ): void {
		if ( isset( $progress['incomplete'][ $module ] ) ) {
			return;
		}
		foreach ( ModuleCatalog::reads( $module ) as $source ) {
			if ( ! isset( $progress['incomplete'][ $source ] ) ) {
				continue;
			}
			$this->mark_incomplete( $progress, $ctx, $module, self::REQUIRES . $source );
			$this->save( $scan_id, $progress, $ctx );
			$ctx->report(
				new Finding(
					$module,
					'scan-error',
					'info',
					__( 'Part of the scan could not finish', 'strata-site-audit' ),
					array(
						'key'      => $module . ':requires',
						'stage'    => 'requires',
						'requires' => $source,
						/* translators: %s: name of an audit area, such as Code or Links. */
						'message'  => sprintf( __( 'This area reads what the %s area found, and that area could not be read to the end in this scan.', 'strata-site-audit' ), ModuleCatalog::all()[ $source ]['label'] ?? $source ),
					)
				)
			);
			return;
		}
	}

	/**
	 * The modules whose earlier results stay the source of their area when this scan finishes: every module
	 * recorded as incomplete, and those in the older 'skipped' list. A module that only said its own results
	 * have unread parts is not among them (see absorb_declared()).
	 *
	 * @param array<string,mixed> $progress Progress.
	 * @return string[]
	 */
	private function held_back( array $progress ): array {
		$held = array_map( 'strval', (array) $progress['skipped'] );
		foreach ( (array) $progress['incomplete'] as $module => $reason ) {
			if ( ScanContext::UNREAD !== $reason ) {
				$held[] = (string) $module;
			}
		}
		return array_values( array_unique( $held ) );
	}

	/**
	 * Records a discover or finalize failure.
	 *
	 * @param ScanContext $ctx     Context.
	 * @param string      $scanner Scanner.
	 * @param string      $stage   Stage.
	 * @param \Throwable  $e       Error.
	 */
	private function report_error( ScanContext $ctx, string $scanner, string $stage, \Throwable $e ): void {
		$ctx->report(
			new Finding(
				$scanner,
				'scan-error',
				'info',
				__( 'Part of the scan could not finish', 'strata-site-audit' ),
				array(
					'key'     => $scanner . ':' . $stage,
					'stage'   => $stage,
					'message' => $e->getMessage(),
				)
			)
		);
	}

	/**
	 * Whether the scan is still running (not paused or cancelled meanwhile).
	 *
	 * @param int $scan_id Scan.
	 */
	private function still_running( int $scan_id ): bool {
		$scan = $this->scans->get( $scan_id );
		return $scan && 'running' === $scan['status'];
	}

	/**
	 * Module after $current in this scan's list.
	 *
	 * @param string   $current Current.
	 * @param string[] $modules Scan modules.
	 */
	private function next_module( string $current, array $modules ): ?string {
		$i = array_search( $current, $modules, true );
		return false === $i ? null : ( $modules[ $i + 1 ] ?? null );
	}

	/**
	 * Fills in missing progress keys.
	 *
	 * @param array<string,mixed> $p       Progress.
	 * @param string[]            $modules Modules.
	 * @return array<string,mixed>
	 */
	private function normalize_progress( array $p, array $modules ): array {
		$out = array(
			'current'         => array_key_exists( 'current', $p ) ? $p['current'] : ( $modules[0] ?? null ),
			'phase'           => $p['phase'] ?? 'discover',
			'done'            => (array) ( $p['done'] ?? array() ),
			'requested'       => array_values( (array) ( $p['requested'] ?? array() ) ),
			'origin'          => (string) ( $p['origin'] ?? '' ),
			'counts'          => (array) ( $p['counts'] ?? array() ),
			'totals'          => (array) ( $p['totals'] ?? array() ),
			'started'         => (array) ( $p['started'] ?? array() ),
			'durations'       => (array) ( $p['durations'] ?? array() ),
			'finalize_cursor' => array_map( 'intval', (array) ( $p['finalize_cursor'] ?? array() ) ),
			'discover_cursor' => array_map( 'intval', (array) ( $p['discover_cursor'] ?? array() ) ),
			'sources'         => (array) ( $p['sources'] ?? array() ),
			'skipped'         => array_values( (array) ( $p['skipped'] ?? array() ) ),
			'incomplete'      => array_map( 'strval', (array) ( $p['incomplete'] ?? array() ) ),
			'progress_at'     => (int) ( $p['progress_at'] ?? time() ),
			'idle_batches'    => (int) ( $p['idle_batches'] ?? 0 ),
			'step'            => isset( $p['step'] ) && is_array( $p['step'] ) ? $p['step'] : null,
		);
		foreach ( $out['skipped'] as $module ) {
			// A scan that an older version of the engine left open knows only the list.
			if ( ! isset( $out['incomplete'][ (string) $module ] ) ) {
				$out['incomplete'][ (string) $module ] = self::FAILED_STEP;
			}
		}
		if ( isset( $p['paused_at'] ) ) {
			$out['paused_at'] = (int) $p['paused_at'];
		}
		return $out;
	}

	/**
	 * Where a batch stands: module, phase, queue size, items processed in the current module, and its
	 * finalize and discover cursors.
	 *
	 * @param array<string,mixed> $progress Progress.
	 * @param int                 $scan_id  Scan.
	 * @return array{0:?string,1:string,2:int,3:int,4:int,5:int}
	 */
	private function position( array $progress, int $scan_id ): array {
		$current = $progress['current'];
		return array( $current, (string) $progress['phase'], $this->queue->count( $scan_id ), (int) ( $progress['counts'][ $current ] ?? 0 ), (int) ( $progress['finalize_cursor'][ $current ] ?? 0 ), (int) ( $progress['discover_cursor'][ $current ] ?? 0 ) );
	}

	/**
	 * Whether a step that cannot stop part way (a discover or finalize that is not resumable) may start now:
	 * when at least half the batch budget is left, or when this request has done nothing yet (a fresh batch
	 * always starts it, so a step longer than half the budget still runs and the idle guard never trips).
	 *
	 * @param Budget                                          $budget    Budget.
	 * @param array{0:?string,1:string,2:int,3:int,4:int,5:int} $start     Position when the request began.
	 * @param array<string,mixed>                             $progress  Progress.
	 * @param int                                             $scan_id   Scan.
	 * @param bool                                            $attempted Whether an item failed an attempt in this request.
	 */
	private function may_start( Budget $budget, array $start, array $progress, int $scan_id, bool $attempted ): bool {
		return $budget->half_left() || ( ! $attempted && ! $this->progressed( $start, $this->position( $progress, $scan_id ) ) );
	}

	/**
	 * Whether anything happened between two positions. A crawl that processes N pages and
	 * finds N new ones leaves the queue the same size but did real work.
	 *
	 * @param array{0:?string,1:string,2:int,3:int,4:int,5:int} $from Position before.
	 * @param array{0:?string,1:string,2:int,3:int,4:int,5:int} $to   Position after.
	 */
	private function progressed( array $from, array $to ): bool {
		return $from !== $to;
	}

	/**
	 * Marks a scan failed with a finding that says why. Returns true when this call closed it.
	 *
	 * @param int         $scan_id Scan.
	 * @param ScanContext $ctx     Context.
	 * @param string      $module  Module running at the time.
	 * @param string      $message Reason.
	 */
	private function fail_scan( int $scan_id, ScanContext $ctx, string $module, string $message ): bool {
		$ctx->report(
			new Finding(
				$module,
				'scan-error',
				'warning',
				__( 'The scan stopped', 'strata-site-audit' ),
				array(
					'key'     => $module . ':failed',
					'stage'   => 'batch',
					'message' => $message,
				)
			)
		);
		$this->jobs->cancel( $scan_id );
		// The reason goes on the scan as well: it is a sentence of Strata's own, and the Activity screen reads it.
		$failed = true === $this->scans->transition( $scan_id, 'failed', ScanRepository::OPEN_STATUSES, $message );
		if ( $failed ) {
			/** Fires when a scan is failed by the engine. @param int $scan_id Scan. */
			do_action( 'strata_scan_failed', $scan_id );
			$this->prune_after( $scan_id, $ctx );
		}
		return $failed;
	}

	/**
	 * Persists progress, merging source statuses from the context.
	 *
	 * paused_at is not this batch's to write: pause() and resume() own it and may run while the batch works on
	 * the progress it read when it started. It is read again here, right before the write, so the save of a
	 * batch that stops for a pause keeps the stamp and one that outlives a resume does not bring it back.
	 *
	 * @param int                 $scan_id  Scan.
	 * @param array<string,mixed> $progress Progress.
	 * @param ScanContext         $ctx      Context.
	 */
	private function save( int $scan_id, array &$progress, ScanContext $ctx ): void {
		$this->absorb_declared( $progress, $ctx );
		$progress['sources'] = array_merge( (array) $progress['sources'], $ctx->source_statuses() );
		$stored              = $this->scans->get( $scan_id );
		$paused_at           = $stored ? (int) ( $stored['progress']['paused_at'] ?? 0 ) : 0;
		unset( $progress['paused_at'] );
		if ( $paused_at > 0 ) {
			$progress['paused_at'] = $paused_at;
		}
		$out = $progress;
		foreach ( array( 'counts', 'totals', 'started', 'durations', 'finalize_cursor', 'discover_cursor', 'sources', 'incomplete' ) as $map ) {
			$out[ $map ] = (object) $out[ $map ];
		}
		$this->scans->set_progress( $scan_id, $out );
	}
}
