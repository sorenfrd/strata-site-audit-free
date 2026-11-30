<?php

/**
 * Plugin kernel.
 *
 * @package Strata
 */
namespace Strata\Core;

defined( 'ABSPATH' ) || exit;
/**
 * Boots services and hooks.
 */
final class Plugin {
    /** @var Container|null */
    private static $container = null;

    /**
     * Boots the plugin once.
     *
     * @param string $file Main plugin file.
     */
    public static function boot( string $file ) : void {
        if ( null !== self::$container ) {
            return;
        }
        unset($file);
        self::$container = new Container();
        self::services( self::$container );
        self::hooks( self::$container );
    }

    /**
     * The shared container.
     */
    public static function container() : Container {
        if ( null === self::$container ) {
            self::boot( ( defined( 'STRATA_FILE' ) ? STRATA_FILE : __FILE__ ) );
        }
        return self::$container;
    }

    /**
     * Registers every service.
     *
     * @param Container $c Container.
     */
    private static function services( Container $c ) : void {
        $c->set( 'settings', static function () {
            return new Settings();
        } );
        $c->set( 'features', static function () {
            return new Features(array(Licensing::class, 'is_pro'));
        } );
        $repos = array(
            'scans'            => \Strata\Repository\ScanRepository::class,
            'queue'            => \Strata\Repository\QueueRepository::class,
            'assets'           => \Strata\Repository\AssetRepository::class,
            'findings'         => \Strata\Repository\FindingRepository::class,
            'links'            => \Strata\Repository\LinkRepository::class,
            'actions'          => \Strata\Repository\ActionRepository::class,
            'strata_redirects' => \Strata\Repository\StrataRedirectRepository::class,
        );
        foreach ( $repos as $id => $class ) {
            $c->set( $id, static function () use($class) {
                return new $class();
            } );
        }
        $c->set( 'elementor', static function () {
            return new \Strata\Adapters\Builder\ElementorAdapter();
        } );
        $c->set( 'code_adapters', static function ( Container $c ) {
            $el = $c->get( 'elementor' );
            $refs = new \Strata\Adapters\Builder\ElementorReferences();
            return array(
                new \Strata\Adapters\Code\ThemeFilesAdapter(),
                new \Strata\Adapters\Code\CustomizerCssAdapter(),
                new \Strata\Adapters\Code\WPCodeAdapter(),
                new \Strata\Adapters\Code\CodeSnippetsAdapter(),
                new \Strata\Adapters\Code\SimpleCustomCssJsAdapter(),
                new \Strata\Adapters\Code\ElementorCustomCodeAdapter(),
                new \Strata\Adapters\Code\ElementorCssAdapter($el, $refs),
                new \Strata\Adapters\Code\ElementorHtmlWidgetAdapter($el, $refs),
                new \Strata\Adapters\Code\AstraHooksAdapter()
            );
        } );
        $c->set( 'http_probe', static function ( Container $c ) {
            return new \Strata\Analysis\HttpProbe($c->get( 'settings' ));
        } );
        // Check again on an address of another site, as a plan checks it: fn( string $url ): ?array, or null when
        // no plan does. Set by the plan at boot; this plugin names none.
        $c->set( 'external_recheck', '__return_null' );
        $c->set( 'redirect_sources', static function () {
            return new \Strata\Adapters\Redirect\RedirectSources();
        } );
        $c->set( 'fixes', static function ( Container $c ) {
            $fixers = array(
                new \Strata\Fixes\Fixers\IgnoreFixer($c->get( 'findings' ), $c->get( 'scans' )),
                new \Strata\Fixes\Fixers\DisableSnippetFixer($c->get( 'code_adapters' ), $c->get( 'assets' )),
                new \Strata\Fixes\Fixers\TrashTemplateFixer($c->get( 'scans' ), $c->get( 'assets' )),
                new \Strata\Fixes\Fixers\TrashMediaFixer($c->get( 'scans' ), $c->get( 'assets' )),
                new \Strata\Fixes\Fixers\RemoveGlobalFixer($c->get( 'elementor' ), $c->get( 'scans' ), $c->get( 'assets' )),
                new \Strata\Fixes\Fixers\CreateRedirectFixer($c->get( 'redirect_sources' )),
                new \Strata\Fixes\Fixers\CollapseChainFixer($c->get( 'redirect_sources' )),
                new \Strata\Fixes\Fixers\ReplaceLinkFixer(),
                new \Strata\Fixes\Fixers\SetAltTextFixer(),
                new \Strata\Fixes\Fixers\RemoveShortcodeFixer(\Strata\Analysis\ShortcodeFinder::bundled()),
                new \Strata\Fixes\Fixers\RemoveCodeBlockFixer($c->get( 'code_adapters' )),
                new \Strata\Fixes\Fixers\RecheckFixer(new \Strata\Analysis\HttpProbe($c->get( 'settings' )), static function () use($c) {
                    return $c->get( 'external_recheck' );
                }),
                new \Strata\Fixes\Fixers\RemoveReferenceFixer(),
                new \Strata\Fixes\Fixers\RemoveWidgetFixer(),
                new \Strata\Fixes\Fixers\RemoveElementFixer(),
                new \Strata\Fixes\Fixers\RemoveBlockFixer()
            );
            // Plans add their own fixers here; anything that is not a Fixer is dropped.
            $fixers = array_filter( (array) apply_filters( 'strata_fixers', $fixers, $c ), static function ( $f ) {
                return $f instanceof \Strata\Contracts\Fixer;
            } );
            // After a fix that can be checked, one look at the live page (Fixes\LiveVerify). The site's own
            // answer to the last links scan says whether it can request its pages at all.
            $verify = static function (
                $fixer,
                \Strata\Domain\Finding $finding,
                array $args,
                \Strata\Domain\FixResult $result
            ) use($c) : ?array {
                if ( !$fixer instanceof \Strata\Contracts\VerifiableFixer ) {
                    return null;
                }
                $view = $c->get( 'scans' )->view();
                $links = ( null === $view ? null : $view->scan_for( 'links' ) );
                $scan = ( null === $links ? null : $c->get( 'scans' )->get( (int) $links ) );
                $loopback = ( is_array( $scan ) ? $scan['progress']['sources']['loopback'] ?? null : null );
                return ( new \Strata\Fixes\LiveVerify($c->get( 'http_probe' )) )->check(
                    $fixer,
                    $finding,
                    $args,
                    $result,
                    ( null === $loopback ? null : (string) $loopback )
                );
            };
            return new \Strata\Fixes\FixService(
                $c->get( 'findings' ),
                $c->get( 'actions' ),
                $fixers,
                $verify
            );
        } );
        // A recommendation offers a finding's own fix only while its fixer takes the finding.
        \Strata\Analysis\Recommendations::ask_offerable( static function ( \Strata\Domain\Finding $f, string $type ) use($c) : bool {
            $fixer = $c->get( 'fixes' )->fixer( $type );
            return !$fixer instanceof \Strata\Contracts\OfferableFixer || $fixer->offerable( $f );
        } );
        $c->set( 'media_trash', static function ( Container $c ) {
            return new \Strata\Fixes\MediaTrash($c->get( 'actions' ), $c->get( 'scans' ), $c->get( 'assets' ));
        } );
        $c->set( 'db_trash', static function () {
            return new \Strata\Repository\DbTrashRepository();
        } );
        $c->set( 'database_bin', static function ( Container $c ) {
            return new \Strata\Database\Bin($c->get( 'db_trash' ), $c->get( 'actions' ));
        } );
        $c->set( 'database_buildup', static function ( Container $c ) {
            return new \Strata\Database\BuildUp($c->get( 'actions' ));
        } );
        $c->set( 'jobs', static function () {
            return new \Strata\Engine\JobQueue();
        } );
        $c->set( 'modules', static function ( Container $c ) {
            $registry = new \Strata\Engine\ModuleRegistry();
            $scanners = apply_filters( 'strata_scanners', self::scanners( $c ), $c );
            foreach ( ( is_array( $scanners ) ? $scanners : array() ) as $scanner ) {
                if ( $scanner instanceof \Strata\Contracts\Scanner ) {
                    $registry->register( $scanner );
                }
            }
            return $registry;
        } );
        $c->set( 'context_factory', static function ( Container $c ) {
            return static function ( int $scan_id ) use($c) {
                $ctx = new \Strata\Domain\ScanContext(
                    $scan_id,
                    $c->get( 'settings' ),
                    $c->get( 'features' ),
                    $c->get( 'queue' ),
                    $c->get( 'assets' ),
                    $c->get( 'findings' ),
                    $c->get( 'links' )
                );
                // Modules this scan skips keep their latest results in earlier scans; readers can reach them through the context.
                $scan = $c->get( 'scans' )->get( $scan_id );
                $view = $c->get( 'scans' )->view();
                if ( $scan && $view ) {
                    $ctx->inherit( array_diff_key( $view->sources(), array_flip( array_filter( (array) $scan['modules'], 'is_string' ) ) ) );
                }
                return $ctx;
            };
        } );
        $c->set( 'runner', static function ( Container $c ) {
            return new \Strata\Engine\ScanRunner(
                $c->get( 'scans' ),
                $c->get( 'queue' ),
                $c->get( 'jobs' ),
                $c->get( 'modules' ),
                $c->get( 'context_factory' ),
                static function () use($c) {
                    return \Strata\Engine\Budget::from_settings( $c->get( 'settings' ), new \Strata\Engine\Clock() );
                }
            );
        } );
    }

    /**
     * REST controller classes.
     *
     * @return string[]
     */
    private static function controllers() : array {
        return array(
            \Strata\Rest\ScansController::class,
            \Strata\Rest\ModulesController::class,
            \Strata\Rest\EnvironmentController::class,
            \Strata\Rest\ThemeIntegrityController::class,
            \Strata\Rest\FixesController::class,
            \Strata\Rest\HealthController::class,
            \Strata\Rest\FindingsController::class,
            \Strata\Rest\InventoryController::class,
            \Strata\Rest\AssetFixController::class,
            \Strata\Rest\CodeUnitsController::class,
            \Strata\Rest\LinksController::class,
            \Strata\Rest\RedirectsController::class,
            \Strata\Rest\SettingsController::class,
            \Strata\Rest\ExportController::class,
            \Strata\Rest\LinkPlacesController::class,
            \Strata\Rest\TrashController::class,
            \Strata\Rest\DatabaseController::class
        );
    }

    /**
     * Free scanner instances in run order. Pro adds its scanners through the strata_scanners filter.
     *
     * @param Container $c Container.
     * @return \Strata\Contracts\Scanner[]
     */
    private static function scanners( Container $c ) : array {
        return array(
            new \Strata\Scanners\CodeInventoryScanner(
                $c->get( 'code_adapters' ),
                new \Strata\Analysis\PhpAnalyzer(),
                new \Strata\Analysis\TrackingDetector(),
                \Strata\Analysis\LibraryDetector::from_file( STRATA_DIR . 'data/libraries.json' )
            ),
            new \Strata\Scanners\BuilderInventoryScanner(
                $c->get( 'elementor' ),
                new \Strata\Adapters\Builder\ElementorReferences(),
                new \Strata\Analysis\ConditionMatcher(),
                new \Strata\Adapters\Builder\GutenbergAdapter(),
                $c->get( 'http_probe' )
            ),
            new \Strata\Scanners\ShortcodesScanner($c->get( 'http_probe' ), \Strata\Analysis\ShortcodeFinder::bundled()),
            new \Strata\Scanners\MediaScanner($c->get( 'code_adapters' )),
            new \Strata\Scanners\LinksScanner(
                $c->get( 'http_probe' ),
                new \Strata\Analysis\HtmlExtractor(),
                new \Strata\Scanners\LinkFindings($c->get( 'redirect_sources' ), new \Strata\Analysis\HttpProbe($c->get( 'settings' ))),
                new \Strata\Scanners\PageFacts(new \Strata\Analysis\PageInspector())
            ),
            new \Strata\Scanners\PagesScanner(),
            new \Strata\Scanners\CssAnalysisScanner(new \Strata\Analysis\CssAnalyzer()),
            new \Strata\Scanners\ConflictsScanner(\Strata\Analysis\SignatureMatcher::from_file( STRATA_DIR . 'data/signatures.json' ), (array) json_decode( (string) file_get_contents( STRATA_DIR . 'data/replacing-filters.json' ), true ))
        );
    }

    /**
     * Registers WordPress hooks.
     *
     * @param Container $c Container.
     */
    private static function hooks( Container $c ) : void {
        // Admin, cron and WP-CLI are known now; a REST request is only known once rest_api_init fires.
        Installer::upgrade_on_request();
        add_action( 'rest_api_init', array(Installer::class, 'upgrade_on_request'), 0 );
        \Strata\Frontend\RedirectHandler::register();
        add_filter(
            'wpmu_drop_tables',
            array(Installer::class, 'drop_tables'),
            10,
            2
        );
        add_action( 'admin_init', array(SiteSweep::class, 'on_admin_init') );
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
            \WP_CLI::add_command( 'strata', new \Strata\Cli\Command($c) );
        }
        if ( is_admin() ) {
            \Strata\Admin\Menu::register();
            \Strata\Admin\Assets::register( $c );
            \Strata\Admin\EditorJump::register();
            \Strata\Admin\LicenseHelp::register();
        }
        add_action( 'strata_scan_deleted', array(\Strata\Analysis\MediaIndex::class, 'forget') );
        add_action( 'admin_init', static function () use($c) {
            self::cleanup_free( $c );
        } );
        if ( function_exists( 'strata_fs' ) && strata_fs() ) {
        }
        add_action( 'rest_api_init', static function () use($c) {
            foreach ( self::controllers() as $class ) {
                ( new $class($c) )->register_routes();
            }
        } );
        ( new \Strata\Engine\ScanLog($c->get( 'actions' ), $c->get( 'scans' )) )->register();
        \Strata\Engine\Watchdog::register( $c );
        add_action( \Strata\Engine\JobQueue::HOOK, static function ( $scan_id ) use($c) {
            $c->get( 'runner' )->handle_job( $scan_id );
        } );
        add_action( \Strata\Engine\ScanRunner::PRUNE_HOOK, static function () use($c) {
            $c->get( 'runner' )->prune_due();
        } );
    }

    /**
     * Removes scheduled Pro scans left behind when Pro is no longer active.
     *
     * @param Container $c Container.
     */
    public static function cleanup_free( Container $c ) : void {
        if ( $c->get( 'features' )->is_pro() ) {
            return;
        }
        if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_unschedule_all_actions' ) && as_next_scheduled_action( 'strata_scheduled_scan' ) ) {
            as_unschedule_all_actions( 'strata_scheduled_scan', array(), 'strata' );
        }
    }

}
