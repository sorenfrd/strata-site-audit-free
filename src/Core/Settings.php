<?php
/**
 * Plugin settings stored in one option.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, sanitizes and saves Strata settings.
 */
final class Settings {
	const OPTION = 'strata_settings';

	/** @var array<string,mixed>|null Sanitized settings for this instance. */
	private $cache = null;
	/** @var int Generation the cache was built in. */
	private $cache_gen = 0;
	/** @var int Bumped whenever the option changes, so every instance re-reads. */
	private static $generation = 1;
	/** @var bool */
	private static $watching = false;

	/**
	 * Starts a new generation: every instance re-reads on its next call. Also fired when the
	 * option is written directly, when Pro registers its defaults, or by tests.
	 */
	public static function flush(): void {
		++self::$generation;
	}

	/**
	 * Hooks option writes and filter changes that make a cached copy stale.
	 */
	private static function watch(): void {
		if ( self::$watching ) {
			return;
		}
		self::$watching = true;
		foreach ( array( 'update_option_' . self::OPTION, 'add_option_' . self::OPTION, 'delete_option_' . self::OPTION, 'strata_settings_filters_changed' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush' ) );
		}
	}

	/**
	 * Default values. Pro keys arrive through the strata_settings_defaults filter.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$defaults = array(
			// 0 means as many pages as the plan allows: Features::crawl_limit() gives Free 500 and Pro no limit.
			'crawl_limit'        => 0,
			'crawl_concurrency'  => 5,
			'crawl_delay_ms'     => 150,
			'crawl_timeout'      => 15,
			'excluded_paths'     => array( '/wp-admin', '/wp-login.php', '/cart', '/checkout', '/feed' ),
			// Query parameters that do not make another page (tracking): a link that carries one is checked and not
			// read as a page. A name may end in * (see UrlNormalizer::has_ignored_param()).
			'ignored_params'     => array( 'utm_*', 'fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'mc_cid', 'mc_eid', '_ga', '_gl', 'yclid', 'igshid' ),
			// Off: a link marked rel="nofollow", and the links of a page whose robots meta says nofollow, are checked and not followed.
			'follow_nofollow'    => false,
			'js_class_allowlist' => array( 'elementor-', 'e-', 'swiper-', 'ast-', 'is-', 'has-' ),
			'batch_seconds'      => 20,
			'memory_ratio'       => 0.6,
			'keep_scans'         => 2,
		);
		$filtered = apply_filters( 'strata_settings_defaults', $defaults );
		return is_array( $filtered ) ? $filtered : $defaults;
	}

	/**
	 * Integer bounds per key.
	 *
	 * @return array<string, array{0:int,1:int}>
	 */
	private static function int_bounds(): array {
		return array(
			'crawl_limit'       => array( 0, 100000 ),
			'crawl_concurrency' => array( 1, 5 ),
			'crawl_delay_ms'    => array( 0, 5000 ),
			'crawl_timeout'     => array( 5, 60 ),
			'batch_seconds'     => array( 5, 60 ),
			'keep_scans'        => array( 1, 20 ),
		);
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		// One read and one sanitize per instance and generation: the crawler asks for settings per link
		// found. Any save (through update() or directly to the option) starts a new generation.
		if ( null !== $this->cache && $this->cache_gen === self::$generation ) {
			return $this->cache;
		}
		self::watch();
		$stored          = get_option( self::OPTION, array() );
		$this->cache     = self::sanitize( is_array( $stored ) ? $stored : array(), self::defaults() );
		$this->cache_gen = self::$generation;
		return $this->cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$all = $this->all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Saves known keys after sanitizing, returns the full result.
	 *
	 * @param array<string, mixed> $values New values.
	 * @return array<string, mixed>
	 */
	public function update( array $values ): array {
		$stored = get_option( self::OPTION, array() );
		$old    = $this->all();
		$result = self::sanitize( $values, $old );
		// Keep stored keys the current defaults do not know (Pro settings while Pro is off) so a Free save does not erase them.
		update_option( self::OPTION, array_merge( is_array( $stored ) ? $stored : array(), $result ), false );
		self::flush();
		do_action( 'strata_settings_updated', $result, $old );
		return $result;
	}

	/**
	 * Sanitizes values over a base.
	 *
	 * @param array<string, mixed> $values Incoming.
	 * @param array<string, mixed> $base   Base values.
	 * @return array<string, mixed>
	 */
	private static function sanitize( array $values, array $base ): array {
		$out = $base;
		foreach ( self::int_bounds() as $key => $bounds ) {
			if ( isset( $values[ $key ] ) && is_numeric( $values[ $key ] ) ) {
				$out[ $key ] = max( $bounds[0], min( $bounds[1], (int) $values[ $key ] ) );
			}
		}
		if ( isset( $values['memory_ratio'] ) && is_numeric( $values['memory_ratio'] ) ) {
			$out['memory_ratio'] = max( 0.1, min( 0.9, round( (float) $values['memory_ratio'], 2 ) ) );
		}
		if ( isset( $values['excluded_paths'] ) && is_array( $values['excluded_paths'] ) ) {
			$paths = array();
			foreach ( $values['excluded_paths'] as $path ) {
				$path = trim( sanitize_text_field( (string) $path ) );
				if ( '' === $path ) {
					continue;
				}
				$paths[] = '/' === $path[0] ? $path : '/' . $path;
			}
			$out['excluded_paths'] = array_values( array_unique( $paths ) );
		}
		if ( isset( $values['ignored_params'] ) && is_array( $values['ignored_params'] ) ) {
			$names = array();
			foreach ( $values['ignored_params'] as $name ) {
				// A parameter name, with one * allowed at the end. A lone * would ignore every link with a query.
				$name = strtolower( (string) preg_replace( '/[^A-Za-z0-9_.\-\[\]*]/', '', (string) $name ) );
				$name = rtrim( $name, '*' ) . ( '*' === substr( $name, -1 ) ? '*' : '' );
				if ( '' !== $name && '*' !== $name && false === strpos( rtrim( $name, '*' ), '*' ) ) {
					$names[] = $name;
				}
			}
			$out['ignored_params'] = array_slice( array_values( array_unique( $names ) ), 0, 100 );
		}
		if ( array_key_exists( 'follow_nofollow', $values ) ) {
			$out['follow_nofollow'] = (bool) filter_var( $values['follow_nofollow'], FILTER_VALIDATE_BOOLEAN );
		}
		if ( isset( $values['js_class_allowlist'] ) && is_array( $values['js_class_allowlist'] ) ) {
			$prefixes = array();
			foreach ( $values['js_class_allowlist'] as $prefix ) {
				$prefix = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $prefix );
				if ( '' !== $prefix ) {
					$prefixes[] = $prefix;
				}
			}
			$out['js_class_allowlist'] = array_values( array_unique( $prefixes ) );
		}
		$filtered = apply_filters( 'strata_settings_sanitize', $out, $values );
		return is_array( $filtered ) ? $filtered : $out;
	}
}
