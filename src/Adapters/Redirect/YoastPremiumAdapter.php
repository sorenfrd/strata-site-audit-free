<?php
/**
 * Yoast SEO Premium redirects.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Redirect;

/**
 * Yoast SEO Premium stores redirects in options wpseo-premium-redirects-base (entries: origin, url, type, format).
 * Premium source is not public; format follows Yoast's documented export.
 */
class YoastPremiumAdapter extends ReadOnlySource {
	const OPTION = 'wpseo-premium-redirects-base';

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'yoast';
	}

	/**
	 * Whether the plugin runs and redirects exist (the option stays after the plugin is deactivated).
	 */
	public function is_active(): bool {
		return PluginLoaded::check( 'yoast' ) && array() !== $this->entries();
	}

	/**
	 * Redirects.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array {
		$out = array();
		if ( ! PluginLoaded::check( 'yoast' ) ) {
			return $out;
		}
		foreach ( $this->entries() as $i => $e ) {
			if ( ! is_array( $e ) || ! isset( $e['origin'] ) ) {
				continue;
			}
			$regex = 'regex' === ( $e['format'] ?? 'plain' );
			$out[] = new Redirect(
				$regex ? (string) $e['origin'] : self::slash( (string) $e['origin'] ),
				self::slash( (string) ( $e['url'] ?? '' ) ),
				(int) ( $e['type'] ?? 301 ),
				$regex,
				'yoast',
				(string) $i,
				true,
				admin_url( 'admin.php?page=wpseo_redirects' )
			);
		}
		return $out;
	}

	/**
	 * Stored entries.
	 *
	 * @return array<int|string,mixed>
	 */
	private function entries(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}
}
