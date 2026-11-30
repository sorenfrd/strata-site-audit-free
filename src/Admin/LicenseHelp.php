<?php
/**
 * "Have a license key?" help for the free edition.
 *
 * @package Strata
 */

namespace Strata\Admin;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Capabilities;
use Strata\Core\Plugin;

/**
 * The Freemius SDK adds its Activate License link to the Pro edition only, so in the free edition a key has
 * nowhere to go. This says where Pro comes from: a few lines on Settings (assets/admin/screens/settings.js)
 * and a link on the plugin's row of the Plugins screen.
 */
final class LicenseHelp {
	/** Where the row link lands: Settings, scrolled to the help. */
	const ROUTE = 'admin.php?page=strata#settings?show=license';

	/**
	 * Hooks the Plugins screen row link.
	 */
	public static function register(): void {
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
	}

	/**
	 * Whether the SDK runs as the free edition. Freemius builds that edition with is_premium set to false;
	 * the Pro edition (and this repository) say true. Without the SDK there is no key to use.
	 *
	 * @param object|null $fs The SDK instance, or null without it.
	 */
	public static function free_edition( $fs ): bool {
		return is_object( $fs ) && method_exists( $fs, 'is_premium' ) && ! $fs->is_premium();
	}

	/**
	 * Whether the help shows: the free edition, with Pro not running.
	 */
	public static function applies(): bool {
		if ( Plugin::container()->get( 'features' )->is_pro() ) {
			return false;
		}
		$fs = function_exists( 'strata_fs' ) ? strata_fs() : null;
		/**
		 * Filters whether the "Have a license key?" help shows (Settings and the Plugins screen row).
		 * It never shows while Pro runs, whatever this returns.
		 *
		 * @param bool $show True in the free edition of the plugin.
		 */
		return (bool) apply_filters( 'strata_license_help', self::free_edition( $fs ) );
	}

	/**
	 * Adds the link to the plugin's row on the Plugins screen. Not in the network admin: the help is on a
	 * site's Settings, which the network Plugins screen is not part of.
	 *
	 * @param mixed  $links Row links.
	 * @param string $file  Plugin file of the row.
	 * @return mixed
	 */
	public static function row_meta( $links, $file ) {
		if ( is_network_admin() ) {
			return $links;
		}
		if ( ! is_array( $links ) || plugin_basename( STRATA_FILE ) !== $file || ! current_user_can( Capabilities::MANAGE ) || ! self::applies() ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( admin_url( self::ROUTE ) ) . '">' . esc_html__( 'Have a license key?', 'strata-site-audit' ) . '</a>';
		return $links;
	}
}
