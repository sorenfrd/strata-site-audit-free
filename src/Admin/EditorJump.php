<?php
/**
 * Opens a code editor at the exact lines a finding names.
 *
 * @package Strata
 */

namespace Strata\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * "Open at lines 27-98": url() adds strata_line and strata_end to the edit screen of the code's own editor
 * (the Theme or Plugin File Editor, Simple Custom CSS and JS, Code Snippets, WPCode, the Customizer's
 * Additional CSS, Elementor custom code and Astra custom layouts). On that screen, and only when those args
 * are there, enqueue() loads a small script that waits for the editor's CodeMirror, scrolls the lines into
 * view, selects and marks them and focuses the editor, or selects them in a plain textarea. Editors Strata
 * cannot target (Elementor's panel CSS, the HTML widget) get no link: the drawer shows the lines and Copy.
 */
final class EditorJump {
	/** Script handle. */
	const HANDLE = 'strata-editor-jump';

	/** Query args. */
	const LINE = 'strata_line';
	const END  = 'strata_end';

	/**
	 * Each source whose editor can be targeted, with the admin screen its edit link must open: a file name,
	 * and for admin.php the page, for post.php the action.
	 */
	const SCREENS = array(
		'theme'                 => array( 'theme-editor.php', '' ),
		'plugin'                => array( 'plugin-editor.php', '' ),
		'simple-css-js'         => array( 'post.php', 'edit' ),
		'elementor-custom-code' => array( 'post.php', 'edit' ),
		'astra-hooks'           => array( 'post.php', 'edit' ),
		'code-snippets'         => array( 'admin.php', 'edit-snippet' ),
		'wpcode'                => array( 'admin.php', 'wpcode-snippet-manager' ),
		'customizer'            => array( 'customize.php', '' ),
	);

	/** Post types whose post.php screen holds a code editor. */
	const POST_TYPES = array( 'custom-css-js', 'elementor_snippet', 'astra-advanced-hook' );

	/**
	 * Hooks the script onto the editor screens.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action(
			'customize_controls_enqueue_scripts',
			static function () {
				self::enqueue( 'customize.php' );
			}
		);
	}

	/**
	 * The edit link with the lines to open at, or null when this editor cannot be targeted, the link does not
	 * open its edit screen on this site, or (for theme and plugin files) the site turns the file editor off or
	 * the person may not use it.
	 *
	 * @param string      $source   Code source id, the part of a unit id before the colon.
	 * @param string|null $edit_url The unit's edit link.
	 * @param int         $start    First line.
	 * @param int         $end      Last line; 0 for $start alone.
	 */
	public static function url( string $source, ?string $edit_url, int $start, int $end = 0 ): ?string {
		$end = $end > 0 ? $end : $start;
		if ( $start > $end ) {
			list( $start, $end ) = array( $end, $start );
		}
		if ( $start <= 0 || null === $edit_url || '' === $edit_url || ! isset( self::SCREENS[ $source ] ) ) {
			return null;
		}
		if ( ! self::opens_screen( $edit_url, self::SCREENS[ $source ] ) ) {
			return null;
		}
		if ( self::closed( $source ) ) {
			return null;
		}
		return add_query_arg(
			array(
				self::LINE => $start,
				self::END  => $end,
			),
			$edit_url
		);
	}

	/**
	 * Whether the code of a source lives in the Theme or Plugin File Editor and that editor is off or closed to
	 * the person, so no link to it should be shown.
	 *
	 * @param string $source Code source id.
	 */
	public static function closed( string $source ): bool {
		if ( 'theme' === $source ) {
			return ! self::file_editor( 'edit_themes' );
		}
		return 'plugin' === $source && ! self::file_editor( 'edit_plugins' );
	}

	/**
	 * Whether the Theme or Plugin File Editor is on and the person may use it.
	 *
	 * @param string $cap edit_themes or edit_plugins.
	 */
	private static function file_editor( string $cap ): bool {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return false;
		}
		return wp_is_file_mod_allowed( 'capability_' . $cap ) && current_user_can( $cap );
	}

	/**
	 * Whether a link opens the given admin screen of this site.
	 *
	 * @param string            $url    Link.
	 * @param array{0:string,1:string} $screen File, and the page (admin.php) or action (post.php) it needs.
	 */
	private static function opens_screen( string $url, array $screen ): bool {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$admin = array( (string) wp_parse_url( admin_url(), PHP_URL_PATH ), (string) wp_parse_url( network_admin_url(), PHP_URL_PATH ) );
		$hosts = array( (string) wp_parse_url( admin_url(), PHP_URL_HOST ), (string) wp_parse_url( network_admin_url(), PHP_URL_HOST ) );
		if ( ! in_array( (string) wp_parse_url( $url, PHP_URL_HOST ), $hosts, true ) ) {
			return false;
		}
		$ok = false;
		foreach ( $admin as $base ) {
			$ok = $ok || trailingslashit( $base ) . $screen[0] === $path;
		}
		if ( ! $ok ) {
			return false;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		if ( 'admin.php' === $screen[0] ) {
			return ( $query['page'] ?? '' ) === $screen[1];
		}
		if ( 'post.php' === $screen[0] ) {
			return ( $query['action'] ?? '' ) === $screen[1] && (int) ( $query['post'] ?? 0 ) > 0;
		}
		return true;
	}

	/**
	 * The lines asked for on this request, or null.
	 *
	 * @return array{start:int,end:int}|null
	 */
	private static function wanted(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, to place the cursor.
		$start = isset( $_GET[ self::LINE ] ) ? absint( wp_unslash( $_GET[ self::LINE ] ) ) : 0;
		$end   = isset( $_GET[ self::END ] ) ? absint( wp_unslash( $_GET[ self::END ] ) ) : 0;
		// phpcs:enable
		if ( $start <= 0 ) {
			return null;
		}
		$end = max( $start, $end );
		return array(
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Whether this admin screen holds one of the code editors Strata links to.
	 *
	 * @param string $hook Admin page hook.
	 */
	private static function editor_screen( string $hook ): bool {
		if ( in_array( $hook, array( 'theme-editor.php', 'plugin-editor.php', 'customize.php' ), true ) ) {
			return true;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, to pick the screen.
		if ( 'post.php' === $hook ) {
			$post = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
			return $post > 0 && in_array( get_post_type( $post ), self::POST_TYPES, true );
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:enable
		return in_array( $page, array( 'edit-snippet', 'wpcode-snippet-manager' ), true );
	}

	/**
	 * Loads the script on an editor screen that was asked to open at some lines.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( string $hook ): void {
		$want = self::wanted();
		if ( null === $want || ! self::editor_screen( $hook ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, STRATA_URL . 'assets/admin/editor-jump.js', array( 'wp-a11y' ), Assets::version(), true );
		$range = $want['start'] === $want['end'] ? (string) $want['start'] : $want['start'] . '-' . $want['end'];
		wp_add_inline_script(
			self::HANDLE,
			'window.strataJump = ' . wp_json_encode(
				array(
					'start'    => $want['start'],
					'end'      => $want['end'],
					/* translators: %s: line numbers, such as 27-98. */
					'selected' => sprintf( __( 'Strata selected lines %s.', 'strata-site-audit' ), $range ),
					/* translators: %s: line numbers, such as 27-98. */
					'missing'  => sprintf( __( 'Strata could not find lines %s here. The code may have changed since the scan.', 'strata-site-audit' ), $range ),
				)
			) . ';',
			'before'
		);
	}
}
