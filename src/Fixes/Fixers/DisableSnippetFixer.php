<?php
/**
 * Disable a snippet.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Code\CodeAccess;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\OfferableFixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\AssetRepository;

/**
 * Turns a snippet off through its own plugin's storage.
 */
class DisableSnippetFixer implements OfferableFixer {
	/** @var array<string,CodeSourceAdapter> */
	private $adapters = array();
	/** @var AssetRepository */
	private $assets;

	/**
	 * @param CodeSourceAdapter[] $adapters Code sources.
	 * @param AssetRepository     $assets   Assets.
	 */
	public function __construct( array $adapters, AssetRepository $assets ) {
		foreach ( $adapters as $a ) {
			$this->adapters[ $a->id() ] = $a;
		}
		$this->assets = $assets;
	}

	/** Type. */
	public function type(): string {
		return 'disable-snippet';
	}

	/**
	 * Source and native id from the finding's code unit.
	 *
	 * @param Finding $f Finding.
	 * @return array{0:string,1:string}|null
	 */
	private function target( Finding $f ): ?array {
		if ( null === $f->asset_id ) {
			return null;
		}
		$asset = $this->assets->get( $f->asset_id );
		if ( null === $asset || empty( $asset->meta['toggleable'] ) ) {
			return null;
		}
		$source = (string) ( $asset->meta['source'] ?? $asset->source );
		$native = (string) ( $asset->meta['native_id'] ?? substr( $asset->key, strlen( $source ) + 1 ) );
		return array( $source, $native );
	}

	/**
	 * Whether the unit is currently enabled.
	 *
	 * @param string $source Source.
	 * @param string $native Native id.
	 */
	private function enabled( string $source, string $native ): bool {
		$adapter = $this->adapters[ $source ] ?? null;
		if ( null === $adapter ) {
			return false;
		}
		$u = $adapter->get_unit( $native );
		return null !== $u && $u->enabled;
	}

	/**
	 * Not offered on a snippet the user may not change. The scanner names the snippet to turn off in
	 * the evidence, so a list reads nothing more for this.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		return null === CodeAccess::refusal( (string) ( $f->evidence['disable'] ?? '' ) );
	}

	/**
	 * Refuses a snippet the user may not change, and one whose code is no longer what the scan read.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$t   = $this->target( $f );
		$why = null === $t ? null : CodeAccess::refusal( $t[0] . ':' . $t[1] );
		if ( null !== $why ) {
			return CodeAccess::change_message( $why, $t[0] . ':' . $t[1] );
		}
		// The finding is about the code the scan read. A snippet that reads differently now (the second
		// definition taken out by hand, or the snippet put to another use) may be code the site needs.
		if ( null !== $t && null !== $f->asset_id ) {
			$asset   = $this->assets->get( $f->asset_id );
			$scanned = null === $asset ? '' : (string) ( $asset->meta['code_hash'] ?? '' );
			$adapter = $this->adapters[ $t[0] ] ?? null;
			$unit    = null === $adapter ? null : $adapter->get_unit( $t[1] );
			if ( '' !== $scanned && null !== $unit && $unit->enabled && \Strata\Analysis\CodeBlocks::hash( (string) $unit->code ) !== $scanned ) {
				return __( 'This snippet changed after the scan, so Strata left it on. Run a new scan to see what it holds now.', 'strata-site-audit' );
			}
		}
		return null;
	}

	/**
	 * Only while enabled.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$t = $this->target( $f );
		return null !== $t && $this->enabled( $t[0], $t[1] );
	}

	/**
	 * Snapshot.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$t = (array) $this->target( $f );
		return array(
			'source'      => $t[0] ?? '',
			'native_id'   => $t[1] ?? '',
			'was_enabled' => true,
		);
	}

	/**
	 * Disables.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$t = $this->target( $f );
		if ( null === $t ) {
			return new FixResult( false, __( 'This code is no longer in the inventory, or its plugin cannot turn it off. Run a new scan.', 'strata-site-audit' ) );
		}
		$why = $this->missing( $t[0], $t[1] );
		if ( null !== $why ) {
			return new FixResult( false, $why );
		}
		$adapter = $this->adapters[ $t[0] ];
		if ( ! $adapter->set_enabled( $t[1], false ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: plugin name, such as Code Snippets. */
					__( '%s did not save the change, so the snippet is still on.', 'strata-site-audit' ),
					$adapter->label()
				)
			);
		}
		return new FixResult( true, __( 'Snippet disabled.', 'strata-site-audit' ) );
	}

	/**
	 * Why a snippet cannot be reached, or null when it can.
	 *
	 * @param string $source Source.
	 * @param string $native Native id.
	 */
	private function missing( string $source, string $native ): ?string {
		$adapter = $this->adapters[ $source ] ?? null;
		if ( null === $adapter || ! $adapter->is_active() ) {
			return sprintf(
				/* translators: %s: plugin or source id. */
				__( 'The plugin that holds this snippet (%s) is not active, so Strata cannot change it.', 'strata-site-audit' ),
				null === $adapter ? $source : $adapter->label()
			);
		}
		if ( null === $adapter->get_unit( $native ) ) {
			return sprintf(
				/* translators: %s: plugin name, such as Code Snippets. */
				__( 'The snippet no longer exists in %s.', 'strata-site-audit' ),
				$adapter->label()
			);
		}
		return null;
	}

	/**
	 * Re-enables.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$source = (string) $snapshot['source'];
		$native = (string) $snapshot['native_id'];
		$why    = CodeAccess::refusal( $source . ':' . $native );
		if ( null !== $why ) {
			return new FixResult( false, CodeAccess::change_message( $why, $source . ':' . $native ) );
		}
		$why = $this->missing( $source, $native );
		if ( null !== $why ) {
			return new FixResult( false, $why );
		}
		$adapter = $this->adapters[ $source ];
		if ( $this->enabled( $source, $native ) ) {
			return new FixResult( true, __( 'The snippet is already on.', 'strata-site-audit' ) );
		}
		if ( ! $adapter->set_enabled( $native, true ) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: plugin name, such as Code Snippets. */
					__( '%s did not save the change, so the snippet is still off.', 'strata-site-audit' ),
					$adapter->label()
				)
			);
		}
		return new FixResult( true, __( 'Snippet enabled again.', 'strata-site-audit' ) );
	}
}
