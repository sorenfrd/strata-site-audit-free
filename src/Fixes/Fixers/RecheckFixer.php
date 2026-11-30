<?php
/**
 * Check a link finding again, now.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\HttpProbe;
use Strata\Analysis\Recommendations;
use Strata\Analysis\UrlNormalizer;
use Strata\Contracts\Fixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;

/**
 * Requests a link finding's address once more, the way the crawler does (HEAD then a small GET for a file, GET for
 * a page, one more try after a pause when the host is busy). Only when it loads now (a final 2xx) does the fix
 * succeed, which marks the finding resolved and logs it in Activity; Undo opens it again. Anything else changes
 * nothing and says what Strata saw.
 *
 * An address on another site goes through three steps, and the first one that answers ends the check:
 * 1. The strata_recheck_refusal filter. A reason from it means not checked: no request is sent by anyone.
 * 2. The check of the plan, a callable the container holds (`external_recheck`, null in this plugin). A plan
 *    that checks such addresses its own way, with its own address guard, answers here. Its answer is final: no
 *    filter is asked after it and Strata sends no request of its own, so nothing can hand an address the plan
 *    refused, as the address itself or as a redirect hop, to an unguarded request. It answers null only when
 *    no plan is active; a check that throws or answers anything else that is no result counts as not checked.
 * 3. The strata_recheck_external filter, and with no answer from it Strata's own request: off-site requests go
 *    through the WordPress unsafe URL check.
 */
class RecheckFixer implements Fixer {
	/** Rules whose finding has an address to check. */
	const RULES = array( 'broken-internal-link', 'broken-asset', 'link-unchecked', 'redirect-to-404', 'broken-external-link' );

	/** Code of a check that saw the address still failing. */
	const STILL_BROKEN = 'still_broken';

	/** Code of a check that got no real answer: the host was busy or did not answer. */
	const NOT_CHECKED = 'not_checked';

	/** @var HttpProbe */
	private $probe;

	/** @var callable|null */
	private $plan_check;

	/**
	 * @param HttpProbe     $probe      Probe (the plain one: it also checks addresses on other sites).
	 * @param callable|null $plan_check Gives the check of the plan when it is needed: fn(): ?callable, where the
	 *                                  callable is fn( string $url ): ?array (what a request saw, in the shape
	 *                                  HttpProbe::probe() returns plus `refused`, or null when the plan does not
	 *                                  check). Null when there is no plan.
	 */
	public function __construct( HttpProbe $probe, ?callable $plan_check = null ) {
		$this->probe      = $probe;
		$this->plan_check = $plan_check;
	}

	/** Type. */
	public function type(): string {
		return 'recheck';
	}

	/**
	 * The address a finding is about, or '' when it has none.
	 *
	 * @param Finding $f Finding.
	 */
	public static function address( Finding $f ): string {
		if ( 'redirect-to-404' === $f->rule ) {
			$from = (string) ( $f->evidence['from'] ?? '' );
			if ( '' === $from ) {
				return '';
			}
			return preg_match( '#^https?://#i', $from ) ? $from : home_url( $from );
		}
		return (string) ( $f->evidence['url'] ?? '' );
	}

	/**
	 * Refuses a finding that is not an open link finding with an address.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		if ( ! in_array( $f->rule, self::RULES, true ) || '' === self::address( $f ) ) {
			return __( 'Only link findings can be checked again.', 'strata-site-audit' );
		}
		if ( 'open' !== $f->status ) {
			return __( 'Only open findings can be checked again.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * Always: refusal() turned away everything else.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return true;
	}

	/**
	 * Which finding was closed.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		return array(
			'finding_id' => (int) $f->id,
			'url'        => self::address( $f ),
		);
	}

	/**
	 * What a check answered, in the one shape apply() reads, or null when it is no answer.
	 *
	 * @param mixed $r What a filter or the plan returned.
	 * @return array{status:int,error:?string,loop:bool,checked:string,refused:bool}|null
	 */
	private static function answer( $r ): ?array {
		if ( ! is_array( $r ) || ! isset( $r['status'] ) || ! is_scalar( $r['status'] ) ) {
			return null;
		}
		// Only text is read as text: an object or an array where a sentence belongs is no sentence.
		$error   = $r['error'] ?? null;
		$checked = $r['checked'] ?? '';
		$refused = ! empty( $r['refused'] );
		$error   = is_scalar( $error ) ? (string) $error : null;
		if ( $refused && ( null === $error || '' === trim( $error ) ) ) {
			$error = __( 'Not checked', 'strata-site-audit' );
		}
		return array(
			'status'  => (int) $r['status'],
			'error'   => $error,
			'loop'    => ! empty( $r['loop'] ),
			'checked' => is_scalar( $checked ) ? (string) $checked : '',
			'refused' => $refused,
		);
	}

	/**
	 * The answer for an address nobody requested, with no reason of its own to give.
	 *
	 * @return array{status:int,error:?string,loop:bool,checked:string,refused:bool}
	 */
	private static function not_checked(): array {
		return array(
			'status'  => 0,
			'error'   => __( 'Not checked', 'strata-site-audit' ),
			'loop'    => false,
			'checked' => '',
			'refused' => true,
		);
	}

	/**
	 * What was seen for an address on another site without a request of Strata's own, or null when the address
	 * is on this site or nothing answered and Strata is to check it itself. The order is in the class comment.
	 *
	 * @param Finding $f   Finding.
	 * @param string  $url Address.
	 * @return array{status:int,error:?string,loop:bool,checked:string,refused:bool}|null
	 */
	private function external( Finding $f, string $url ): ?array {
		if ( 'broken-external-link' !== $f->rule && $this->probe->is_internal( $url ) ) {
			return null;
		}
		/**
		 * Filters whether Check again may request an address on another site. Return a short reason, as a
		 * plain sentence, to refuse it: no request is sent then, by Strata or by a plan, the answer says the
		 * address was not checked and the finding stays open. Return the value you were given to refuse nothing.
		 *
		 * A callback can only add a refusal. Returning null where an earlier callback gave a reason takes that
		 * callback's reason away, as with any filter, but it cannot allow an address a plan refuses: the plan
		 * (Strata Pro, with its guard against private and local addresses) is not on this filter. It is asked
		 * after it, and what it answers is final.
		 *
		 * The reason is shown as plain text, cut to 200 characters.
		 *
		 * @param string|null $reason Null, or the reason of an earlier callback.
		 * @param string      $url    Address.
		 * @param Finding     $f      Finding.
		 */
		$reason = apply_filters( 'strata_recheck_refusal', null, $url, $f );
		if ( is_string( $reason ) && '' !== $reason ) {
			$reason = Recommendations::plain_text( $reason );
			return array(
				'status'  => 0,
				'error'   => '' !== $reason ? $reason : __( 'Not checked', 'strata-site-audit' ),
				'loop'    => false,
				'checked' => '',
				'refused' => true,
			);
		}
		// The plan's own check: a refusal, or what its guarded request saw. Final, whatever a filter would say.
		// It answers null only to say that no plan is active: Strata then checks as it does without one. Anything
		// else that is not what a request saw (a check that throws, a string, true, an object, an array with no
		// status) is a plan that did not check, never leave for Strata to send a request the plan did not guard.
		$check = null === $this->plan_check ? null : ( $this->plan_check )();
		if ( is_callable( $check ) ) {
			try {
				$said = $check( $url );
			} catch ( \Throwable $e ) {
				return self::not_checked();
			}
			if ( null !== $said ) {
				$seen = self::answer( $said );
				return null === $seen ? self::not_checked() : $seen;
			}
		}
		/**
		 * Filters the check of a link finding's address on another site, when no plan checked it. Return what
		 * a request saw, in the shape HttpProbe::probe() returns (`status`, `error`, `loop`, `checked`), to
		 * answer in Strata's place: Strata then sends no request of its own. Return null to let Strata check
		 * the address. A callback that refuses to request the address sets `refused` and gives the reason as
		 * `error`; the answer then says the address was not checked.
		 *
		 * The last callback decides: one that runs later and returns null hands the address back to Strata's
		 * own check, also when an earlier callback had refused it. A refusal that must hold goes on the
		 * strata_recheck_refusal filter. This filter is not applied when a plan checked the address (with
		 * Strata Pro active it never is): the answer of the plan cannot be replaced here.
		 *
		 * @param array<string,mixed>|null $result What a request saw, or null.
		 * @param string                   $url    Address.
		 * @param Finding                  $f      Finding.
		 */
		return self::answer( apply_filters( 'strata_recheck_external', null, $url, $f ) );
	}

	/**
	 * Requests the address. Succeeds only when it loads now.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$url = self::address( $f );
		$r   = $this->external( $f, $url );
		if ( null === $r ) {
			$file = 'broken-asset' === $f->rule || UrlNormalizer::is_file_url( $url );
			$r    = $this->probe->probe_batch( array( $url => ! $file ) )[ $url ] ?? null;
		}
		if ( null === $r ) {
			$out       = new FixResult( false, __( 'The server did not answer, so Strata could not check it. The finding stays open. Try again in a few minutes.', 'strata-site-audit' ) );
			$out->code = self::NOT_CHECKED;
			return $out;
		}
		$status  = (int) $r['status'];
		$checked = (string) ( $r['checked'] ?? '' );
		$facts   = array(
			'status'  => $status,
			'checked' => $checked,
		);
		if ( $status >= 200 && $status < 300 && ! $r['loop'] ) {
			return new FixResult(
				true,
				/* translators: %d: HTTP status code, such as 200. */
				sprintf( __( 'It loads now (%d). Marked as resolved.', 'strata-site-audit' ), $status ),
				$facts
			);
		}
		// The error as stored is never translated; the message shows the sentence for it.
		$error = Recommendations::link_error_label( (string) $r['error'] );
		if ( ! empty( $r['refused'] ) ) {
			// No request was sent, so nothing is known about the address.
			/* translators: %s: why Strata did not request the address, such as "Not checked: private or local address". */
			$message = sprintf( __( '%s. The finding stays open.', 'strata-site-audit' ), rtrim( $error, '.' ) );
			$code    = self::NOT_CHECKED;
		} elseif ( HttpProbe::busy( $status ) ) {
			/* translators: %d: HTTP status code, such as 429. */
			$message = sprintf( __( 'The server is still busy (%d), so Strata could not check it. The finding stays open. Try again in a few minutes.', 'strata-site-audit' ), $status );
			$code    = self::NOT_CHECKED;
		} elseif ( HttpProbe::transient( $status, $r['error'] ) ) {
			$message = __( 'The server did not answer, so Strata could not check it. The finding stays open. Try again in a few minutes.', 'strata-site-audit' );
			$code    = self::NOT_CHECKED;
		} else {
			$label = 0 === $status ? $error : (string) $status;
			if ( $r['loop'] ) {
				$label = __( 'redirect loop', 'strata-site-audit' );
			}
			/* translators: %s: HTTP status code, or the error when there was no answer. */
			$message = sprintf( __( 'It still does not load (%s). The finding stays open.', 'strata-site-audit' ), $label );
			$code    = self::STILL_BROKEN;
		}
		$out          = new FixResult( false, $message );
		$out->code    = $code;
		$out->details = $facts;
		return $out;
	}

	/**
	 * Nothing on the site changed: FixService opens the finding again.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		return new FixResult( true, __( 'Finding opened again.', 'strata-site-audit' ) );
	}
}
