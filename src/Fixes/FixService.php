<?php
/**
 * Applies and undoes fixes.
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Code\CodeAccess;
use Strata\Contracts\Fixer;
use Strata\Contracts\OfferableFixer;
use Strata\Core\Capabilities;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\ActionRepository;
use Strata\Repository\FindingRepository;

/**
 * Snapshot first, apply second, log third. Undo restores from the snapshot.
 */
class FixService {
	/**
	 * The fix to offer instead when a fix is not available: merging still helps when the copies cannot go to the trash.
	 */
	const FALLBACKS = array( 'merge-and-trash' => 'merge-duplicates' );

	/**
	 * Fix types that change nothing a visitor sees, so page caches are left alone after them and after their
	 * Undo: Ignore only changes the status of a finding, and Check again only looks at an address.
	 */
	const NO_PURGE = array( 'ignore', 'recheck' );

	/**
	 * Seconds after it began that a fix may still be running: the longest write budget (Replace link, 20) and a
	 * wide margin for the search before it and a slow last save. Undo of an unfinished record is refused inside
	 * this window, because Undo and the fix would write the same places at the same time. The unit test
	 * RunningWindowTest fails when the longest place search plus write budget, and 30 seconds more, is over it.
	 */
	const RUNNING_SECONDS = 90;

	/** Result code for a fix type the finding does not offer. */
	const NOT_OFFERED = 'not_offered';

	/** @var FindingRepository */
	private $findings;
	/** @var ActionRepository */
	private $actions;
	/** @var array<string,Fixer> */
	private $fixers = array();

	/**
	 * Looks at the live site after a fix: fn( Fixer, Finding, array $args, FixResult ): ?array{state,kind}
	 * (Fixes\LiveVerify::check() behind the container's closure). Null makes no check.
	 *
	 * @var callable|null
	 */
	private $verify;

	/**
	 * @param FindingRepository $findings Findings.
	 * @param ActionRepository  $actions  Action log.
	 * @param Fixer[]           $fixers   Fixers.
	 * @param callable|null     $verify   Looks at the live site after a fix, see $verify.
	 */
	public function __construct( FindingRepository $findings, ActionRepository $actions, array $fixers, ?callable $verify = null ) {
		$this->findings = $findings;
		$this->actions  = $actions;
		$this->verify   = $verify;
		foreach ( $fixers as $f ) {
			$this->fixers[ $f->type() ] = $f;
		}
	}

	/**
	 * Registered fix types.
	 *
	 * @return string[]
	 */
	public function types(): array {
		return array_keys( $this->fixers );
	}

	/**
	 * A registered fixer, or null.
	 *
	 * @param string $type Fix type.
	 */
	public function fixer( string $type ): ?Fixer {
		return $this->fixers[ $type ] ?? null;
	}

	/**
	 * The fix to offer for a finding now: its own fix when that fixer is registered and available, else the
	 * next fix down its fallback chain, else null.
	 *
	 * @param Finding $f Finding.
	 */
	public function offer( Finding $f ): ?string {
		$type = $f->fix_type;
		while ( null !== $type ) {
			$fixer = $this->fixers[ $type ] ?? null;
			if ( null !== $fixer && ( ! $fixer instanceof OfferableFixer || $fixer->offerable( $f ) ) ) {
				return $type;
			}
			$type = self::FALLBACKS[ $type ] ?? null;
		}
		return null;
	}

	/**
	 * Applies a fix to a finding.
	 *
	 * @param int                 $finding_id Finding.
	 * @param string              $fix_type   Fix type.
	 * @param array<string,mixed> $args       Arguments.
	 * @param string|null         $batch_id   Bulk batch id for the action log.
	 */
	public function apply( int $finding_id, string $fix_type, array $args = array(), ?string $batch_id = null ): FixResult {
		if ( ! $this->allowed() ) {
			return new FixResult( false, __( 'You do not have permission to change this site.', 'strata-site-audit' ) );
		}
		$finding = $this->findings->get( $finding_id );
		if ( null === $finding ) {
			return new FixResult( false, __( 'Finding not found.', 'strata-site-audit' ) );
		}
		return $this->apply_to( $finding, $fix_type, $args, $batch_id );
	}

	/**
	 * Applies a fix to a finding object: a stored one, or one built for the moment from an asset (its id is
	 * null), as the Assets screen does. The same permission check, Undo record first and Activity entry as
	 * apply(); only a stored finding changes status.
	 *
	 * @param Finding             $finding  Finding.
	 * @param string              $fix_type Fix type.
	 * @param array<string,mixed> $args     Arguments.
	 * @param string|null         $batch_id Bulk batch id for the action log.
	 */
	public function apply_to( Finding $finding, string $fix_type, array $args = array(), ?string $batch_id = null ): FixResult {
		if ( ! $this->allowed() ) {
			return new FixResult( false, __( 'You do not have permission to change this site.', 'strata-site-audit' ) );
		}
		$finding_id = $finding->id;
		$fixer      = $this->fixers[ $fix_type ] ?? null;
		if ( null === $fixer ) {
			return new FixResult( false, __( 'Unknown fix.', 'strata-site-audit' ) );
		}
		if ( ! in_array( $fix_type, $this->offered_types( $finding ), true ) ) {
			$no       = new FixResult( false, __( 'This fix is not offered for this finding, so nothing was changed.', 'strata-site-audit' ) );
			$no->code = self::NOT_OFFERED;
			return $no;
		}
		// A check before a trash reads the theme's stylesheets once and keeps the answer: never one from before
		// this fix. Answers a bulk action checked ahead are its own, read as it began, and stay.
		if ( ! \Strata\Analysis\LiveMediaUse::primed() ) {
			\Strata\Analysis\LiveMediaUse::forget();
		}
		if ( method_exists( $fixer, 'refusal' ) ) {
			$why = $fixer->refusal( $finding, $args );
			if ( null !== $why ) {
				return new FixResult( false, self::explained( $why, $fix_type ) );
			}
		}
		if ( ! $fixer->can_apply( $finding, $args ) ) {
			if ( 'ignore' !== $fix_type && null !== $finding_id ) {
				$this->findings->set_status( $finding_id, 'fixed' );
			}
			return FixResult::already_resolved();
		}
		$snapshot = $fixer->snapshot( $finding, $args );
		// The Undo record is saved before anything changes: a fix that cannot be undone is not run. It is marked
		// `pending` until the fix has finished it, so a record a dead request left behind can be told from a
		// finished one: its Undo puts back only the places the fixer noted as it wrote them.
		$actions   = $this->actions;
		$action_id = $actions->log(
			get_current_user_id(),
			$fix_type,
			$finding->title,
			array_merge( $snapshot, array( 'pending' => true ) ),
			ActionRepository::PENDING,
			$finding_id,
			$batch_id
		);
		if ( $action_id <= 0 ) {
			return new FixResult( false, __( 'Strata could not keep a copy of the current values for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		// The fixer records to this action while it runs. A fix may run inside another one, so the recorder that
		// was set before is put back afterwards: the outer fix goes on recording to its own action.
		$outer = PlaceSnapshot::record_to(
			static function ( ?array $written ) use ( $actions, $action_id ): bool {
				// With no places it is asked whether the record is still open: not undone, not gone.
				return null === $written ? ! $actions->closed( $action_id ) : $actions->note( $action_id, $written );
			}
		);
		try {
			$result = $this->without_kses(
				static function () use ( $fixer, $finding, $args ) {
					return $fixer->apply( $finding, $args );
				}
			);
		} catch ( \Throwable $e ) {
			// The fixer may have changed something before it threw: keep the record so Undo can put it back,
			// with the places it noted before the throw.
			$noted = $actions->noted( $action_id );
			$this->actions->finish(
				$action_id,
				array_merge( $snapshot, array( 'partial' => true ), array() === $noted ? array() : array( 'written' => $noted ) ),
				/* translators: %s: the error. */
				sprintf( __( 'Stopped half way: %s', 'strata-site-audit' ), $e->getMessage() )
			);
			self::purge_after( $fix_type );
			return new FixResult( false, $e->getMessage(), array(), $action_id );
		} finally {
			PlaceSnapshot::record_to( $outer );
		}
		if ( ! $result->ok ) {
			if ( array() !== $result->snapshot ) {
				// The fixer changed something before it stopped. Keep the record so the change can be undone.
				$this->actions->finish(
					$action_id,
					array_merge( $snapshot, $result->snapshot, array( 'partial' => true ) ),
					/* translators: %s: the error. */
					sprintf( __( 'Stopped half way: %s', 'strata-site-audit' ), $result->message )
				);
				self::purge_after( $fix_type ); // Part of the site changed.
				$partial       = new FixResult( false, self::explained( $result->message, $fix_type ), array(), $action_id );
				$partial->code = $result->code;
				return $partial;
			}
			$this->actions->delete( $action_id ); // Nothing changed, so there is nothing to undo.
			// A fixer that learns only as it runs that nothing is left to do (it does not search in can_apply())
			// answers "already resolved" from apply: the finding closes, as it does when can_apply() says so.
			if ( FixResult::ALREADY_RESOLVED === $result->code && 'ignore' !== $fix_type && null !== $finding_id ) {
				$this->findings->set_status( $finding_id, 'fixed' );
			}
			$result->message = self::explained( $result->message, $fix_type );
			return $result;
		}
		$snapshot = array_merge( $snapshot, $result->snapshot );
		$message  = $result->message;
		// A record that was undone while the fix ran is not unfinished: it stays as that Undo left it and the fix's own
		// result stands. Only an open record that could not be saved is a problem for Undo.
		if ( ! $this->actions->finish( $action_id, $snapshot, $message ) && ! $this->actions->closed( $action_id ) ) {
			$message .= ' ' . __( 'Strata could not finish its Undo record, so Undo may not put everything back.', 'strata-site-audit' );
		}
		if ( 'ignore' !== $fix_type && ! $result->keep_open && null !== $finding_id ) {
			$this->findings->set_status( $finding_id, 'fixed' );
		}
		// Does a visitor get the change? Asked last: the record is finished and the finding closed, so a request
		// the host stops while Strata waits for the page leaves nothing half done. The answer is then added to
		// the record. Whatever it is, and whatever goes wrong while asking, the fix itself stands.
		$verified = null;
		if ( null !== $this->verify ) {
			try {
				$seen = ( $this->verify )( $fixer, $finding, $args, $result );
			} catch ( \Throwable $e ) {
				$seen = null;
			}
			if ( is_array( $seen ) && isset( $seen['state'] ) ) {
				$verified             = (string) $seen['state'];
				$snapshot['verified'] = $verified;
				$note                 = LiveVerify::sentence( $verified, (string) ( $seen['kind'] ?? '' ) );
				if ( '' !== $note ) {
					$message .= ' ' . $note;
				}
				$this->actions->finish( $action_id, $snapshot, $message );
			}
		}
		self::purge_after( $fix_type );
		$done = new FixResult( true, $message, $snapshot, $action_id );
		if ( null !== $verified ) {
			$done->details = array( 'verified' => $verified );
		}
		return $done;
	}

	/**
	 * Undoes a logged action.
	 *
	 * @param int $action_id Action.
	 */
	public function undo( int $action_id ): FixResult {
		if ( ! $this->allowed() ) {
			return new FixResult( false, __( 'You do not have permission to change this site.', 'strata-site-audit' ) );
		}
		$action = $this->actions->get( $action_id );
		if ( null === $action ) {
			return new FixResult( false, __( 'Action not found.', 'strata-site-audit' ) );
		}
		if ( null !== $action['undone_at'] ) {
			return new FixResult( false, __( 'This change was already undone.', 'strata-site-audit' ) );
		}
		if ( MediaTrash::TYPE === $action['fix_type'] ) {
			return new FixResult( false, MediaTrash::no_undo_message() );
		}
		$fixer = $this->fixers[ $action['fix_type'] ] ?? null;
		if ( null === $fixer ) {
			return new FixResult( false, __( 'Unknown fix.', 'strata-site-audit' ) );
		}
		if ( self::may_be_running( $action ) ) {
			return new FixResult( false, __( 'This fix is still running. Try again in a minute.', 'strata-site-audit' ) );
		}
		// An Undo that asks whether a file is in use (a resized image's copies) asks the site as it is now.
		\Strata\Analysis\LiveMediaUse::forget();
		try {
			$result = $this->without_kses(
				static function () use ( $fixer, $action ) {
					return $fixer->undo( (array) $action['snapshot'] );
				}
			);
		} catch ( \Throwable $e ) {
			return new FixResult( false, self::explained( $e->getMessage(), (string) $action['fix_type'] ) );
		}
		if ( ! $result->ok ) {
			$result->message = self::explained( $result->message, (string) $action['fix_type'] );
			if ( (int) ( $result->details['restored'] ?? 0 ) > 0 ) {
				// Some places went back and others did not: the site changed and part of the problem is back, but
				// the action stays open so Undo can be run again for the rest.
				self::purge_after( (string) $action['fix_type'] );
				if ( null !== $action['finding_id'] ) {
					$this->findings->set_status( (int) $action['finding_id'], 'open' );
				}
			}
			return $result;
		}
		if ( (int) ( $result->details['remaining'] ?? 0 ) > 0 ) {
			// The fixer put back part of a long record and saved what is left into it (a queue of images): the
			// action stays open, and the next Undo of it carries on from there.
			self::purge_after( (string) $action['fix_type'] );
			if ( null !== $action['finding_id'] ) {
				$this->findings->set_status( (int) $action['finding_id'], 'open' );
			}
			$part          = new FixResult( true, $result->message, array(), $action_id );
			$part->details = $result->details;
			return $part;
		}
		$this->actions->mark_undone( $action_id );
		self::purge_after( (string) $action['fix_type'] );
		if ( null !== $action['finding_id'] ) {
			$this->findings->set_status( (int) $action['finding_id'], 'open' );
		}
		$out          = new FixResult( true, $result->message, array(), $action_id );
		$out->details = $result->details;
		return $out;
	}

	/**
	 * The fix types a finding offers: its own fix and its fallbacks, every action on its recommendation steps,
	 * the Assets screen fix for its rule, and Ignore and Check again, which every finding has. Any other type is
	 * refused, so a request can never run one fixer on another finding's evidence.
	 *
	 * @param Finding $f Finding.
	 * @return string[]
	 */
	public function offered_types( Finding $f ): array {
		$types = array( 'ignore', 'recheck' );
		if ( null !== $f->fix_type ) {
			$types[] = $f->fix_type;
			// The merge fixes stand in for each other as the site's trash setting changes.
			foreach ( self::FALLBACKS as $from => $to ) {
				if ( $f->fix_type === $from || $f->fix_type === $to ) {
					$types[] = $from;
					$types[] = $to;
				}
			}
		}
		$recommendation = \Strata\Analysis\Recommendations::for( $f );
		array_walk_recursive(
			$recommendation,
			static function ( $value, $key ) use ( &$types ) {
				if ( 'fixer' === $key && is_string( $value ) ) {
					$types[] = $value;
				}
			}
		);
		foreach ( \Strata\Rest\AssetFixController::RULES as $type => $rules ) {
			if ( in_array( $f->rule, $rules, true ) ) {
				$types[] = $type;
			}
		}
		return array_values( array_unique( $types ) );
	}

	/**
	 * Whether the fix of an action may still be writing: its record is unfinished (`pending`) and younger than
	 * RUNNING_SECONDS. An unfinished record older than that was left by a request that died.
	 *
	 * @param array<string,mixed> $action Action row.
	 */
	private static function may_be_running( array $action ): bool {
		if ( empty( $action['snapshot']['pending'] ) ) {
			return false;
		}
		$began = strtotime( (string) $action['created_at'] . ' GMT' );
		return false !== $began && time() - $began < self::RUNNING_SECONDS;
	}

	/**
	 * Schedules the page cache purge after a fix or an Undo of this type changed the site.
	 *
	 * @param string $fix_type Fix type.
	 */
	private static function purge_after( string $fix_type ): void {
		if ( ! in_array( $fix_type, self::NO_PURGE, true ) ) {
			CachePurge::schedule();
		}
	}

	/**
	 * A failure message that always says something: an empty one from a fixer becomes a plain statement of
	 * which fix stopped.
	 *
	 * @param string $message  Message.
	 * @param string $fix_type Fix type.
	 */
	private static function explained( string $message, string $fix_type ): string {
		if ( '' !== trim( $message ) ) {
			return $message;
		}
		return sprintf(
			/* translators: %s: fix type, such as replace-link. */
			__( 'The %s fix stopped without giving a reason. Run a new scan and try again, or make the change by hand.', 'strata-site-audit' ),
			$fix_type
		);
	}

	/**
	 * Whether an Activity row of this type has an undo: scan events and permanent deletes do not, and what the
	 * Database screen did is put back from its own trash.
	 *
	 * @param string $fix_type Action type.
	 */
	public static function undoable( string $fix_type ): bool {
		return ! in_array( $fix_type, array( 'scan', MediaTrash::TYPE, \Strata\Database\Bin::TYPE ), true );
	}

	/**
	 * Runs a fixer write with the kses content filters off.
	 *
	 * Fixers only write back content the site already had, changed in one
	 * precise place. A user without unfiltered_html (multisite admins, sites
	 * with DISALLOW_UNFILTERED_HTML, WP-CLI without --user) would otherwise
	 * have every script, iframe and style stripped from the post on save.
	 *
	 * @param callable $work Work to run.
	 * @return mixed Whatever $fn returns.
	 */
	private function without_kses( callable $work ) {
		$active = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $active ) {
			kses_remove_filters();
		}
		try {
			return $work();
		} finally {
			if ( $active ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Admins, or WP-CLI (asked of CodeAccess::cli(), the one place that reads the constant for fixes).
	 */
	private function allowed(): bool {
		return Capabilities::can_manage() || CodeAccess::cli();
	}
}
