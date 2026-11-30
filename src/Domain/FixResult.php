<?php
/**
 * Outcome of applying or undoing a fix.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Fix outcome.
 */
final class FixResult {
	/** Code of a fix that was not needed because the problem is already gone. */
	const ALREADY_RESOLVED = 'already_resolved';

	/** @var bool */
	public $ok;
	/** @var string Machine-readable outcome, '' when there is none. Callers match this, never the message. */
	public $code = '';
	/** @var string */
	public $message;
	/** @var array<string,mixed> */
	public $snapshot;
	/** @var int|null */
	public $action_id;
	/** @var bool A successful fix that left work undone: the finding stays open so the fix can be offered again. */
	public $keep_open = false;
	/** @var array<string,mixed> Extra facts for the UI, such as 'merged' => post ids whose later edits were kept on undo. */
	public $details = array();

	/**
	 * @param bool                $ok        Success.
	 * @param string              $message   Message for the user.
	 * @param array<string,mixed> $snapshot  Data needed to undo.
	 * @param int|null            $action_id Logged action id.
	 */
	public function __construct( bool $ok, string $message, array $snapshot = array(), ?int $action_id = null ) {
		$this->ok        = $ok;
		$this->message   = $message;
		$this->snapshot  = $snapshot;
		$this->action_id = $action_id;
	}

	/**
	 * The fix was not needed: the problem is already gone.
	 */
	public static function already_resolved(): self {
		$r       = new self( false, __( 'Already resolved', 'strata-site-audit' ) );
		$r->code = self::ALREADY_RESOLVED;
		return $r;
	}
}
