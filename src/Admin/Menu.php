<?php
/**
 * Admin menu.
 *
 * @package Strata
 */

namespace Strata\Admin;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Capabilities;

/**
 * Registers the Strata admin page.
 */
final class Menu {
	const SLUG = 'strata';

	/**
	 * Hooks the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add' ) );
	}

	/**
	 * Adds the top-level page.
	 */
	public static function add(): void {
		add_menu_page(
			__( 'Strata', 'strata-site-audit' ),
			__( 'Strata', 'strata-site-audit' ),
			Capabilities::MANAGE,
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-analytics',
			81
		);
	}

	/**
	 * Mount point for the app.
	 */
	public static function render(): void {
		echo '<div class="wrap strata-wrap"><div id="strata-app" class="strata"><p class="strata-loading">' . esc_html__( 'Loading Strata...', 'strata-site-audit' ) . '</p></div></div>';
	}
}
