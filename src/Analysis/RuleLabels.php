<?php
/**
 * Names of the kinds of finding.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * The plural name of each rule, as the Type filter on Issues lists it ("Leftover shortcodes"). Every rule of
 * Confidence::RULES has one (a unit test checks it); a rule without one reads as its id in words.
 */
final class RuleLabels {
	/**
	 * The label of one rule.
	 *
	 * @param string $rule Rule id.
	 */
	public static function of( string $rule ): string {
		$all = self::all();
		return $all[ $rule ] ?? self::words( $rule );
	}

	/**
	 * A rule id in words ("made-up-rule" reads "Made up rule"): the label of a rule all() does not name. Cheap,
	 * for a caller that holds all() already and needs only the fallback.
	 *
	 * @param string $rule Rule id.
	 */
	public static function words( string $rule ): string {
		return ucfirst( str_replace( '-', ' ', $rule ) );
	}

	/**
	 * Every label, by rule id. Built on each call so the strings are translated in the current locale.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		return array(
			// Links.
			'broken-internal-link'            => __( 'Broken internal links', 'strata-site-audit' ),
			'broken-asset'                    => __( 'Missing files', 'strata-site-audit' ),
			'redirect-loop'                   => __( 'Redirect loops', 'strata-site-audit' ),
			'redirect-chain'                  => __( 'Redirect chains', 'strata-site-audit' ),
			'redirect-to-404'                 => __( 'Redirects to broken pages', 'strata-site-audit' ),
			'redirect-shadowed'               => __( 'Redirects that never run', 'strata-site-audit' ),
			'http-link-on-https'              => __( 'Insecure http links', 'strata-site-audit' ),
			'broken-external-link'            => __( 'Broken external links', 'strata-site-audit' ),
			'duplicate-redirect'              => __( 'Duplicate redirects', 'strata-site-audit' ),
			'link-unchecked'                  => __( 'Unchecked links', 'strata-site-audit' ),
			'crawl-limit-reached'             => __( 'Crawl limits reached', 'strata-site-audit' ),
			'links-unreadable'                => __( 'Skipped link checks', 'strata-site-audit' ),
			// Page checks.
			'page-noindex'                    => __( 'Pages hidden from search engines', 'strata-site-audit' ),
			'canonical-other-host'            => __( 'Pages whose main address is another site', 'strata-site-audit' ),
			'title-missing'                   => __( 'Missing page titles', 'strata-site-audit' ),
			'title-duplicate'                 => __( 'Duplicate page titles', 'strata-site-audit' ),
			'html-lang-missing'               => __( 'Missing page languages', 'strata-site-audit' ),
			'link-no-text'                    => __( 'Links without a name', 'strata-site-audit' ),
			'button-no-text'                  => __( 'Buttons without a name', 'strata-site-audit' ),
			'field-no-label'                  => __( 'Form fields without a label', 'strata-site-audit' ),
			'search-engines-discouraged'      => __( 'Site hidden from search engines', 'strata-site-audit' ),
			// Builder data.
			'widget-from-inactive-plugin'     => __( 'Widgets from inactive plugins', 'strata-site-audit' ),
			'orphan-template-reference'       => __( 'References to deleted templates', 'strata-site-audit' ),
			'missing-block-type'              => __( 'Blocks with no active plugin', 'strata-site-audit' ),
			'unused-template'                 => __( 'Unused templates', 'strata-site-audit' ),
			'unused-global-color'             => __( 'Unused global colors', 'strata-site-audit' ),
			'unused-global-font'              => __( 'Unused global fonts', 'strata-site-audit' ),
			'theme-builder-condition-overlap' => __( 'Overlapping template conditions', 'strata-site-audit' ),
			'draft-only-usage'                => __( 'Items used only on unpublished content', 'strata-site-audit' ),
			'unused-reusable-block'           => __( 'Unused synced patterns', 'strata-site-audit' ),
			'unused-addon-plugin'             => __( 'Unused add-on plugins', 'strata-site-audit' ),
			'plugin-no-use-found'             => __( 'Plugins with no use found', 'strata-site-audit' ),
			// Shortcodes.
			'leftover-shortcode'              => __( 'Leftover shortcodes', 'strata-site-audit' ),
			// Code.
			'php-syntax-error'                => __( 'PHP syntax errors', 'strata-site-audit' ),
			'php-removed'                     => __( 'Code that breaks on newer PHP', 'strata-site-audit' ),
			'php-deprecated'                  => __( 'Code newer PHP warns about', 'strata-site-audit' ),
			'php-security'                    => __( 'PHP versions without security fixes', 'strata-site-audit' ),
			'risky-code'                      => __( 'Code worth reviewing', 'strata-site-audit' ),
			'deprecated-function'             => __( 'Deprecated WordPress functions', 'strata-site-audit' ),
			'disabled-snippet'                => __( 'Inactive snippets', 'strata-site-audit' ),
			'theme-file-modified-parent'      => __( 'Edited parent theme files', 'strata-site-audit' ),
			// CSS.
			'invalid-css'                     => __( 'CSS syntax errors', 'strata-site-audit' ),
			'important-heavy'                 => __( 'Heavy use of !important', 'strata-site-audit' ),
			'duplicate-rule'                  => __( 'Repeated CSS rules', 'strata-site-audit' ),
			'overridden-declaration'          => __( 'Overridden CSS declarations', 'strata-site-audit' ),
			'dead-selector'                   => __( 'Unused CSS selectors', 'strata-site-audit' ),
			// Conflicts.
			'same-hook-competing'             => __( 'Hooks set by several sources', 'strata-site-audit' ),
			'hook-removed-elsewhere'          => __( 'Hooks removed elsewhere', 'strata-site-audit' ),
			'duplicate-definition'            => __( 'Duplicate definitions', 'strata-site-audit' ),
			'duplicate-tracking'              => __( 'Duplicate tracking tags', 'strata-site-audit' ),
			'duplicate-library'               => __( 'Libraries loaded twice', 'strata-site-audit' ),
			'redundant-snippet'               => __( 'Redundant snippets', 'strata-site-audit' ),
			'css-cross-source-fight'          => __( 'CSS set in several places', 'strata-site-audit' ),
			'enqueue-dequeue-fight'           => __( 'Assets loaded and removed', 'strata-site-audit' ),
			// Media.
			'unused-media'                    => __( 'Unused media', 'strata-site-audit' ),
			'oversized-image'                 => __( 'Large images', 'strata-site-audit' ),
			'missing-alt'                     => __( 'Images without alt text', 'strata-site-audit' ),
			'duplicate-media'                 => __( 'Duplicate media', 'strata-site-audit' ),
			'unread-media-css'                => __( 'Unused files not listed', 'strata-site-audit' ),
			// Strata could not read the item.
			'scan-error'                      => __( 'Scan errors', 'strata-site-audit' ),
		);
	}
}
