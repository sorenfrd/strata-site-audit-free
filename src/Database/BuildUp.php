<?php
/**
 * What a site collects in its database over the years, and deleting it by age.
 *
 * @package Strata
 */

namespace Strata\Database;

defined( 'ABSPATH' ) || exit;

use Strata\Repository\ActionRepository;

/**
 * Database > Build-up. One row per kind: how much there is, how much of it is older than the age a person
 * chose, and a cleanup that deletes that part for good. Every kind is deleted through WordPress's or the
 * owning library's own delete where one exists, so hooks run and caches stay right. A cleanup works in
 * batches under a time budget: the screen calls again until nothing is left, and the whole run is one entry
 * on the Activity screen.
 *
 * The logs installed plugins keep (activity, security, redirect and mail logs) are reported with their size
 * and never deleted here: they are that plugin's records, and it has its own setting for how long to keep them.
 */
final class BuildUp {
	/** Kinds, in the order the screen shows them. */
	const KINDS = array( 'transients', 'revisions', 'autodrafts', 'trashed_posts', 'comments', 'orphan_meta', 'jobs', 'sessions' );

	/** Kinds whose cleanup takes an age. */
	const AGED = array( 'revisions', 'trashed_posts', 'comments', 'jobs' );

	/** Ages a person can choose, in days. */
	const AGES = array( 30, 90, 180, 365 );

	/** The age used when none is chosen. */
	const DEFAULT_AGE = 90;

	/** Auto-drafts are deleted once they are this many days old, as WordPress itself does. */
	const AUTODRAFT_DAYS = 7;

	/** Rows read per step of a cleanup. */
	const STEP = 100;

	/** Most rows one request deletes. */
	const PER_REQUEST = 1000;

	/** Seconds one request spends deleting. */
	const BUDGET = 8.0;

	/** Statuses of Action Scheduler jobs that are history. */
	const JOB_STATUSES = array( 'complete', 'failed', 'canceled' );

	/** @var ActionRepository */
	private $actions;

	/** @var Owners */
	private $owners;

	/**
	 * Constructor.
	 *
	 * @param ActionRepository $actions The Activity log.
	 * @param Owners|null      $owners  The owner matcher, for the reported logs.
	 */
	public function __construct( ActionRepository $actions, ?Owners $owners = null ) {
		$this->actions = $actions;
		$this->owners  = $owners ?? new Owners( Owners::data(), Leftovers::installed() );
	}

	/**
	 * A valid age: the one asked for when it is offered, the default otherwise.
	 *
	 * @param int $days Days asked for.
	 */
	public static function age( int $days ): int {
		return in_array( $days, self::AGES, true ) ? $days : self::DEFAULT_AGE;
	}

	/**
	 * The name of a kind, as the screen and the Activity entry show it.
	 *
	 * @param string $kind Kind.
	 */
	public static function label( string $kind ): string {
		switch ( $kind ) {
			case 'transients':
				return __( 'Expired transients', 'strata-site-audit' );
			case 'revisions':
				return __( 'Revisions', 'strata-site-audit' );
			case 'autodrafts':
				return __( 'Auto-drafts', 'strata-site-audit' );
			case 'trashed_posts':
				return __( 'Trashed posts', 'strata-site-audit' );
			case 'comments':
				return __( 'Spam and trashed comments', 'strata-site-audit' );
			case 'orphan_meta':
				return __( 'Orphaned meta', 'strata-site-audit' );
			case 'jobs':
				return __( 'Background job history', 'strata-site-audit' );
			case 'sessions':
				return __( 'Expired shop sessions', 'strata-site-audit' );
		}
		return $kind;
	}

	/**
	 * What a kind is, in one sentence.
	 *
	 * @param string $kind Kind.
	 */
	public static function about( string $kind ): string {
		switch ( $kind ) {
			case 'transients':
				return __( 'Temporary values plugins stored with an end date that has passed. WordPress makes them again when it needs them.', 'strata-site-audit' );
			case 'revisions':
				return __( 'Earlier versions of posts and pages. Autosaves and the current version are kept.', 'strata-site-audit' );
			case 'autodrafts':
				return __( 'Empty drafts WordPress made when someone opened the editor and left, more than 7 days ago.', 'strata-site-audit' );
			case 'trashed_posts':
				return __( 'Posts, pages and other content in the trash, by when it was trashed. Media in the trash is under Assets, and shop orders are left alone.', 'strata-site-audit' );
			case 'comments':
				return __( 'Comments marked as spam, by when they were written, and comments in the trash, by when they were trashed.', 'strata-site-audit' );
			case 'orphan_meta':
				return __( 'Fields that belonged to posts or comments that no longer exist.', 'strata-site-audit' );
			case 'jobs':
				return __( 'Records of background jobs that are complete, failed or canceled, with their logs. Jobs that still wait are kept.', 'strata-site-audit' );
			case 'sessions':
				return __( 'WooCommerce cart sessions whose time has passed.', 'strata-site-audit' );
		}
		return '';
	}

	/**
	 * Every kind this site has a place for, with how much there is.
	 *
	 * @param int $days Age in days for the kinds that take one.
	 * @return array<int, array{kind:string, label:string, about:string, aged:bool, days:int, total:int, count:int, bytes:?int, oldest:?string}>
	 */
	public function summary( int $days ): array {
		$days = self::age( $days );
		$out  = array();
		foreach ( self::KINDS as $kind ) {
			if ( ! $this->available( $kind ) ) {
				continue;
			}
			$m     = $this->measure( $kind, $days );
			$out[] = array(
				'kind'   => $kind,
				'label'  => self::label( $kind ),
				'about'  => self::about( $kind ),
				'aged'   => in_array( $kind, self::AGED, true ),
				'days'   => self::days_of( $kind, $days ),
				'total'  => $m['total'],
				'count'  => $m['count'],
				'bytes'  => $m['bytes'],
				'oldest' => $m['oldest'],
			);
		}
		return $out;
	}

	/**
	 * The age that applies to a kind: the chosen one, the fixed one of auto-drafts, or none.
	 *
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 */
	private static function days_of( string $kind, int $days ): int {
		if ( 'autodrafts' === $kind ) {
			return self::AUTODRAFT_DAYS;
		}
		return in_array( $kind, self::AGED, true ) ? $days : 0;
	}

	/**
	 * Whether this site has the place a kind lives in.
	 *
	 * @param string $kind Kind.
	 */
	public function available( string $kind ): bool {
		if ( 'jobs' === $kind ) {
			return class_exists( '\ActionScheduler' ) && is_callable( array( '\ActionScheduler', 'store' ) ) && self::exists( self::jobs_table() );
		}
		if ( 'sessions' === $kind ) {
			return self::exists( self::sessions_table() );
		}
		return in_array( $kind, self::KINDS, true );
	}

	/**
	 * The GMT time before which a kind is old enough.
	 *
	 * @param int $days Days.
	 */
	private static function before( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Action Scheduler's table of jobs.
	 */
	private static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'actionscheduler_actions';
	}

	/**
	 * WooCommerce's table of sessions.
	 */
	private static function sessions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'woocommerce_sessions';
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	private static function exists( string $table ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * The WHERE of a kind: what is of the kind at all, and what of it is old enough to delete.
	 *
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 * @return array{table:string, id:string, all:string, old:string, size:string, date:string}
	 */
	private static function shape( string $kind, int $days ): array {
		global $wpdb;
		$posts = 'LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)';
		switch ( $kind ) {
			case 'revisions':
				// Revisions as WordPress saves them. One a plugin keeps in another status (pending, scheduled) is not history.
				$all = "post_type = 'revision' AND post_status = 'inherit' AND post_name NOT LIKE '%-autosave-v%'";
				return array(
					'table' => $wpdb->posts,
					'id'    => 'ID',
					'all'   => $all,
					'old'   => $all . $wpdb->prepare( ' AND post_modified_gmt < %s', self::before( $days ) ),
					'size'  => $posts,
					'date'  => 'post_modified_gmt',
				);
			case 'autodrafts':
				$all = "post_status = 'auto-draft'";
				return array(
					'table' => $wpdb->posts,
					'id'    => 'ID',
					'all'   => $all,
					// An auto-draft has no GMT dates until it is saved: its local date is the one WordPress's own cleanup reads.
					'old'   => $all . $wpdb->prepare( ' AND post_date < %s', wp_date( 'Y-m-d H:i:s', time() - self::AUTODRAFT_DAYS * DAY_IN_SECONDS ) ),
					'size'  => $posts,
					'date'  => '',
				);
			case 'trashed_posts':
				// Media in the trash has its own screen (Assets > Trash) with the file names and sizes.
				// Orders of a shop are records, trashed or not: they are left to the shop.
				$all = "post_status = 'trash' AND post_type NOT IN ('attachment', 'shop_order', 'shop_order_refund', 'shop_subscription')";
				return array(
					'table' => $wpdb->posts,
					'id'    => 'ID',
					'all'   => $all,
					// Old by when it was trashed (WordPress notes the time), not by when it was last edited.
					'old'   => $all . $wpdb->prepare( " AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = {$wpdb->posts}.ID AND t.meta_key = '_wp_trash_meta_time' AND t.meta_value + 0 > 0 AND t.meta_value + 0 < %d )", time() - $days * DAY_IN_SECONDS ),
					'size'  => $posts,
					'date'  => 'post_modified_gmt',
				);
			case 'comments':
				$all = "comment_approved IN ('spam', 'trash')";
				return array(
					'table' => $wpdb->comments,
					'id'    => 'comment_ID',
					'all'   => $all,
					// Spam by when it was written. Trash by when it was trashed: an old comment trashed by mistake yesterday stays.
					'old'   => $wpdb->prepare( "( ( comment_approved = 'spam' AND comment_date_gmt < %s ) OR ( comment_approved = 'trash' AND EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} t WHERE t.comment_id = {$wpdb->comments}.comment_ID AND t.meta_key = '_wp_trash_meta_time' AND t.meta_value + 0 > 0 AND t.meta_value + 0 < %d ) ) )", self::before( $days ), time() - $days * DAY_IN_SECONDS ),
					'size'  => 'LENGTH(comment_content)',
					'date'  => 'comment_date_gmt',
				);
			case 'jobs':
				$all = "status IN ('" . implode( "', '", self::JOB_STATUSES ) . "')";
				return array(
					'table' => self::jobs_table(),
					'id'    => 'action_id',
					'all'   => $all,
					'old'   => $all . $wpdb->prepare( ' AND scheduled_date_gmt < %s', self::before( $days ) ),
					'size'  => '',
					'date'  => 'scheduled_date_gmt',
				);
			case 'sessions':
				$all = $wpdb->prepare( 'session_expiry < %d', time() );
				return array(
					'table' => self::sessions_table(),
					'id'    => 'session_id',
					'all'   => $all,
					'old'   => $all,
					'size'  => 'LENGTH(session_value)',
					'date'  => '',
				);
		}
		return array(
			'table' => '',
			'id'    => '',
			'all'   => '',
			'old'   => '',
			'size'  => '',
			'date'  => '',
		);
	}

	/**
	 * How much there is of a kind.
	 *
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 * @return array{total:int, count:int, bytes:?int, oldest:?string}
	 */
	private function measure( string $kind, int $days ): array {
		global $wpdb;
		if ( 'transients' === $kind ) {
			// Counted as WordPress deletes them: a transient with its timeout, both rows there.
			$n = 0;
			foreach ( array(
				'_transient_'      => '_transient_timeout_',
				'_site_transient_' => '_site_transient_timeout_',
			) as $lead => $timeout ) {
				if ( '_site_transient_' === $lead && is_multisite() ) {
					continue;
				}
				$n += (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->options} a INNER JOIN {$wpdb->options} b ON b.option_name = CONCAT( %s, SUBSTRING( a.option_name, %d ) ) WHERE a.option_name LIKE %s AND a.option_name NOT LIKE %s AND b.option_value < %d",
						$timeout,
						strlen( $lead ) + 1,
						$wpdb->esc_like( $lead ) . '%',
						$wpdb->esc_like( $timeout ) . '%',
						time()
					)
				);
			}
			return array(
				'total'  => $n,
				'count'  => $n,
				'bytes'  => null,
				'oldest' => null,
			);
		}
		if ( 'orphan_meta' === $kind ) {
			$post    = $wpdb->get_row( "SELECT COUNT(*) AS n, SUM(LENGTH(m.meta_value)) AS bytes FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL", ARRAY_A );
			$comment = $wpdb->get_row( "SELECT COUNT(*) AS n, SUM(LENGTH(m.meta_value)) AS bytes FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID IS NULL", ARRAY_A );
			$n       = (int) ( $post['n'] ?? 0 ) + (int) ( $comment['n'] ?? 0 );
			return array(
				'total'  => $n,
				'count'  => $n,
				'bytes'  => (int) ( $post['bytes'] ?? 0 ) + (int) ( $comment['bytes'] ?? 0 ),
				'oldest' => null,
			);
		}
		$s = self::shape( $kind, $days );
		// phpcs:disable WordPress.DB.PreparedSQL -- table and column names of this class, values prepared in shape().
		$size  = '' === $s['size'] ? 'NULL' : "SUM({$s['size']})";
		$date  = '' === $s['date'] ? 'NULL' : "MIN({$s['date']})";
		$all   = $wpdb->get_row( "SELECT COUNT(*) AS n, {$date} AS oldest FROM {$s['table']} WHERE {$s['all']}", ARRAY_A );
		$old   = $s['old'] === $s['all'] ? null : $wpdb->get_row( "SELECT COUNT(*) AS n, {$size} AS bytes FROM {$s['table']} WHERE {$s['old']}", ARRAY_A );
		$bytes = null === $old ? $wpdb->get_var( "SELECT {$size} FROM {$s['table']} WHERE {$s['all']}" ) : ( $old['bytes'] ?? null );
		// phpcs:enable
		$oldest = isset( $all['oldest'] ) ? (string) $all['oldest'] : '';
		return array(
			'total'  => (int) ( $all['n'] ?? 0 ),
			'count'  => null === $old ? (int) ( $all['n'] ?? 0 ) : (int) ( $old['n'] ?? 0 ),
			'bytes'  => '' === $s['size'] ? null : (int) $bytes,
			'oldest' => '' === $oldest || 0 === strpos( $oldest, '0000' ) ? null : $oldest,
		);
	}

	/**
	 * Deletes one batch of a kind for good and says how much is left. The first batch of a run writes the
	 * Activity entry; a later batch, given that entry's id, adds to it.
	 *
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 * @param int    $run       The Activity entry of the run this batch continues, or 0 for a new run.
	 * @param bool   $scheduled Whether the scheduled cleanup runs this, not a person.
	 * @return array{ok:bool, message:string, deleted:int, left:int, run:int}
	 */
	public function clean( string $kind, int $days, int $run = 0, bool $scheduled = false ): array {
		if ( ! in_array( $kind, self::KINDS, true ) || ! $this->available( $kind ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'There is nothing of this kind to clean up on this site.', 'strata-site-audit' ),
				'deleted' => 0,
				'left'    => 0,
				'run'     => 0,
			);
		}
		$days    = self::age( $days );
		$deleted = $this->delete( $kind, $days );
		$left    = $this->measure( $kind, $days )['count'];
		$earlier = $this->earlier( $run, $kind, $days );
		$sum     = $deleted + ( null === $earlier ? 0 : $earlier );
		$say     = static function ( int $count ) use ( $kind, $days, $scheduled ): string {
			$text = self::message( $kind, $days, $count );
			/* translators: %s: what a cleanup deleted, a full sentence. */
			return $scheduled ? sprintf( __( 'Scheduled cleanup. %s', 'strata-site-audit' ), $text ) : $text;
		};
		$message = $say( $sum );
		if ( $deleted > 0 || null !== $earlier ) {
			$snapshot = array(
				'event' => 'cleaned',
				'kind'  => $kind,
				'name'  => self::label( $kind ),
				'days'  => self::days_of( $kind, $days ),
				'count' => $sum,
			);
			if ( $scheduled ) {
				$snapshot['scheduled'] = true;
			}
			if ( null !== $earlier && $this->actions->finish( $run, $snapshot, $message ) ) {
				$id = $run;
			} else {
				$id = $this->actions->log( get_current_user_id(), Bin::TYPE, self::label( $kind ), $snapshot, $say( $deleted ), null );
			}
		} else {
			$id = 0;
		}
		return array(
			'ok'      => true,
			'message' => $message,
			'deleted' => $deleted,
			'left'    => $left,
			'run'     => $id,
		);
	}

	/**
	 * How many rows the earlier batches of a run deleted, or null when the id is not an entry this request
	 * may add to: a cleanup of the same kind and age, by the same person.
	 *
	 * @param int    $run  Activity entry id.
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 */
	private function earlier( int $run, string $kind, int $days ): ?int {
		if ( $run <= 0 ) {
			return null;
		}
		$entry = $this->actions->get( $run );
		if ( null === $entry || Bin::TYPE !== ( $entry['fix_type'] ?? '' ) || (int) ( $entry['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}
		$s    = (array) ( $entry['snapshot'] ?? array() );
		$same = ( $s['kind'] ?? '' ) === $kind && (int) ( $s['days'] ?? -1 ) === self::days_of( $kind, $days );
		if ( 'cleaned' !== ( $s['event'] ?? '' ) || ! $same ) {
			return null;
		}
		return (int) ( $s['count'] ?? 0 );
	}

	/**
	 * What a cleanup did, in one sentence.
	 *
	 * @param string $kind  Kind.
	 * @param int    $days  Chosen age.
	 * @param int    $count Rows deleted.
	 */
	public static function message( string $kind, int $days, int $count ): string {
		$age = self::days_of( $kind, $days );
		if ( $age > 0 ) {
			/* translators: 1: kind of data, such as Revisions. 2: number of days. 3: number deleted. */
			return sprintf( __( '%1$s older than %2$d days: %3$s deleted.', 'strata-site-audit' ), self::label( $kind ), $age, number_format_i18n( $count ) );
		}
		/* translators: 1: kind of data, such as Expired transients. 2: number deleted. */
		return sprintf( __( '%1$s: %2$s deleted.', 'strata-site-audit' ), self::label( $kind ), number_format_i18n( $count ) );
	}

	/**
	 * Deletes up to one request's worth of a kind.
	 *
	 * @param string $kind Kind.
	 * @param int    $days Chosen age.
	 * @return int Rows deleted.
	 */
	private function delete( string $kind, int $days ): int {
		global $wpdb;
		if ( 'transients' === $kind ) {
			$before = $this->measure( $kind, $days )['count'];
			delete_expired_transients( true );
			return max( 0, $before - $this->measure( $kind, $days )['count'] );
		}
		if ( 'orphan_meta' === $kind ) {
			return $this->delete_orphans();
		}
		$s       = self::shape( $kind, $days );
		$until   = microtime( true ) + self::BUDGET;
		$deleted = 0;
		$after   = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL -- table and column names of this class, values prepared in shape().
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$s['id']} FROM {$s['table']} WHERE {$s['old']} AND {$s['id']} > %d ORDER BY {$s['id']} ASC LIMIT %d", $after, self::STEP ) ) );
			foreach ( $ids as $id ) {
				$after = $id; // A row that will not go is passed, not tried for ever.
				if ( $this->delete_one( $kind, $id ) ) {
					++$deleted;
				}
				if ( $deleted >= self::PER_REQUEST || microtime( true ) >= $until ) {
					break 2;
				}
			}
			$more = count( $ids ) === self::STEP;
		} while ( $more );
		return $deleted;
	}

	/**
	 * Deletes one row of a kind the way its owner deletes it.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Row id.
	 */
	private function delete_one( string $kind, int $id ): bool {
		global $wpdb;
		switch ( $kind ) {
			// What counts is that the row is gone: a filter of another plugin can answer for a delete it stopped.
			case 'revisions':
				wp_delete_post_revision( $id );
				return null === $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) );
			case 'autodrafts':
			case 'trashed_posts':
				wp_delete_post( $id, true );
				return null === $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) );
			case 'comments':
				wp_delete_comment( $id, true );
				return null === $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID = %d", $id ) );
			case 'jobs':
				try {
					\ActionScheduler::store()->delete_action( (string) $id );
				} catch ( \Throwable $e ) {
					return false;
				}
				return true;
			case 'sessions':
				return (bool) $wpdb->delete( self::sessions_table(), array( 'session_id' => $id ), array( '%d' ) );
		}
		return false;
	}

	/**
	 * Deletes the meta of posts and comments that are gone, by id.
	 */
	private function delete_orphans(): int {
		global $wpdb;
		$deleted = 0;
		$until   = microtime( true ) + self::BUDGET;
		$sets    = array(
			array( $wpdb->postmeta, 'meta_id', "SELECT m.meta_id FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL LIMIT %d" ),
			array( $wpdb->commentmeta, 'meta_id', "SELECT m.meta_id FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID IS NULL LIMIT %d" ),
		);
		foreach ( $sets as $set ) {
			list( $table, $column, $sql ) = $set;
			while ( $deleted < self::PER_REQUEST && microtime( true ) < $until ) {
				// phpcs:ignore WordPress.DB.PreparedSQL -- the statements above, of this class.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, self::STEP ) ) );
				if ( array() === $ids ) {
					break;
				}
				// phpcs:ignore WordPress.DB.PreparedSQL -- a table of WordPress and whole numbers.
				$n = (int) $wpdb->query( "DELETE FROM {$table} WHERE {$column} IN (" . implode( ',', $ids ) . ')' );
				if ( $n <= 0 ) {
					break;
				}
				$deleted += $n;
			}
		}
		// Nothing is cached for these rows: the cache keeps meta by post and comment, and theirs are gone.
		return $deleted;
	}

	/**
	 * The log tables installed plugins keep, with their size. Reported and never deleted.
	 *
	 * @return array<int, array{name:string, owner:string, rows:?int, bytes:?int}>
	 */
	public function logs(): array {
		global $wpdb;
		$sizes = Leftovers::sizes();
		$out   = array();
		foreach ( $this->owners->log_tables() as $bare => $owner ) {
			$table = $wpdb->prefix . $bare;
			if ( ! Leftovers::safe_name( $table ) || ! self::exists( $table ) ) {
				continue;
			}
			$out[] = array(
				'name'  => $table,
				'owner' => $owner,
				'rows'  => isset( $sizes[ $table ] ) ? $sizes[ $table ]['rows'] : null,
				'bytes' => isset( $sizes[ $table ] ) ? $sizes[ $table ]['bytes'] : null,
			);
		}
		return $out;
	}
}
