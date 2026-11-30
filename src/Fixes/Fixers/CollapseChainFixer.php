<?php
/**
 * Collapse a redirect chain.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Redirect\RedirectSources;
use Strata\Contracts\Fixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Domain\Redirect;

/**
 * Points the first redirect of a chain straight at the final destination.
 */
class CollapseChainFixer implements Fixer {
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
		return 'collapse-chain';
	}

	/**
	 * The first rule of the chain.
	 *
	 * @param Finding $f Finding.
	 */
	private function rule( Finding $f ): ?Redirect {
		$ref    = (array) ( $f->evidence['rule'] ?? array() );
		$source = $this->sources->get( (string) ( $ref['source'] ?? '' ) );
		if ( null === $source || ! $source->writable() ) {
			return null;
		}
		foreach ( $source->list_redirects() as $r ) {
			if ( $r->native_id === (string) $ref['native_id'] ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Final target, as a path when internal.
	 *
	 * @param Finding $f Finding.
	 */
	private function final_target( Finding $f ): string {
		$final = (string) ( $f->evidence['final_url'] ?? '' );
		$home  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( (string) wp_parse_url( $final, PHP_URL_HOST ) === $home ) {
			$path  = (string) wp_parse_url( $final, PHP_URL_PATH );
			$query = (string) wp_parse_url( $final, PHP_URL_QUERY );
			return ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
		}
		return $final;
	}

	/**
	 * Only while the rule still points elsewhere.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$rule = $this->rule( $f );
		return null !== $rule && '' !== $this->final_target( $f ) && untrailingslashit( $rule->to ) !== untrailingslashit( $this->final_target( $f ) ) && untrailingslashit( $rule->to ) !== untrailingslashit( (string) $f->evidence['final_url'] );
	}

	/**
	 * Snapshot.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$rule = $this->rule( $f );
		return array(
			'source'     => null === $rule ? '' : $rule->source,
			'native_id'  => null === $rule ? '' : $rule->native_id,
			'old_target' => null === $rule ? '' : $rule->to,
		);
	}

	/**
	 * The plugin's name for a source id.
	 *
	 * @param string $id Source id.
	 */
	private static function label( string $id ): string {
		return RedirectSources::LABELS[ $id ] ?? $id;
	}

	/**
	 * The rule with this id in a source, or null.
	 *
	 * @param string $source    Source id.
	 * @param string $native_id Rule id.
	 */
	private function find( string $source, string $native_id ): ?Redirect {
		$adapter = $this->sources->get( $source );
		if ( null === $adapter ) {
			return null;
		}
		foreach ( $adapter->list_redirects() as $r ) {
			if ( $r->native_id === $native_id ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Updates the target.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$rule = $this->rule( $f );
		if ( null === $rule ) {
			$ref = (array) ( $f->evidence['rule'] ?? array() );
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The first redirect of this chain no longer exists in %s, or that plugin is not active. Run a new scan.', 'strata-site-audit' ),
					self::label( (string) ( $ref['source'] ?? '' ) )
				)
			);
		}
		$target = $this->final_target( $f );
		if ( ! $this->sources->get( $rule->source )->update_target( $rule->native_id, $target ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The database refused to save the new target in %s, so the redirect was not changed.', 'strata-site-audit' ),
					self::label( $rule->source )
				)
			);
		}
		return new FixResult( true, __( 'Redirect now goes straight to the final page.', 'strata-site-audit' ), array( 'new_target' => $target ) );
	}

	/**
	 * Restores the old target while the rule still points where the fix pointed it; a rule changed since is left.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$source_id = (string) $snapshot['source'];
		$source    = $this->sources->get( $source_id );
		if ( null === $source || ! $source->writable() ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( '%s is not active or cannot be edited, so the redirect was not restored.', 'strata-site-audit' ),
					self::label( $source_id )
				)
			);
		}
		$rule = $this->find( $source_id, (string) $snapshot['native_id'] );
		if ( null === $rule ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The redirect no longer exists in %s, so there is nothing to restore.', 'strata-site-audit' ),
					self::label( $source_id )
				)
			);
		}
		if ( isset( $snapshot['new_target'] ) && untrailingslashit( $rule->to ) !== untrailingslashit( (string) $snapshot['new_target'] ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the redirect goes now. */
					__( 'The redirect was changed after the fix (it now goes to %s), so it was left as it is.', 'strata-site-audit' ),
					$rule->to
				)
			);
		}
		if ( ! $source->update_target( (string) $snapshot['native_id'], (string) $snapshot['old_target'] ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: redirect plugin name. */
					__( 'The database refused to save the old target in %s, so the redirect was not restored.', 'strata-site-audit' ),
					self::label( $source_id )
				)
			);
		}
		return new FixResult( true, __( 'Redirect restored.', 'strata-site-audit' ) );
	}
}
