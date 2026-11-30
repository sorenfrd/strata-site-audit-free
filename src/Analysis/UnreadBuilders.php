<?php
/**
 * Page builders that keep their pages where Strata does not read them.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Strata reads post content, block markup, Elementor data and site settings. These builders keep a page in
 * post meta or tables of their own, in a form Strata does not read. On a site that runs one, a file, a
 * template or a plugin that only a builder page uses can look unused. So nothing that removes a file runs
 * there (see LiveMediaUse::held()), and the plugin usage check is skipped.
 *
 * One list for every builder, also for the two (Beaver Builder, SiteOrigin) that write a page's HTML to post
 * content as well and so are mostly read: holding back a little too often costs a click in the Media Library,
 * and a deleted file that a page showed costs the page.
 */
final class UnreadBuilders {
	/** Plugin directory => name. */
	const PLUGINS = array(
		'bb-plugin'                   => 'Beaver Builder',
		'beaver-builder-lite-version' => 'Beaver Builder',
		'siteorigin-panels'           => 'SiteOrigin Page Builder',
		'oxygen'                      => 'Oxygen',
		'breakdance'                  => 'Breakdance',
		'brizy'                       => 'Brizy',
		'thrive-visual-editor'        => 'Thrive Architect',
		'cornerstone'                 => 'Cornerstone',
	);

	/** Theme directory (the parent theme) => name. */
	const THEMES = array(
		'bricks' => 'Bricks',
	);

	/**
	 * Names of the builders of this kind that are active now: active plugins (of the site and of its network)
	 * and the theme. Empty on most sites. No query of its own: the options it reads are loaded with the page.
	 *
	 * @return string[]
	 */
	public static function active(): array {
		$names = array();
		$files = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $files as $basename ) {
			$dir = false === strpos( (string) $basename, '/' ) ? (string) preg_replace( '/\.php$/', '', (string) $basename ) : (string) strtok( (string) $basename, '/' );
			if ( isset( self::PLUGINS[ $dir ] ) ) {
				$names[] = self::PLUGINS[ $dir ];
			}
		}
		$theme = (string) get_template();
		if ( isset( self::THEMES[ $theme ] ) ) {
			$names[] = self::THEMES[ $theme ];
		}
		/**
		 * Names of the active page builders whose pages Strata cannot read. Add a name to hold back the trash on
		 * a site that runs another such builder.
		 *
		 * @param string[] $names Names.
		 */
		$filtered = apply_filters( 'strata_unread_builders', array_values( array_unique( $names ) ) );
		return is_array( $filtered ) ? array_values( array_unique( array_filter( array_map( 'strval', $filtered ) ) ) ) : array();
	}

	/**
	 * Why no file is moved to the trash or deleted here.
	 *
	 * @param string[] $names Names from active().
	 */
	public static function message( array $names ): string {
		$list = implode( ', ', $names );
		return sprintf(
			/* translators: 1: page builder name, or several with commas. 2: the same. */
			__( 'This site uses %1$s, which keeps its pages where Strata cannot read them, so a file one of those pages shows can look unused. Strata does not move files to the trash or delete them on this site. Check the file in %2$s, then delete it in the Media Library.', 'strata-site-audit' ),
			$list,
			$list
		);
	}
}
