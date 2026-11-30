<?php
/**
 * Ignore a finding.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\Fixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\FindingRepository;
use Strata\Repository\ScanRepository;

/**
 * Hides a finding now and in future scans. With `intentional` and a `reason` (at most 200 characters) it
 * accepts the finding as intentional instead: status `accepted`, the reason kept with it and in the Undo
 * record, carried into later scans by fingerprint like an ignore.
 */
class IgnoreFixer implements Fixer {
	/** @var FindingRepository */
	private $findings;

	/** @var ScanRepository */
	private $scans;

	/**
	 * @param FindingRepository $findings Findings.
	 * @param ScanRepository    $scans    Scans, for the current view Undo reopens copies in.
	 */
	public function __construct( FindingRepository $findings, ScanRepository $scans ) {
		$this->findings = $findings;
		$this->scans    = $scans;
	}

	/** Type. */
	public function type(): string {
		return 'ignore';
	}

	/**
	 * Only open findings.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return 'open' === $f->status;
	}

	/**
	 * Why an intentional ignore cannot run: no reason, or a reason that is too long. Null when it can.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		if ( self::wrong( $args ) ) {
			$note = trim( (string) ( is_scalar( $args['note'] ?? '' ) ? ( $args['note'] ?? '' ) : '' ) );
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $note ) : strlen( $note ) ) > FindingRepository::REASON_MAX ) {
				/* translators: %d: most characters allowed. */
				return sprintf( __( 'Keep the note to %d characters or fewer.', 'strata-site-audit' ), FindingRepository::REASON_MAX );
			}
			return null;
		}
		if ( ! self::intentional( $args ) ) {
			return null;
		}
		$reason = trim( (string) ( is_scalar( $args['reason'] ?? '' ) ? ( $args['reason'] ?? '' ) : '' ) );
		if ( '' === $reason ) {
			return __( 'Add a short reason so others know why this is intentional.', 'strata-site-audit' );
		}
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $reason ) : strlen( $reason ) ) > FindingRepository::REASON_MAX ) {
			/* translators: %d: most characters allowed. */
			return sprintf( __( 'Keep the reason to %d characters or fewer.', 'strata-site-audit' ), FindingRepository::REASON_MAX );
		}
		return null;
	}

	/**
	 * Snapshot.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$out = array( 'finding_id' => (int) $f->id );
		if ( self::wrong( $args ) ) {
			$out['wrong'] = true;
			$out['note']  = self::note( $args );
			return $out;
		}
		if ( self::intentional( $args ) ) {
			$out['intentional'] = true;
			$out['reason']      = FindingRepository::reason( (string) $args['reason'] );
		}
		return $out;
	}

	/**
	 * Ignores, or accepts as intentional.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		if ( self::wrong( $args ) ) {
			$note = self::note( $args );
			$this->findings->set_status( (int) $f->id, FindingRepository::WRONG, $note );
			return new FixResult(
				true,
				__( 'Marked as wrong. It no longer counts as an issue.', 'strata-site-audit' ),
				array(
					'wrong' => true,
					'note'  => $note,
				)
			);
		}
		if ( self::intentional( $args ) ) {
			$reason = FindingRepository::reason( (string) $args['reason'] );
			$this->findings->set_status( (int) $f->id, FindingRepository::INTENTIONAL, $reason );
			return new FixResult(
				true,
				__( 'Marked as intentional.', 'strata-site-audit' ),
				array(
					'intentional' => true,
					'reason'      => $reason,
				)
			);
		}
		$this->findings->set_status( (int) $f->id, 'ignored' );
		return new FixResult( true, __( 'Finding ignored.', 'strata-site-audit' ) );
	}

	/**
	 * Whether the args say the finding is wrong ("This is wrong"). It wins over `intentional` when both are sent.
	 *
	 * @param array<string,mixed> $args Args.
	 */
	private static function wrong( array $args ): bool {
		return ! empty( $args['wrong'] ) && filter_var( $args['wrong'], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The person's note on a finding they say is wrong, as stored. It may be empty.
	 *
	 * @param array<string,mixed> $args Args.
	 */
	private static function note( array $args ): string {
		return FindingRepository::reason( (string) ( is_scalar( $args['note'] ?? '' ) ? ( $args['note'] ?? '' ) : '' ) );
	}

	/**
	 * Whether the args ask for an intentional ignore.
	 *
	 * @param array<string,mixed> $args Args.
	 */
	private static function intentional( array $args ): bool {
		return ! empty( $args['intentional'] ) && filter_var( $args['intentional'], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Un-ignores. FixService reopens the finding; this reopens the copy a later scan made of it, which that scan
	 * ignored or accepted by fingerprint, so the finding shows on the Issues screen again.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$id   = (int) ( $snapshot['finding_id'] ?? 0 );
		$view = $this->scans->view();
		if ( $id > 0 && null !== $view ) {
			$this->findings->reopen_copies( $id, $view );
		}
		return new FixResult( true, __( 'Finding restored.', 'strata-site-audit' ) );
	}
}
