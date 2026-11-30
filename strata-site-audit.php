<?php
/**
 * Plugin Name:       Strata Site Audit
 * Plugin URI:        https://stratasiteaudit.com
 * Description:       Maps every Elementor asset, theme file, CSS rule and code snippet on your site, finds broken links and redirects, flags conflicting code, and fixes what it safely can with one-click undo.
 * Version:           1.2.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Soren Ford
 * Author URI:        https://sorenford.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       strata-site-audit
 * Domain Path:       /languages
  *
 * @package Strata
 */

defined( 'ABSPATH' ) || exit;

// Free to premium handover: when the other edition is already loaded, only tell
// Freemius which copy is the active one, then stop.
if ( function_exists( 'strata_fs' ) ) {
	if ( strata_fs() ) {
		strata_fs()->set_basename( false, __FILE__ );
	}
	return;
}

define( 'STRATA_VERSION', '1.2.2' );
define( 'STRATA_FILE', __FILE__ );
define( 'STRATA_DIR', plugin_dir_path( __FILE__ ) );
define( 'STRATA_URL', plugin_dir_url( __FILE__ ) );

if ( file_exists( STRATA_DIR . 'vendor/autoload.php' ) ) {
	require_once STRATA_DIR . 'vendor/autoload.php';
}
if ( file_exists( STRATA_DIR . 'lib/action-scheduler/action-scheduler.php' ) ) {
	require_once STRATA_DIR . 'lib/action-scheduler/action-scheduler.php';
}

register_activation_hook( __FILE__, array( \Strata\Core\Installer::class, 'install' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( \Strata\Core\Plugin::class ) ) {
			\Strata\Core\Plugin::boot( STRATA_FILE );
		}
	},
	5
);

// Not always true at runtime: another copy of the plugin may have declared strata_fs() first.
if ( ! function_exists( 'strata_fs' ) ) { // @phpstan-ignore booleanNot.alwaysTrue
	/**
	 * Freemius instance, or null in the unconfigured free edition.
	 *
	 * @return object|null
	 */
	function strata_fs() {
		return \Strata\Core\Licensing::boot();
	}
}

// The SDK must load while this file is included (not on plugins_loaded), so its
// activation hook registers and a fresh install is recorded as one.
strata_fs();

// Uninstall goes through Freemius so it learns the install is gone; without the
// SDK (keys empty) WordPress calls the installer directly.
if ( strata_fs() ) {
	strata_fs()->add_action( 'after_uninstall', array( \Strata\Core\Installer::class, 'uninstall' ) );
} else {
	register_uninstall_hook( __FILE__, array( \Strata\Core\Installer::class, 'uninstall' ) );
}
