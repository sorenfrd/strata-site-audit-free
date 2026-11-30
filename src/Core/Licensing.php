<?php

/**
 * Freemius bootstrap.
 *
 * @package Strata
 */
namespace Strata\Core;

defined( 'ABSPATH' ) || exit;
/**
 * Loads the Freemius SDK only when product credentials exist.
 */
final class Licensing {
    /** @var object|null */
    private static $fs = null;

    /** @var bool */
    private static $booted = false;

    /**
     * Initializes Freemius once. Returns null in the unconfigured free edition.
     *
     * @return object|null
     */
    public static function boot() {
        if ( self::$booted ) {
            return self::$fs;
        }
        self::$booted = true;
        $config = (require STRATA_DIR . 'config/freemius.php');
        $id = ( defined( 'STRATA_FS_ID' ) ? (string) STRATA_FS_ID : (string) ($config['id'] ?? '') );
        $key = ( defined( 'STRATA_FS_PUBLIC_KEY' ) ? (string) STRATA_FS_PUBLIC_KEY : (string) ($config['public_key'] ?? '') );
        if ( '' === $id || '' === $key || !file_exists( STRATA_DIR . 'vendor/freemius/start.php' ) ) {
            return null;
        }
        require_once STRATA_DIR . 'vendor/freemius/start.php';
        self::$fs = fs_dynamic_init( array(
            'id'               => $id,
            'slug'             => (string) ($config['slug'] ?? 'strata-site-audit'),
            'type'             => 'plugin',
            'public_key'       => $key,
            'is_premium'       => false,
            'premium_suffix'   => 'Pro',
            'has_addons'       => false,
            'has_paid_plans'   => true,
            'is_org_compliant' => true,
            'trial'            => array(
                'days'               => 7,
                'is_require_payment' => false,
            ),
            'menu'             => array(
                'slug'    => 'strata',
                'support' => false,
            ),
            'is_live'          => true,
        ) );
        self::$fs->add_filter( 'plugin_icon', static function () {
            return STRATA_DIR . 'assets/brand/icon-256x256.png';
        } );
        // The Freemius pricing page (Strata > Upgrade) in Strata's design, with yearly prices as on the website.
        self::$fs->add_filter( 'pricing/css_path', static function () {
            return STRATA_DIR . 'assets/admin/pricing.css';
        } );
        self::$fs->add_filter( 'pricing/show_annual_in_monthly', '__return_false' );
        // The SDK enqueues that sheet with no version, so a browser would keep the old copy across updates.
        add_filter(
            'style_loader_src',
            static function ( $src, $handle ) {
                return ( 'freemius-pricing' === $handle && is_string( $src ) ? add_query_arg( 'ver', \Strata\Admin\Assets::version(), $src ) : $src );
            },
            10,
            2
        );
        do_action( 'strata_fs_loaded' );
        return self::$fs;
    }

    /**
     * Whether a paying Pro license is active.
     */
    public static function is_pro() : bool {
        return self::allows( self::boot() );
    }

    /**
     * Whether the SDK says Pro runs here: this is the premium edition, and a trial or a licence is active.
     * The free edition holds no Pro code, so a trial or licence started in it is not Pro until the premium
     * edition is installed (the SDK's can_use_premium_code() alone is true for both editions).
     *
     * @internal
     * @param object|null $fs The SDK instance, or null without it.
     */
    public static function allows( $fs ) : bool {
        if ( !is_object( $fs ) || !method_exists( $fs, 'can_use_premium_code' ) ) {
            return false;
        }
        if ( method_exists( $fs, 'is_premium' ) && !$fs->is_premium() ) {
            return false;
        }
        return (bool) $fs->can_use_premium_code();
    }

}
