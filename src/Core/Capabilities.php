<?php
/**
 * Capability checks.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Who may use Strata.
 */
final class Capabilities {
	const MANAGE = 'manage_options';

	/**
	 * Whether the current user may use Strata.
	 */
	public static function can_manage(): bool {
		return current_user_can( self::MANAGE );
	}

	/**
	 * Whether the current user may be told about every plugin installed, running here or not. On a network the
	 * plugins belong to the network: WordPress shows the Plugins screen of a site only to someone who may
	 * manage them, so a site's admin learns from Strata only what runs on the site. WP-CLI has no user and
	 * the access of the server itself.
	 */
	public static function sees_every_plugin(): bool {
		return ! is_multisite() || current_user_can( 'manage_network_plugins' ) || ( defined( 'WP_CLI' ) && WP_CLI );
	}
}
