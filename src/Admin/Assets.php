<?php
/**
 * Admin assets.
 *
 * @package Strata
 */

namespace Strata\Admin;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Container;
use Strata\Core\Features;

/**
 * Enqueues the no-build admin app only on the Strata page.
 */
final class Assets {
	const HOOK = 'toplevel_page_strata';

	/** The Freemius pricing page, Strata > Upgrade: the SDK's submenu "pricing" under the Strata menu. */
	const PRICING_HOOK = 'strata_page_strata-pricing';

	/** The one script of ours on that page (its stylesheet goes through the SDK's pricing/css_path filter). */
	const PRICING_HANDLE = 'strata-pricing';

	/** The Freemius account page, Strata > Account: the SDK's submenu "account" under the Strata menu. */
	const ACCOUNT_HOOK = 'strata_page_strata-account';

	/** Strata's stylesheet for that page. */
	const ACCOUNT_HANDLE = 'strata-account';

	/** @var Container|null */
	private static $container = null;

	/**
	 * Hooks enqueueing. Features are read from the container at enqueue time.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		self::$container = $c;
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Current features, or null before register().
	 */
	private static function features(): ?Features {
		return self::$container ? self::$container->get( 'features' ) : null;
	}

	/**
	 * Where the Pro notes send a free user, or '' when Freemius is not loaded.
	 */
	private static function upgrade_url(): string {
		if ( ! function_exists( 'strata_fs' ) || ! strata_fs() || ! method_exists( strata_fs(), 'get_upgrade_url' ) ) {
			return '';
		}
		return (string) strata_fs()->get_upgrade_url();
	}

	/**
	 * Script files in load order, relative to assets/admin. Pro scripts load before app.js, only on Pro.
	 *
	 * @param bool $pro Whether Pro is active.
	 * @return string[]
	 */
	public static function scripts( bool $pro = false ): array {
		$base  = STRATA_DIR . 'assets/admin/';
		$dirs  = array( 'components', 'screens' );
		$files = array( 'core.js' );
		if ( $pro && is_dir( $base . 'pro' ) ) {
			$dirs[] = 'pro';
		}
		foreach ( $dirs as $dir ) {
			$found = glob( $base . $dir . '/*.js' );
			$found = $found ? $found : array();
			sort( $found );
			foreach ( $found as $path ) {
				$files[] = $dir . '/' . basename( $path );
			}
		}
		$files[] = 'app.js';
		return $files;
	}

	/**
	 * Cache-busting version for every admin asset: the plugin version plus a hash of the
	 * modification times of all admin files, so an edit to any screen, component or the
	 * stylesheet reaches the browser without a plugin version bump.
	 */
	public static function version(): string {
		$times = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( STRATA_DIR . 'assets/admin', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( in_array( $file->getExtension(), array( 'js', 'css' ), true ) ) {
				$times[ $file->getPathname() ] = (int) $file->getMTime();
			}
		}
		ksort( $times );
		return STRATA_VERSION . '-' . substr( md5( wp_json_encode( $times ) ), 0, 10 );
	}

	/**
	 * The pricing page: Freemius's app prints the plan's feature list under every tier, since the four tiers
	 * are one plan in four sizes. The script gathers it into one section below the cards.
	 */
	private static function enqueue_pricing(): void {
		wp_enqueue_script( self::PRICING_HANDLE, STRATA_URL . 'assets/admin/pricing.js', array(), self::version(), true );
		wp_set_script_translations( self::PRICING_HANDLE, 'strata-site-audit', STRATA_DIR . 'languages' );
		wp_add_inline_script(
			self::PRICING_HANDLE,
			'window.strataPricing = ' . wp_json_encode(
				array(
					'heading' => __( 'Everything in Pro, whichever size you choose', 'strata-site-audit' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueues on the Strata page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( self::PRICING_HOOK === $hook ) {
			self::enqueue_pricing();
			return;
		}
		if ( self::ACCOUNT_HOOK === $hook ) {
			// The SDK draws the account page itself, with its own stylesheet: this one sits on top of it.
			wp_enqueue_style( self::ACCOUNT_HANDLE, STRATA_URL . 'assets/admin/account.css', array(), self::version() );
			return;
		}
		if ( self::HOOK !== $hook ) {
			return;
		}
		$ver = self::version();
		wp_enqueue_style( 'strata-admin', STRATA_URL . 'assets/admin/app.css', array( 'wp-components' ), $ver );
		wp_enqueue_script( 'strata-htm', STRATA_URL . 'assets/vendor/htm.js', array(), '3.0.1', true );
		$prev     = array( 'strata-htm', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-url' );
		$features = self::features();
		$pro      = $features ? $features->is_pro() : false;
		if ( $pro ) {
			// The Pro report logo picker uses the media modal.
			wp_enqueue_media();
		}
		foreach ( self::scripts( $pro ) as $file ) {
			$handle = 'strata-' . str_replace( array( '/', '.js' ), array( '-', '' ), $file );
			wp_enqueue_script( $handle, STRATA_URL . 'assets/admin/' . $file, $prev, $ver, true );
			// Translations load per script file, so every file needs its own call.
			wp_set_script_translations( $handle, 'strata-site-audit', STRATA_DIR . 'languages' );
			$prev = array( $handle );
			if ( 'core.js' === $file ) {
				wp_add_inline_script(
					$handle,
					'window.strataBoot = ' . wp_json_encode(
						array(
							'version'       => STRATA_VERSION,
							'isPro'         => $pro,
							'restNamespace' => 'strata/v1',
							'adminUrl'      => admin_url(),
							'siteUrl'       => home_url( '/' ),
							'freeCrawl'     => Features::FREE_CRAWL_LIMIT,
							// For the mail a person can write about a finding that is wrong (findings.js, wrongMail()).
							'wp'            => (string) get_bloginfo( 'version' ),
							'php'           => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
							'supportEmail'  => 'support@stratasiteaudit.com',
							'upgradeUrl'    => $pro ? '' : self::upgrade_url(),
							// The free edition's "Have a license key?" help on Settings (LicenseHelp).
							'licenseHelp'   => ! $pro && LicenseHelp::applies(),
						)
					) . ';',
					'before'
				);
			}
		}
	}
}
