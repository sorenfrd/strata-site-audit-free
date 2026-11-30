<?php
/**
 * Whether a redirect plugin is running.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * A redirect plugin keeps its tables, options and posts after it is deactivated, so finding them does not mean its
 * rules run. Each adapter also asks for a constant or class that only the running plugin defines.
 */
final class PluginLoaded {
	/**
	 * Whether the plugin behind an adapter is loaded.
	 *
	 * @param string $adapter_id Adapter id.
	 */
	public static function check( string $adapter_id ): bool {
		/**
		 * Whether a redirect plugin counts as loaded. Lets a site or a test say so when the plugin loads late or under another name.
		 *
		 * @param bool   $loaded     Whether a marker of the plugin is defined.
		 * @param string $adapter_id Adapter id: redirection, rank-math, yoast or srm.
		 */
		return (bool) apply_filters( 'strata_redirect_plugin_loaded', self::detected( $adapter_id ), $adapter_id );
	}

	/**
	 * Whether a constant or class of the plugin exists.
	 *
	 * @param string $adapter_id Adapter id.
	 */
	private static function detected( string $adapter_id ): bool {
		switch ( $adapter_id ) {
			case 'redirection':
				return defined( 'REDIRECTION_VERSION' );
			case 'rank-math':
				return defined( 'RANK_MATH_VERSION' );
			case 'yoast':
				return defined( 'WPSEO_PREMIUM_VERSION' ) || class_exists( 'WPSEO_Premium', false );
			case 'srm':
				return class_exists( 'SRM_Redirect', false ) || defined( 'SRM_VERSION' );
		}
		return false;
	}
}
