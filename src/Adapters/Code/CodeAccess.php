<?php
/**
 * Who may read and change the code of a unit.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the source a unit belongs to whether the current user may read its code and change it. A source that
 * does not guard its code (every source not listed here) answers no refusal. Fixers, the code endpoints and the
 * recommendation steps all ask here, so none of them names one adapter.
 */
final class CodeAccess {
	/** Restriction code: a network snippet and the user is not a network admin. Sent as `restriction` with the unit or block. */
	const NETWORK = 'strata_network_snippet';

	/** Restriction code: the source's own rule keeps this user out. Sent as `restriction` with the unit or block. */
	const RESTRICTED = 'strata_code_restricted';

	/** Source id => adapter class that answers for its units. */
	const GUARDS = array(
		'code-snippets' => CodeSnippetsAdapter::class,
		'theme'         => ThemeFilesAdapter::class,
	);

	/**
	 * Test seam: whether this is WP-CLI, in place of the WP_CLI constant.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var callable|null
	 */
	public static $cli_probe = null;

	/**
	 * Whether a user is kept out of the code of at least one source of this site, by user id: the answer of
	 * restricted() until forget().
	 *
	 * @var array<int,bool>
	 */
	private static $restricted = array();

	/**
	 * Whether the current user is kept out of the code of at least one source this site has: the question for a
	 * value that names no unit and may quote any of them (what a scanner threw). Each guarded source is asked
	 * once for each group of units it tells apart (see probes() of the guard), and the answer is kept for the
	 * user until forget(): a list of findings asks once, not once for each finding.
	 */
	public static function restricted(): bool {
		$user = get_current_user_id();
		if ( ! isset( self::$restricted[ $user ] ) ) {
			self::$restricted[ $user ] = false;
			foreach ( self::GUARDS as $source => $guard ) {
				foreach ( $guard::probes() as $native_id ) {
					if ( null !== self::refusal( $source . ':' . $native_id ) ) {
						self::$restricted[ $user ] = true;
						break 2;
					}
				}
			}
		}
		return self::$restricted[ $user ];
	}

	/**
	 * Drops the answers of restricted(), so the next one asks the sources again. Every list of findings calls
	 * it before it is built.
	 */
	public static function forget(): void {
		self::$restricted = array();
	}

	/**
	 * Whether this is WP-CLI.
	 */
	public static function cli(): bool {
		return null === self::$cli_probe ? defined( 'WP_CLI' ) && WP_CLI : (bool) call_user_func( self::$cli_probe );
	}

	/**
	 * Whether this is a WP-CLI command running without a user (no --user).
	 */
	public static function cli_without_user(): bool {
		return self::cli() && 0 === get_current_user_id();
	}

	/**
	 * Why the current user may not read or change a unit's code, or null.
	 *
	 * @param string $unit_id Unit id, such as "code-snippets:ms-12" or "theme:child/functions.php".
	 * @return string|null NETWORK, RESTRICTED or null.
	 */
	public static function refusal( string $unit_id ): ?string {
		$parts = explode( ':', $unit_id, 2 );
		$guard = self::GUARDS[ $parts[0] ] ?? null;
		if ( null === $guard || ! isset( $parts[1] ) ) {
			return null;
		}
		return $guard::refusal( $parts[1] );
	}

	/**
	 * A name for the group of units that get the same refusal() answer as this one, or '' for a unit of a source
	 * that does not guard its code. A list of units asks refusal() once for each name.
	 *
	 * @param string $unit_id Unit id.
	 */
	public static function kind( string $unit_id ): string {
		$parts = explode( ':', $unit_id, 2 );
		$guard = self::GUARDS[ $parts[0] ] ?? null;
		if ( null === $guard || ! isset( $parts[1] ) ) {
			return '';
		}
		return $parts[0] . ':' . $guard::access_kind( $parts[1] );
	}

	/**
	 * The words for a refused read.
	 *
	 * @param string $code NETWORK or RESTRICTED.
	 */
	public static function read_message( string $code ): string {
		return self::NETWORK === $code
			? __( 'This is a network snippet. Only a network admin can see its code.', 'strata-site-audit' )
			: __( 'Your account is not allowed to see this code.', 'strata-site-audit' );
	}

	/**
	 * The words for a refused change (a fix or its Undo). Under WP-CLI without a user they end with which user
	 * to run the command as.
	 *
	 * @param string $code    NETWORK or RESTRICTED.
	 * @param string $unit_id The unit the change was refused for, such as "code-snippets:12".
	 */
	public static function change_message( string $code, string $unit_id ): string {
		$text = self::NETWORK === $code
			? __( 'This is a network snippet. Only a network admin can change it.', 'strata-site-audit' )
			: __( 'Your account is not allowed to change this code.', 'strata-site-audit' );
		return self::cli_without_user() ? $text . ' ' . self::user_hint( $code, $unit_id ) : $text;
	}

	/**
	 * Which user a WP-CLI command needs to be run as to change a unit. On a network that is a network admin,
	 * for a snippet and for a theme file alike (WordPress gives edit_themes to nobody else there). On a single
	 * site it is whoever manages snippets, or whoever may edit theme files; and when file changes are switched
	 * off WordPress gives edit_themes to no one, so the hint says that no user will do.
	 *
	 * @param string $code    NETWORK or RESTRICTED.
	 * @param string $unit_id Unit id.
	 */
	private static function user_hint( string $code, string $unit_id ): string {
		if ( self::NETWORK === $code || CodeSnippetsAdapter::is_network() ) {
			return __( 'Run the command with --user set to a network admin.', 'strata-site-audit' );
		}
		if ( 0 !== strpos( $unit_id, 'theme:' ) ) {
			return __( 'Run the command with --user set to a user who can manage snippets.', 'strata-site-audit' );
		}
		$hint = __( 'Run the command with --user set to a user who can edit theme files.', 'strata-site-audit' );
		// The two switches map_meta_cap() reads before it gives anyone edit_themes.
		$off = ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ! wp_is_file_mod_allowed( 'capability_edit_themes' );
		return $off ? $hint . ' ' . __( 'This does not work while file editing is turned off.', 'strata-site-audit' ) : $hint;
	}
}
