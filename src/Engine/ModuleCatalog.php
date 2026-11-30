<?php
/**
 * Names and descriptions of the audit areas, for the scan picker.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Every module Strata can run, in run order, whether or not the current plan includes it.
 */
final class ModuleCatalog {
	/**
	 * Modules that exist only in Pro.
	 */
	const PRO = array( 'addon-usage', 'external-links', 'dead-selectors' );

	/**
	 * Modules that run alongside another when they are registered: module => companion modules.
	 * A scan of the links also checks the external links and the crawled pages, so one scan leaves one
	 * complete picture of the links area. A companion that is not registered (Free) is simply left out.
	 */
	const COMPANIONS = array(
		'links' => array( 'external-links', 'pages' ),
	);

	/**
	 * Findings that a Pro module stores under the scanner id of the Free module it extends:
	 * rule id => array( owning module, scanner id the rows carry ).
	 *
	 * Contract: every rule a module writes under another scanner id must be registered here. Readers
	 * choose each row's scan by its owning module through the view, so an unregistered rule is read from
	 * the scanner module's scan instead and goes missing or stale after a partial scan.
	 */
	const RULE_OWNERS = array(
		'broken-external-link' => array( 'external-links', 'links' ),
		'dead-selector'        => array( 'dead-selectors', 'css-analysis' ),
		'unused-addon-plugin'  => array( 'addon-usage', 'builder-inventory' ),
		'plugin-no-use-found'  => array( 'addon-usage', 'builder-inventory' ),
		'inactive-plugin'      => array( 'addon-usage', 'builder-inventory' ),
	);

	/**
	 * Label and description per module, in run order.
	 *
	 * @return array<string,array{requires:string[],label:string,description:string}>
	 */
	public static function all(): array {
		return array(
			'code-inventory'    => array(
				'requires'    => array(),
				'label'       => __( 'Code', 'strata-site-audit' ),
				'description' => __( 'Theme files, snippets and page builder code: what each one hooks into, loads and tracks, and what newer PHP versions break.', 'strata-site-audit' ),
			),
			'builder-inventory' => array(
				'requires'    => array(),
				'label'       => __( 'Builder', 'strata-site-audit' ),
				'description' => __( 'Every widget and block in use, and the templates and global styles behind them.', 'strata-site-audit' ),
			),
			'shortcodes'        => array(
				'requires'    => array(),
				'label'       => __( 'Shortcodes', 'strata-site-audit' ),
				'description' => __( 'Shortcodes left in content after the plugin that provided them was removed.', 'strata-site-audit' ),
			),
			'addon-usage'       => array(
				'requires'    => array( 'code-inventory', 'builder-inventory', 'shortcodes' ),
				'label'       => __( 'Plugin usage', 'strata-site-audit' ),
				'description' => __( 'Active plugins with no use found, and inactive plugins left installed.', 'strata-site-audit' ),
			),
			'media'             => array(
				'requires'    => array( 'code-inventory' ),
				'label'       => __( 'Media', 'strata-site-audit' ),
				'description' => __( 'Oversized images, missing alt text, likely unused files and exact duplicates.', 'strata-site-audit' ),
			),
			'links'             => array(
				'requires'    => array(),
				'label'       => __( 'Links', 'strata-site-audit' ),
				'description' => __( 'Crawls the site and checks every internal link and redirect.', 'strata-site-audit' ),
			),
			'external-links'    => array(
				'requires'    => array( 'links' ),
				'label'       => __( 'External links', 'strata-site-audit' ),
				'description' => __( 'Checks links that point to other sites.', 'strata-site-audit' ),
			),
			'pages'             => array(
				'requires'    => array( 'links' ),
				'label'       => __( 'Page checks', 'strata-site-audit' ),
				'description' => __( 'Search engine settings, page titles and unlabelled links, buttons and fields on the crawled pages.', 'strata-site-audit' ),
			),
			'css-analysis'      => array(
				'requires'    => array( 'code-inventory' ),
				'label'       => __( 'CSS', 'strata-site-audit' ),
				'description' => __( 'Parses custom CSS for errors, overrides, !important and duplicated rules.', 'strata-site-audit' ),
			),
			'dead-selectors'    => array(
				'requires'    => array( 'css-analysis', 'links' ),
				'label'       => __( 'Unused selectors', 'strata-site-audit' ),
				'description' => __( 'CSS selectors that no sampled page matches.', 'strata-site-audit' ),
			),
			'conflicts'         => array(
				'requires'    => array( 'code-inventory' ),
				'label'       => __( 'Conflicts', 'strata-site-audit' ),
				'description' => __( 'Code that redefines the same hooks, functions or settings as other code.', 'strata-site-audit' ),
			),
		);
	}

	/**
	 * Modules the given one reads from.
	 *
	 * @param string $id Module id.
	 * @return string[]
	 */
	public static function requires( string $id ): array {
		return self::all()[ $id ]['requires'] ?? array();
	}

	/**
	 * Modules that run alongside the given one when they are registered.
	 *
	 * @param string $id Module id.
	 * @return string[]
	 */
	public static function companions( string $id ): array {
		return self::COMPANIONS[ $id ] ?? array();
	}

	/**
	 * Every module whose results the given one is built on, nearest first: the modules it requires, the
	 * module it is a companion of, and whatever those read in turn. When one of them is incomplete in a scan,
	 * so is the given module.
	 *
	 * @param string $id Module id.
	 * @return string[]
	 */
	public static function reads( string $id ): array {
		$all   = self::all();
		$seen  = array( $id => true );
		$out   = array();
		$queue = array( $id );
		while ( array() !== $queue ) {
			$module = (string) array_shift( $queue );
			$from   = $all[ $module ]['requires'] ?? array();
			foreach ( self::COMPANIONS as $lead => $companions ) {
				if ( in_array( $module, $companions, true ) ) {
					$from[] = (string) $lead;
				}
			}
			foreach ( $from as $source ) {
				if ( ! isset( $seen[ $source ] ) ) {
					$seen[ $source ] = true;
					$out[]           = $source;
					$queue[]         = $source;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a module ships only in Pro.
	 *
	 * @param string $id Module id.
	 */
	public static function is_pro( string $id ): bool {
		return in_array( $id, self::PRO, true );
	}

	/**
	 * Asset kinds each module writes. A kind has exactly one owner; the `link` assets are the links
	 * found inside builder content, so the builder inventory owns them, not the links crawl.
	 *
	 * @return array<string,string[]>
	 */
	private static function kind_map(): array {
		return array(
			'code-inventory'    => array( 'code_unit', 'code_source' ),
			'builder-inventory' => array( 'widget_type', 'block', 'reusable_block', 'template', 'popup', 'global_color', 'global_font', 'custom_html', 'link' ),
			'shortcodes'        => array( 'shortcode' ),
			'links'             => array( 'sitemap', 'page', 'page_issue' ),
			'media'             => array( 'media', 'media_theme' ),
			'css-analysis'      => array( 'css_rules', 'css_pass' ),
		);
	}

	/**
	 * Asset kinds the given module writes, empty when it writes none or is unknown.
	 *
	 * @param string $module Module id.
	 * @return string[]
	 */
	public static function asset_kinds( string $module ): array {
		return self::kind_map()[ $module ] ?? array();
	}

	/**
	 * The module that writes an asset kind, or null for an unknown kind.
	 *
	 * @param string $kind Asset kind.
	 */
	public static function module_of_kind( string $kind ): ?string {
		foreach ( self::kind_map() as $module => $kinds ) {
			if ( in_array( $kind, $kinds, true ) ) {
				return $module;
			}
		}
		return null;
	}

	/**
	 * The module whose scan holds a finding: the module that owns its rule when the finding carries that
	 * rule under the expected scanner id, otherwise the scanner id itself.
	 *
	 * @param string $scanner Scanner id on the finding.
	 * @param string $rule    Rule id on the finding.
	 */
	public static function module_of_finding( string $scanner, string $rule ): string {
		$owner = self::RULE_OWNERS[ $rule ] ?? null;
		return null !== $owner && $owner[1] === $scanner ? $owner[0] : $scanner;
	}

	/**
	 * Rule ids a module owns although its rows carry another scanner id.
	 *
	 * @param string $module Module id.
	 * @return string[]
	 */
	public static function rules_of( string $module ): array {
		$out = array();
		foreach ( self::RULE_OWNERS as $rule => $owner ) {
			if ( $owner[0] === $module ) {
				$out[] = (string) $rule;
			}
		}
		return $out;
	}

	/**
	 * Rule ids stored under a scanner id that belong to another module.
	 *
	 * @param string $scanner Scanner id.
	 * @return string[]
	 */
	public static function rules_owned_elsewhere( string $scanner ): array {
		$out = array();
		foreach ( self::RULE_OWNERS as $rule => $owner ) {
			if ( $owner[1] === $scanner ) {
				$out[] = (string) $rule;
			}
		}
		return $out;
	}

	/**
	 * The scanner id that a module's own-rule findings are stored under, or null when the module has none.
	 *
	 * @param string $module Module id.
	 */
	public static function scanner_of_rule_owner( string $module ): ?string {
		foreach ( self::RULE_OWNERS as $owner ) {
			if ( $owner[0] === $module ) {
				return $owner[1];
			}
		}
		return null;
	}
}
