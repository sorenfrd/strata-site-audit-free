<?php
/**
 * Create a redirect.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Redirect\RedirectSources;
use Strata\Contracts\OfferableFixer;
use Strata\Contracts\VerifiableFixer;
use Strata\Fixes\LiveVerify;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\RedirectTarget;
use Strata\Repository\StrataRedirectRepository;

/**
 * Adds a redirect for a broken URL, in Redirection when installed, otherwise in Strata.
 */
class CreateRedirectFixer implements OfferableFixer, VerifiableFixer {
	/** @var RedirectSources */
	private $sources;

	/**
	 * @param RedirectSources $sources Sources.
	 */
	public function __construct( RedirectSources $sources ) {
		$this->sources = $sources;
	}

	/** Type. */
	public function type(): string {
		return 'create-redirect';
	}

	/**
	 * Address the finding is about.
	 *
	 * @param Finding $f Finding.
	 */
	private function address( Finding $f ): string {
		return (string) ( $f->evidence['url'] ?? $f->evidence['key'] ?? '' );
	}

	/**
	 * Path being redirected.
	 *
	 * @param Finding $f Finding.
	 */
	private function from( Finding $f ): string {
		$path = (string) wp_parse_url( $this->address( $f ), PHP_URL_PATH );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Why no redirect can start at the address of the finding, or null: its query string identifies it (see
	 * RedirectTarget::query_refusal()), it is the site root (see RedirectTarget::root_refusal()), or its path is
	 * longer than a rule holds where the rule would be written (see RedirectTarget::length_refusal()).
	 *
	 * @param Finding $f Finding.
	 */
	private function source_refusal( Finding $f ): ?string {
		$address = $this->address( $f );
		return RedirectTarget::query_refusal( $address ) ?? RedirectTarget::root_refusal( $address ) ?? RedirectTarget::length_refusal( $address, $this->sources );
	}

	/**
	 * Not offered for an address its query string identifies, for the site root, nor for a path too long for
	 * the table of Strata itself when that is where the rule would go.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		return null === $this->source_refusal( $f );
	}

	/**
	 * Refuses an address its query string identifies, the site root, a path longer than a rule holds, and a
	 * missing or unsafe target.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$source = $this->source_refusal( $f );
		if ( null !== $source ) {
			return $source;
		}
		$target = RedirectTarget::clean( (string) ( $args['target'] ?? '' ) );
		if ( null === $target ) {
			return __( 'Enter a target that starts with / or http.', 'strata-site-audit' );
		}
		// A rule for this address that the scan followed to the broken page is the cause of the finding: a second
		// rule would change nothing, and "already resolved" would close a finding that is still true. Any other
		// existing rule (one added since the scan) is left to can_apply(): the address is taken care of.
		$rule = $this->existing( $f );
		if ( null !== $rule && untrailingslashit( $rule->to ) !== untrailingslashit( $target ) && RedirectTarget::redirected_at_scan( $this->address( $f ) ) ) {
			return sprintf(
				/* translators: 1: redirect plugin name, 2: where the existing redirect goes. */
				__( '%1$s already has a redirect for this address (it goes to %2$s). Change that redirect instead of adding another.', 'strata-site-audit' ),
				RedirectSources::LABELS[ $rule->source ] ?? $rule->source,
				$rule->to
			);
		}
		return RedirectTarget::loop( $this->from( $f ), $target, $this->sources );
	}

	/**
	 * The enabled rule that already matches the finding's path, or null. Both paths are compared below the home
	 * path: Strata stores its rules without the sub-folder of the site, and the address of a finding has it.
	 *
	 * @param Finding $f Finding.
	 * @return \Strata\Domain\Redirect|null
	 */
	private function existing( Finding $f ) {
		$from = self::rule_path( $this->from( $f ) );
		foreach ( $this->sources->redirects() as $r ) {
			if ( ! $r->regex && $r->enabled && self::rule_path( (string) wp_parse_url( $r->from, PHP_URL_PATH ) ) === $from ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * A path as two rules are compared by it.
	 *
	 * @param string $path Path.
	 */
	private static function rule_path( string $path ): string {
		return strtolower( RedirectTarget::home_relative( $path ) );
	}

	/**
	 * Only when no redirect for the path exists yet. Both paths are compared below the home path: Strata stores
	 * its rules without the sub-folder of the site, and the address of a finding has it.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return null === $this->existing( $f );
	}

	/**
	 * Nothing to capture before creation; the new rule id is added after.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		return array( 'from' => $this->from( $f ) );
	}

	/**
	 * Creates the rule.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$source = $this->sources->writable();
		$code   = in_array( (int) ( $args['code'] ?? 301 ), array( 301, 302, 307, 308 ), true ) ? (int) ( $args['code'] ?? 301 ) : 301;
		$target = (string) RedirectTarget::clean( (string) $args['target'] );
		$id     = $source->create( $this->from( $f ), $target, $code );
		if ( '' === $id || '0' === $id ) {
			return new FixResult( false, self::not_saved( $source->id() ) );
		}
		return new FixResult(
			true,
			__( 'Redirect added.', 'strata-site-audit' ),
			array(
				'source'    => $source->id(),
				'native_id' => $id,
				'target'    => $target,
				'code'      => $code,
			)
		);
	}

	/**
	 * Why a new redirect is missing: the plugin's database table refused it.
	 *
	 * @param string $source Source id.
	 */
	public static function not_saved( string $source ): string {
		return sprintf(
			/* translators: %s: redirect plugin name. */
			__( 'The redirect was not saved: the database refused the new row in %s. Nothing was changed.', 'strata-site-audit' ),
			RedirectSources::LABELS[ $source ] ?? $source
		);
	}

	/**
	 * Deletes the created rule while it still goes where the fix pointed it; a rule changed since is left.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$id     = (string) $snapshot['source'];
		$label  = RedirectSources::LABELS[ $id ] ?? $id;
		$source = $this->sources->get( $id );
		if ( null === $source || ! $source->writable() ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( '%s is not active or cannot be edited, so the redirect was not removed.', 'strata-site-audit' ),
					$label
				)
			);
		}
		$rule = null;
		foreach ( $source->list_redirects() as $r ) {
			if ( $r->native_id === (string) $snapshot['native_id'] ) {
				$rule = $r;
				break;
			}
		}
		if ( null === $rule ) {
			return new FixResult(
				true,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The redirect was already removed in %s.', 'strata-site-audit' ),
					$label
				)
			);
		}
		// A rule whose address or kind was changed since is the owner's rule now, wherever it goes.
		$moved = isset( $snapshot['from'] ) && self::rule_path( (string) wp_parse_url( $rule->from, PHP_URL_PATH ) ) !== self::rule_path( (string) $snapshot['from'] );
		$kind  = isset( $snapshot['code'] ) && (int) $rule->code !== (int) $snapshot['code'];
		if ( $moved || $kind || ( isset( $snapshot['target'] ) && untrailingslashit( $rule->to ) !== untrailingslashit( (string) $snapshot['target'] ) ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the redirect goes now. */
					__( 'The redirect was changed after the fix (it now goes to %s), so it was left as it is. Remove it by hand if you no longer want it.', 'strata-site-audit' ),
					$rule->to
				)
			);
		}
		if ( ! $source->delete( (string) $snapshot['native_id'] ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The database refused to delete the redirect in %s.', 'strata-site-audit' ),
					$label
				)
			);
		}
		return new FixResult( true, __( 'Redirect removed.', 'strata-site-audit' ) );
	}

	/**
	 * Where to look on the live site after this fix, and for what (see Fixes\LiveVerify).
	 *
	 * @param Finding             $f      Finding.
	 * @param array<string,mixed> $args   The fix's arguments.
	 * @param FixResult           $result Its result.
	 * @return array{url:string,kind:string,needle:string}|null
	 */
	public function verify_target( Finding $f, array $args, FixResult $result ): ?array {
		$from   = $this->address( $f );
		$target = (string) ( $result->snapshot['target'] ?? '' );
		if ( '' === $from || '' === $target ) {
			return null;
		}
		// The address itself must now answer with a redirect that ends on the target.
		return array(
			'url'    => preg_match( '#^https?://#i', $from ) ? $from : home_url( $from ),
			'kind'   => LiveVerify::REDIRECTS_TO,
			'needle' => preg_match( '#^https?://#i', $target ) ? $target : home_url( $target ),
		);
	}
}
