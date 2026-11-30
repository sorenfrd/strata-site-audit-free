<?php
/**
 * Redirect source registry.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\RedirectSourceAdapter;
use Strata\Repository\StrataRedirectRepository;

/**
 * All redirect sources, and the one Strata writes to.
 */
class RedirectSources {
	/** Display names by source id. */
	const LABELS = array(
		'redirection' => 'Redirection',
		'rank-math'   => 'Rank Math',
		'yoast'       => 'Yoast SEO Premium',
		'srm'         => 'Safe Redirect Manager',
		'strata'      => 'Strata',
	);

	/** @var RedirectSourceAdapter[] */
	private $sources;

	/**
	 * @param RedirectSourceAdapter[]|null $sources Sources; defaults to every supported plugin plus Strata.
	 */
	public function __construct( ?array $sources = null ) {
		$this->sources = $sources ?? array(
			new RedirectionAdapter(),
			new RankMathAdapter(),
			new YoastPremiumAdapter(),
			new SafeRedirectManagerAdapter(),
			new StrataRedirectsAdapter( new StrataRedirectRepository() ),
		);
	}

	/**
	 * Every source.
	 *
	 * @return RedirectSourceAdapter[]
	 */
	public function all(): array {
		return $this->sources;
	}

	/**
	 * Source by id.
	 *
	 * @param string $id Id.
	 */
	public function get( string $id ): ?RedirectSourceAdapter {
		foreach ( $this->sources as $s ) {
			if ( $s->id() === $id ) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * Redirection when installed, otherwise Strata.
	 */
	public function writable(): RedirectSourceAdapter {
		foreach ( $this->sources as $s ) {
			if ( 'strata' !== $s->id() && $s->writable() && $s->is_active() ) {
				return $s;
			}
		}
		foreach ( $this->sources as $s ) {
			if ( 'strata' === $s->id() ) {
				return $s;
			}
		}
		return new StrataRedirectsAdapter( new StrataRedirectRepository() );
	}

	/**
	 * Every redirect from every active source.
	 *
	 * @return \Strata\Domain\Redirect[]
	 */
	public function redirects(): array {
		$out = array();
		foreach ( $this->sources as $s ) {
			try {
				if ( $s->is_active() ) {
					$out = array_merge( $out, $s->list_redirects() );
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return $out;
	}
}
