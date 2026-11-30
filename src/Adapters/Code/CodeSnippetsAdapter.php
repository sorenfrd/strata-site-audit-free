<?php
/**
 * Code Snippets plugin.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\GuardedCodeSource;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- third-party table, names from $wpdb.

/**
 * Snippets from the Code Snippets plugin table ({prefix}snippets, plus the network table on multisite).
 * Storage verified against codesnippetspro/code-snippets: active -1 means trashed; scope decides language.
 *
 * Network snippets (ids "ms-<id>") run on every site of the network. A scan lists them for whoever runs it,
 * cron and WP-CLI included, so findings are complete. Their code is handed out and changed only for a user
 * with manage_network_options (see refusal()): read_code(), write_code() and set_enabled() refuse anyone
 * else, a request without a user included (WP-CLI needs --user set to a network admin). A site's own snippets
 * follow Code Snippets' own rule for who manages them, which on a network is the same until the Snippets menu
 * is turned on for sites.
 */
class CodeSnippetsAdapter implements CodeSourceAdapter, WritableCodeSource, GuardedCodeSource {
	/**
	 * Whether each table has the `modified` column.
	 *
	 * @var array<string,bool>
	 */
	private $modified = array();

	/** Capability that reading the code of a network snippet, and changing one, needs. */
	const NETWORK_CAP = 'manage_network_options';

	/**
	 * Test seam: answers is_multisite() for the access rule, which is static (see refusal()).
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var callable|null
	 */
	public static $multisite_probe = null;

	/**
	 * Test seam: returns the Code Snippets plugin object (or null), in place of its code_snippets() function.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var callable|null
	 */
	public static $plugin_probe = null;

	/** @var callable */
	private $is_multisite;

	/**
	 * @param callable|null $is_multisite Whether this is a network.
	 */
	public function __construct( ?callable $is_multisite = null ) {
		$this->is_multisite = null === $is_multisite ? 'is_multisite' : $is_multisite;
	}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'code-snippets';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Code Snippets', 'strata-site-audit' );
	}

	/**
	 * Why the current user may not read the code of a snippet or change it, or null. A network snippet needs the
	 * network capability. A site's own snippet needs what Code Snippets itself asks to manage it, which on a
	 * network is also the network capability until the super admin turns on the Snippets menu for sites.
	 *
	 * WP-CLI without a user on a single site may manage a site's own snippets, with or without the plugin loaded:
	 * the operator has shell access, and FixService::allowed() takes the same view. On a network nothing changes,
	 * so the command needs --user set to someone who may manage the snippet.
	 *
	 * @param string $native_id Id, "<id>" or "ms-<id>".
	 */
	public static function refusal( string $native_id ): ?string {
		if ( 0 === strpos( $native_id, 'ms-' ) ) {
			return current_user_can( self::NETWORK_CAP ) ? null : CodeAccess::NETWORK;
		}
		if ( CodeAccess::cli_without_user() && ! self::is_network() ) {
			return null;
		}
		return self::manages_site_snippets() ? null : CodeAccess::RESTRICTED;
	}

	/**
	 * The two groups refusal() tells apart: network snippets and a site's own.
	 *
	 * @param string $native_id Id, "<id>" or "ms-<id>".
	 */
	public static function access_kind( string $native_id ): string {
		return 0 === strpos( $native_id, 'ms-' ) ? 'network' : 'site';
	}

	/**
	 * One id for each group of units refusal() may refuse on this site, for CodeAccess::restricted(): a site's
	 * own snippets and, on a network, the network's. None where there is no snippets table, and the table is
	 * only asked for when the user would be refused: a site without Code Snippets keeps nobody out of a snippet.
	 *
	 * @return string[]
	 */
	public static function probes(): array {
		$ids = self::is_network() ? array( '1', 'ms-1' ) : array( '1' );
		foreach ( $ids as $id ) {
			if ( null !== self::refusal( $id ) ) {
				return ( new self() )->is_active() ? $ids : array();
			}
		}
		return array();
	}

	/**
	 * Whether this is a network. Public for CodeAccess, which words its hint by it.
	 */
	public static function is_network(): bool {
		return (bool) call_user_func( null === self::$multisite_probe ? 'is_multisite' : self::$multisite_probe );
	}

	/**
	 * The Code Snippets plugin object, or null when it is not loaded.
	 *
	 * @return object|null
	 */
	private static function plugin() {
		if ( null !== self::$plugin_probe ) {
			return call_user_func( self::$plugin_probe );
		}
		return function_exists( '\\Code_Snippets\\code_snippets' ) ? \Code_Snippets\code_snippets() : null;
	}

	/**
	 * Whether Code Snippets would let the current user manage the snippets of this site. Asked of the plugin
	 * (Plugin::current_user_can(), which applies its code_snippets_cap filter and the network rule) when it is
	 * loaded. Without it the same rule as its Plugin::get_cap(): on a network, the network capability unless
	 * the Snippets item is ticked in Network Settings > Menu Settings (site option menu_items); otherwise
	 * manage_options, which every Strata user has already. Checked against 4.0.0-beta.3 from its files, and
	 * against 3.10.2 read as a web page of plugins.svn.wordpress.org on 2026-10-11 (not downloaded): the names
	 * and defaults match (php/Plugin.php: current_user_can(), get_cap(), get_cap_name(), get_network_cap_name(),
	 * is_subsite_menu_enabled()).
	 */
	private static function manages_site_snippets(): bool {
		$plugin = self::plugin();
		if ( is_object( $plugin ) && method_exists( $plugin, 'current_user_can' ) ) {
			return (bool) $plugin->current_user_can();
		}
		if ( ! self::is_network() ) {
			return true;
		}
		$menu = get_site_option( 'menu_items', array() );
		return ( is_array( $menu ) && ! empty( $menu['snippets'] ) ) || current_user_can( self::NETWORK_CAP );
	}

	/**
	 * Tables that exist.
	 *
	 * @return string[]
	 */
	private function tables(): array {
		global $wpdb;
		$tables = array( $wpdb->prefix . 'snippets' );
		if ( call_user_func( $this->is_multisite ) ) {
			$tables[] = $wpdb->base_prefix . 'ms_snippets';
		}
		return array_values(
			array_filter(
				$tables,
				static function ( $t ) use ( $wpdb ) {
					return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) );
				}
			)
		);
	}

	/**
	 * Whether the table exists.
	 */
	public function is_active(): bool {
		return array() !== $this->tables();
	}

	/**
	 * Units.
	 *
	 * @return iterable<CodeUnit>
	 */
	public function list_units(): iterable {
		global $wpdb;
		foreach ( $this->tables() as $table ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, code, scope, active, priority FROM %i WHERE active <> -1 AND scope <> 'condition' ORDER BY id ASC", $table ), ARRAY_A );
			yield from $this->units_from_rows( $table, $rows ? $rows : array() );
		}
	}

	/**
	 * One snippet by "<id>" or "ms-<id>", reading one row.
	 *
	 * @param string $native_id Id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		global $wpdb;
		$network = 0 === strpos( $native_id, 'ms-' );
		$id      = $network ? substr( $native_id, 3 ) : $native_id;
		if ( ! ctype_digit( $id ) || (int) $id <= 0 ) {
			return null;
		}
		foreach ( $this->tables() as $table ) {
			$is_network_table = $table !== $wpdb->prefix . 'snippets';
			if ( $network !== $is_network_table ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, code, scope, active, priority FROM %i WHERE id = %d AND active <> -1 AND scope <> 'condition'", $table, (int) $id ), ARRAY_A );
			foreach ( $this->units_from_rows( $table, $rows ? $rows : array() ) as $unit ) {
				return $unit;
			}
		}
		return null;
	}

	/**
	 * Units from snippet rows of one table.
	 *
	 * @param string  $table Table name.
	 * @param array<int,array<string,mixed>> $rows  Rows.
	 * @return iterable<CodeUnit>
	 */
	private function units_from_rows( string $table, array $rows ): iterable {
		global $wpdb;
		$network = $table !== $wpdb->prefix . 'snippets';
		foreach ( $rows as $row ) {
			$id = ( $network ? 'ms-' : '' ) . (int) $row['id'];
			yield new CodeUnit(
				'code-snippets:' . $id,
				'code-snippets',
				self::language( (string) $row['scope'] ),
				(string) $row['code'],
				(string) $row['scope'],
				1 === (int) $row['active'],
				(int) $row['priority'],
				$network ? network_admin_url( 'admin.php?page=edit-snippet&id=' . (int) $row['id'] ) : admin_url( 'admin.php?page=edit-snippet&id=' . (int) $row['id'] ),
				null,
				true,
				(string) $row['name']
			);
		}
	}

	/**
	 * Language from scope, same rules as the plugin.
	 *
	 * @param string $scope Scope.
	 */
	public static function language( string $scope ): string {
		if ( '-css' === substr( $scope, -4 ) ) {
			return 'css';
		}
		if ( '-js' === substr( $scope, -3 ) ) {
			return 'js';
		}
		if ( 'content' === substr( $scope, -7 ) ) {
			return 'html';
		}
		return 'php';
	}

	/**
	 * Table and row id for "<id>" or "ms-<id>", or null when the table does not exist or the snippet is a
	 * network one the current user may not touch.
	 *
	 * @param string $native_id Id.
	 * @return array{0:string,1:int}|null
	 */
	private function row( string $native_id ): ?array {
		global $wpdb;
		$network = 0 === strpos( $native_id, 'ms-' );
		$id      = $network ? substr( $native_id, 3 ) : $native_id;
		$table   = $network ? $wpdb->base_prefix . 'ms_snippets' : $wpdb->prefix . 'snippets';
		if ( ! ctype_digit( $id ) || (int) $id <= 0 || null !== self::refusal( $native_id ) || ! in_array( $table, $this->tables(), true ) ) {
			return null;
		}
		return array( $table, (int) $id );
	}

	/**
	 * The snippet's code column.
	 *
	 * @param string $native_id Id (ms- prefix for the network table).
	 */
	public function read_code( string $native_id ): ?string {
		global $wpdb;
		$row = $this->row( $native_id );
		if ( null === $row ) {
			return null;
		}
		// get_var() turns an empty value into null; the row tells an empty snippet from a missing one.
		$found = $wpdb->get_row( $wpdb->prepare( 'SELECT code FROM %i WHERE id = %d', $row[0], $row[1] ), ARRAY_A );
		return is_array( $found ) ? (string) $found['code'] : null;
	}

	/**
	 * Saves the snippet's code, stamps it modified and clears the plugin's caches.
	 *
	 * @param string $native_id Id (ms- prefix for the network table).
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		$row = $this->row( $native_id );
		return null !== $row && $this->update( $row[0], $row[1], array( 'code' => $code ) );
	}

	/**
	 * Updates one snippet row the way Code Snippets saves one: the `modified` column is set to now in UTC
	 * (Snippet::update_modified()), then the plugin's caches are cleared and its files follow (follow()).
	 * A table from a version without the `modified` column is updated without it.
	 *
	 * @param string              $table Table.
	 * @param int                 $id    Snippet id.
	 * @param array<string,mixed> $data  Columns to set.
	 */
	private function update( string $table, int $id, array $data ): bool {
		global $wpdb;
		if ( $this->has_modified( $table ) ) {
			$data['modified'] = current_time( 'mysql', true );
		}
		$result = $wpdb->update( $table, $data, array( 'id' => $id ) );
		self::clear_cache( $table );
		// Only for a row that was there to change.
		if ( false !== $result && $result > 0 ) {
			$this->follow( $table, $id, $data );
		}
		return false !== $result;
	}

	/**
	 * Has the files Code Snippets 4 can run snippets from follow a change to the table. With "file-based
	 * execution" on (its flag file exists), the plugin runs what it wrote under wp-content/code-snippets and
	 * rewrites that from its own hooks, so a switch in the table alone leaves the snippet running.
	 *
	 * With the plugin loaded, its hooks are fired as it fires them, with its own Snippet object: listeners are
	 * typed for that object, so the hooks are never fired with a bare id (and not at all on a version that has
	 * no such object to give). With the plugin not loaded nothing can rewrite the files, so the flag is taken
	 * away: the plugin then reads its table, which holds what is true, and writes the files again the next
	 * time its settings are saved.
	 *
	 * @param string              $table Table.
	 * @param int                 $id    Snippet id.
	 * @param array<string,mixed> $data  Columns that were set.
	 */
	private function follow( string $table, int $id, array $data ): void {
		global $wpdb;
		$network = $table === $wpdb->base_prefix . 'ms_snippets' && $table !== $wpdb->prefix . 'snippets';
		try {
			$snippet = $this->plugin_snippet( $id, $network );
		} catch ( \Throwable $e ) {
			$snippet = null;
		}
		if ( null === $snippet ) {
			$flag = $this->files_flag();
			if ( '' !== $flag && ! function_exists( '\\Code_Snippets\\get_snippet' ) && is_file( $flag ) ) {
				wp_delete_file( $flag );
			}
			return;
		}
		try {
			if ( array_key_exists( 'active', $data ) ) {
				if ( $data['active'] ) {
					do_action( 'code_snippets/activate_snippet', $snippet ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the hook of Code Snippets.
				} else {
					do_action( 'code_snippets/deactivate_snippet', $id, $network ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the hook of Code Snippets.
				}
			} else {
				do_action( 'code_snippets/update_snippet', $snippet, $table ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the hook of Code Snippets.
			}
		} catch ( \Throwable $e ) {
			// A listener of another plugin failed: the table is changed, which is what Strata answers for.
			return;
		}
	}

	/**
	 * The snippet as Code Snippets itself reads it now, or null when the plugin is not loaded.
	 *
	 * @param int  $id      Snippet id.
	 * @param bool $network Whether it is in the network table.
	 */
	protected function plugin_snippet( int $id, bool $network ): ?object {
		if ( ! function_exists( '\\Code_Snippets\\get_snippet' ) ) {
			return null;
		}
		$snippet = \Code_Snippets\get_snippet( $id, $network );
		return is_object( $snippet ) ? $snippet : null;
	}

	/**
	 * The file whose presence switches Code Snippets' file-based execution on.
	 */
	protected function files_flag(): string {
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/code-snippets/flat-files-enabled.flag' : '';
	}

	/**
	 * Whether a snippets table has the `modified` column (Code Snippets 2.14 and later), asked once per table.
	 *
	 * @param string $table Table.
	 */
	private function has_modified( string $table ): bool {
		global $wpdb;
		if ( ! isset( $this->modified[ $table ] ) ) {
			$this->modified[ $table ] = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'modified' ) );
		}
		return $this->modified[ $table ];
	}

	/**
	 * Clears Code Snippets' caches of a table: its own function when the plugin is loaded (version 3), and
	 * the object cache entry older versions keep.
	 *
	 * @param string $table Table.
	 */
	private static function clear_cache( string $table ): void {
		wp_cache_delete( 'active_snippets', 'code_snippets' );
		if ( function_exists( '\\Code_Snippets\\clean_snippets_cache' ) ) {
			\Code_Snippets\clean_snippets_cache( $table );
		}
	}

	/**
	 * Sets active.
	 *
	 * @param string $native_id Id (ms- prefix for the network table).
	 * @param bool   $on        State.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		global $wpdb;
		if ( null !== self::refusal( $native_id ) ) {
			return false;
		}
		$network = 0 === strpos( $native_id, 'ms-' );
		$table   = $network ? $wpdb->base_prefix . 'ms_snippets' : $wpdb->prefix . 'snippets';
		$id      = (int) ( $network ? substr( $native_id, 3 ) : $native_id );
		return $this->update( $table, $id, array( 'active' => $on ? 1 : 0 ) );
	}
}
