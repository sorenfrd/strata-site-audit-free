<?php
/**
 * Redirection plugin.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- third-party tables, names from $wpdb.

use Strata\Contracts\CountableRedirectSource;
use Strata\Contracts\RedirectSourceAdapter;
use Strata\Domain\Redirect;

/**
 * Redirection by John Godley. Storage verified against johngodley/redirection: {prefix}redirection_items with
 * url, match_url, regex, status (enabled|disabled), action_type, action_code, action_data (target for url type), match_type.
 */
class RedirectionAdapter implements RedirectSourceAdapter, CountableRedirectSource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'redirection';
	}

	/**
	 * Items table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'redirection_items';
	}

	/**
	 * Whether the plugin runs and its table exists (the table stays after the plugin is deactivated).
	 */
	public function is_active(): bool {
		global $wpdb;
		return PluginLoaded::check( 'redirection' ) && $this->table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table() ) );
	}

	/**
	 * URL-type redirects.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array {
		global $wpdb;
		if ( ! $this->is_active() ) {
			return array();
		}
		$groups = $wpdb->prefix . 'redirection_groups';
		// A rule in a disabled group redirects nothing, whatever its own status says.
		$rows = $groups === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $groups ) )
			? $wpdb->get_results( "SELECT i.id, i.url, i.regex, i.status, i.action_code, i.action_data, g.status AS group_status FROM {$this->table()} i LEFT JOIN $groups g ON g.id = i.group_id WHERE i.action_type = 'url' AND i.match_type = 'url' ORDER BY i.position ASC, i.id ASC", ARRAY_A )
			: $wpdb->get_results( "SELECT id, url, regex, status, action_code, action_data FROM {$this->table()} WHERE action_type = 'url' AND match_type = 'url' ORDER BY position ASC, id ASC", ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[] = new Redirect(
				(string) $row['url'],
				(string) $row['action_data'],
				(int) $row['action_code'],
				1 === (int) $row['regex'],
				'redirection',
				(string) $row['id'],
				'enabled' === $row['status'] && 'disabled' !== ( $row['group_status'] ?? null ),
				admin_url( 'tools.php?page=redirection.php' )
			);
		}
		return $out;
	}

	/**
	 * Rule count, made in the plugin's table with the rule types and the meaning of enabled that list_redirects() uses.
	 *
	 * @param bool $enabled_only Count only the rules that are on: the rule and its group.
	 * @param bool $regex_only   Count only the rules whose source is a regular expression.
	 */
	public function count( bool $enabled_only = false, bool $regex_only = false ): int {
		global $wpdb;
		if ( ! $this->is_active() ) {
			return 0;
		}
		$groups = $wpdb->prefix . 'redirection_groups';
		$join   = '';
		$where  = "i.action_type = 'url' AND i.match_type = 'url'";
		if ( $regex_only ) {
			$where .= ' AND i.regex = 1';
		}
		if ( $enabled_only ) {
			$where .= " AND i.status = 'enabled'";
			// A rule in a disabled group redirects nothing, whatever its own status says.
			if ( $groups === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $groups ) ) ) {
				$join   = " LEFT JOIN $groups g ON g.id = i.group_id";
				$where .= " AND ( g.status IS NULL OR g.status <> 'disabled' )";
			}
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()} i$join WHERE $where" );
	}

	/**
	 * Writable when installed.
	 */
	public function writable(): bool {
		return $this->is_active();
	}

	/**
	 * Adds a URL redirect in the first group.
	 *
	 * @param string $from Path.
	 * @param string $to   Target.
	 * @param int    $code Code.
	 */
	public function create( string $from, string $to, int $code ): string {
		global $wpdb;
		$group = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}redirection_groups ORDER BY id ASC LIMIT 1" );
		$wpdb->insert(
			$this->table(),
			array(
				'url'         => $from,
				'match_url'   => self::match_url( $from ),
				'regex'       => 0,
				'position'    => 0,
				'group_id'    => $group > 0 ? $group : 1,
				'status'      => 'enabled',
				'action_type' => 'url',
				'action_code' => $code,
				'action_data' => $to,
				'match_type'  => 'url',
				'title'       => 'Added by Strata',
			)
		);
		return (string) $wpdb->insert_id;
	}

	/**
	 * Changes the target.
	 *
	 * @param string $native_id Id.
	 * @param string $to        Target.
	 */
	public function update_target( string $native_id, string $to ): bool {
		global $wpdb;
		return false !== $wpdb->update( $this->table(), array( 'action_data' => $to ), array( 'id' => (int) $native_id ) );
	}

	/**
	 * Deletes a rule.
	 *
	 * @param string $native_id Id.
	 */
	public function delete( string $native_id ): bool {
		global $wpdb;
		return false !== $wpdb->delete( $this->table(), array( 'id' => (int) $native_id ) );
	}

	/**
	 * Lookup key the way Redirection builds it: path without query or trailing slash, encoded, lowercase.
	 *
	 * @param string $url Source URL.
	 */
	public static function match_url( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = untrailingslashit( rawurldecode( $path ) );
		$enc  = rawurlencode( $path );
		foreach ( array( '/', ':', '[', ']', '@', '~', ',', '(', ')', ';' ) as $c ) {
			$enc = str_replace( rawurlencode( $c ), $c, $enc );
		}
		$enc = strtolower( $enc );
		return '' === $enc ? '/' : $enc;
	}
}
