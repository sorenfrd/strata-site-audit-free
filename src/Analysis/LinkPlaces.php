<?php
/**
 * Every stored copy of an address.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Fixes\RedirectTarget;

/**
 * Finds where WordPress stores an address (post content, post, user and term fields, user websites, term
 * descriptions, widgets, theme settings and plugin settings) and reads and writes one such place.
 *
 * A place is array( 'kind', 'id', 'key', 'label' ) plus 'mid' (the meta row id) for meta. Values are read and
 * written raw, exactly as the database holds them, so serialized data stays serialized and JSON stays JSON.
 */
final class LinkPlaces {
	/** Most places returned for one address. */
	const CAP = 500;

	/** Candidate rows read from one table per query; more pages follow while the time budget lasts. */
	const SCAN_LIMIT = 2000;

	/** What may follow the search key in a stored copy of the address: it never runs on into a longer slug. */
	const KEY_ENDS = array( '/', '"', "'", '?', '#', '\\', '<', ']', ' ' );

	/**
	 * Seconds one search may take, checked between tables, between pages and between candidate rows. When it
	 * runs out the search returns what it found, marked capped. The posts the link was found on are always
	 * searched.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var float
	 */
	public static $budget = 20.0;

	/** How long the places a panel listed are kept for the fix that follows. */
	const CACHE_TTL = 900; // 15 minutes.

	/**
	 * Whether a user belongs to the current site (user id, blog id). Users are shared by every site of a
	 * network, so only members are places here. Null means is_user_member_of_blog(); tests swap it.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var callable|null
	 */
	public static $member_check = null;

	/** What may follow the URL-encoded search key (the WPBakery vc_link form url:%2Fpage%2F|title:...). */
	const ENCODED_ENDS = array( '%2F', '%3F', '%23', '|', '"' );

	/**
	 * Whether WPML String Translation's tables are searched. Null means when WPML is active (its version
	 * constants), so a site without WPML never queries those tables; tests set it.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var bool|null
	 */
	public static $wpml = null;

	/** @var float */
	private static $deadline = 0.0;

	/** @var array<string,bool> */
	private static $tables = array();

	/** Stand-in replacement used to test whether a value holds the address. */
	const PROBE = '/__strata_probe__/';

	/** Post types whose content shows on many pages: their relative links resolve against the home page. */
	const SHARED_TYPES = array( 'elementor_library', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'astra-advanced-hook' );

	/** Options that are never changed. */
	const SKIP_OPTIONS = array( 'siteurl', 'home', 'cron', 'rewrite_rules', 'active_plugins', 'active_sitewide_plugins' );

	/** Option name prefixes that are never changed. */
	const SKIP_OPTION_PREFIXES = array( '_transient_', '_site_transient_', 'strata_' );

	/** Meta keys that are never changed. */
	const SKIP_META = array( '_edit_lock', '_edit_last', '_wp_attachment_metadata', '_wp_attached_file', '_elementor_css', '_elementor_element_cache', '_wp_old_slug', '_wp_trash_meta_status', 'session_tokens' );

	/** Post statuses whose content and fields are never changed. */
	const SKIP_STATUSES = array( 'trash', 'auto-draft' );

	/**
	 * The text stored copies of the address contain: its path without the trailing slash, or for a root address
	 * its host. For an address on this site that is the site root with a query string (/?p=123) it is `?` and the
	 * argument of the query chosen for selectivity (query_key()), because the path says nothing there. Null when it must not be
	 * searched (the site's own home page, also when the site is in a sub-folder, an address with no safe search,
	 * or not a web address).
	 *
	 * @param string $broken Address.
	 */
	public static function key( string $broken ): ?string {
		$home = home_url( '/' );
		$n    = new UrlNormalizer( $home );
		$abs  = $n->normalize( $broken, $home );
		if ( null === $abs ) {
			return null;
		}
		$query = (string) wp_parse_url( $abs, PHP_URL_QUERY );
		$path  = rtrim( $n->path( $abs ), '/' );
		if ( $n->is_internal( $abs ) && '' === RedirectTarget::home_relative( $n->path( $abs ) ) ) {
			// The site root. Also for a site in a sub-folder: its folder is in every address of the site, so it
			// is no key. Only a query can tell such an address apart.
			return '' === $query ? null : self::query_key( $query );
		}
		if ( '' !== $path ) {
			return $path;
		}
		$host = (string) wp_parse_url( $abs, PHP_URL_HOST );
		return '' === $host || $n->is_internal( $abs ) ? null : $host;
	}

	/**
	 * Whether the address can be searched for: whether key() has something to search by. A fix that works on the
	 * places of an address is offered only for such an address.
	 *
	 * @param string $broken Address.
	 */
	public static function searchable( string $broken ): bool {
		return null !== self::key( $broken );
	}

	/**
	 * Arguments that say nothing about which page a link is for: tracking and display arguments. They are never a
	 * search key (a site that puts one in every link would make every row a candidate).
	 */
	const COMMON_ARGUMENTS = '/^(?:utm_.*|fbclid|gclid|msclkid|dclid|mc_.*|_ga|_gl|lang|preview|preview_id|preview_nonce|amp)$/i';

	/**
	 * The search key of a site root address with a query. It is built from one argument of the query, chosen for
	 * selectivity: a query variable that names one object (p, page_id, attachment_id, name, pagename, a post type
	 * or taxonomy variable), else an argument whose value holds a digit, else the longest. Never an argument with
	 * no value, a tracking argument, or one with characters that are stored in several forms; with none left the
	 * address has no key.
	 *
	 * The key is `?` and the argument when it is the first of the query (the needle then keeps the `?`, so an
	 * argument of 3 characters such as p=1 is selective enough), else `&` and the argument (at least 4
	 * characters, searched without its neighbours because `&` is stored as &amp;, &#038; and &). Every stored
	 * form of the address holds the needle: plain, in HTML, in JSON, and URL-encoded in WPBakery's vc_link (where
	 * `=` is %3D). Exactness stays in PHP, which checks that the stored address is the site root with this whole
	 * query.
	 *
	 * @param string $query Query string of the normalized address.
	 */
	private static function query_key( string $query ): ?string {
		$object = RedirectTarget::object_variables();
		$best   = null;
		$rank   = array();
		foreach ( explode( '&', $query ) as $at => $pair ) {
			if ( 1 !== preg_match( '/^([A-Za-z0-9_.~-]+)=([A-Za-z0-9_.~-]+)$/', $pair, $m ) || 1 === preg_match( self::COMMON_ARGUMENTS, $m[1] ) ) {
				continue;
			}
			if ( strlen( $pair ) + ( 0 === $at ? 1 : 0 ) < 4 ) {
				continue;
			}
			// Lower wins: an object variable (in its order), then a value with a digit, then the longest.
			$known = array_search( $m[1], $object, true );
			$score = false !== $known ? array( 0, (int) $known, 0 ) : array( 1, 1 === preg_match( '/\d/', $m[2] ) ? 0 : 1, -strlen( $pair ) );
			if ( null === $best || $score < $rank ) {
				$best = ( 0 === $at ? '?' : '&' ) . $pair;
				$rank = $score;
			}
		}
		return $best;
	}

	/**
	 * Places whose value holds the address where it would be replaced, the posts it was found on first.
	 *
	 * @param string        $broken            Address.
	 * @param int[]         $found_on_post_ids Posts the crawl found it on.
	 * @param bool|null     $capped            Set to whether more places may exist than were returned.
	 * @param callable|null $holds             callable(string $value, array $place): bool, whether a place's value
	 *                                         holds the address where the caller would change it. Null means where
	 *                                         Replace link would replace it (ValueRewriter).
	 * @param-out bool  $capped
	 * @return array<int,array<string,mixed>>
	 */
	public static function find( string $broken, array $found_on_post_ids, ?bool &$capped = null, ?callable $holds = null ): array {
		$capped = false;
		$key    = self::key( $broken );
		if ( null === $key ) {
			return array();
		}
		self::$deadline = microtime( true ) + self::$budget;
		$likes          = self::patterns( $key );
		$found_on       = array_values( array_filter( array_map( 'intval', $found_on_post_ids ) ) );
		$candidates     = array();
		$seen           = array();
		// Cheapest and most likely first. The pages the crawl saw the link on are searched on their own, before
		// anything else and whatever the budget, so a busy site never hides them.
		$lists = array();
		if ( array() !== $found_on ) {
			$lists[] = array_merge( self::posts( $likes, $capped, $found_on ), self::post_meta( $likes, $capped, $found_on ) );
		}
		foreach ( array( 'users', 'user_meta', 'options', 'terms', 'term_meta', 'wpml', 'post_places' ) as $table ) {
			if ( microtime( true ) >= self::$deadline ) {
				$capped = true;
				break;
			}
			$lists[] = self::$table( $likes, $capped );
		}
		foreach ( $lists as $list ) {
			foreach ( $list as $place ) {
				$id = $place['kind'] . '|' . $place['id'] . '|' . $place['key'] . '|' . ( $place['mid'] ?? '' );
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ]  = true;
					$candidates[] = $place;
				}
			}
		}
		$order = array_flip( $found_on );
		$rank  = static function ( array $p ) use ( $order ): int {
			return in_array( $p['kind'], array( 'post_content', 'postmeta' ), true ) && isset( $order[ $p['id'] ] ) ? $order[ $p['id'] ] : PHP_INT_MAX;
		};
		$index = array_flip( array_keys( $candidates ) );
		uksort(
			$candidates,
			static function ( $a, $b ) use ( $candidates, $rank, $index ) {
				return array( $rank( $candidates[ $a ] ), $index[ $a ] ) <=> array( $rank( $candidates[ $b ] ), $index[ $b ] );
			}
		);
		$rewriters = array();
		$out       = array();
		$quick     = self::quick( $key );
		foreach ( $candidates as $place ) {
			if ( PHP_INT_MAX === $rank( $place ) && microtime( true ) >= self::$deadline ) {
				$capped = true;
				break;
			}
			$value = self::read( $place );
			if ( null === $value || ( null !== $quick && ! preg_match( $quick, $value ) ) ) {
				continue;
			}
			if ( null !== $holds ) {
				if ( ! $holds( $value, $place ) ) {
					continue;
				}
			} else {
				$base = self::base( $place );
				if ( ! isset( $rewriters[ $base ] ) ) {
					$rewriters[ $base ] = new ValueRewriter( $broken, self::PROBE, $base );
				}
				if ( ! $rewriters[ $base ]->touches( $value ) ) {
					continue;
				}
			}
			if ( count( $out ) >= self::CAP ) {
				$capped = true;
				break;
			}
			$out[] = $place;
		}
		return $out;
	}

	/**
	 * The address relative links in a place resolve against: a post's permalink, or the home page for anything
	 * shown on many pages.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	public static function base( array $place ): string {
		if ( in_array( $place['kind'], array( 'post_content', 'postmeta' ), true ) ) {
			$type = get_post_type( (int) $place['id'] );
			if ( false !== $type && ! in_array( $type, self::SHARED_TYPES, true ) && is_post_type_viewable( $type ) ) {
				$link = get_permalink( (int) $place['id'] );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		return home_url( '/' );
	}

	/**
	 * The raw stored value of a place, or null when the place is gone.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	public static function read( array $place ): ?string {
		global $wpdb;
		$id = (int) ( $place['id'] ?? 0 );
		switch ( $place['kind'] ) {
			case 'post_content':
				$v = self::one( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );
				break;
			case 'postmeta':
				$v = self::one( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", (int) $place['mid'] ) );
				break;
			case 'usermeta':
				$v = self::one( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE umeta_id = %d", (int) $place['mid'] ) );
				break;
			case 'termmeta':
				$v = self::one( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->termmeta} WHERE meta_id = %d", (int) $place['mid'] ) );
				break;
			case 'user_url':
				$v = self::one( $wpdb->prepare( "SELECT user_url FROM {$wpdb->users} WHERE ID = %d", $id ) );
				break;
			case 'term_description':
				$v = self::one( $wpdb->prepare( "SELECT description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $id ) );
				break;
			case 'option':
				$v = self::one( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", (string) $place['key'] ) );
				break;
			case 'wpml_string':
			case 'wpml_translation':
				$table = self::wpml_table( 'wpml_string' === $place['kind'] ? 'strings' : 'string_translations' );
				$v     = null === $table ? null : self::one( $wpdb->prepare( "SELECT value FROM $table WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name.
				break;
			default:
				$v = null;
		}
		return null === $v ? null : (string) $v;
	}

	/**
	 * The one value a query selects, or null when it finds no row. Unlike $wpdb->get_var(), an empty value stays
	 * an empty string, so a place a fix emptied is still a place.
	 *
	 * @param string|null $sql Prepared SQL.
	 */
	private static function one( ?string $sql ): ?string {
		global $wpdb;
		if ( null === $sql || '' === $sql ) {
			return null;
		}
		$row   = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- prepared by the caller.
		$value = is_array( $row ) ? reset( $row ) : null;
		return null === $value || false === $value ? null : (string) $value;
	}

	/**
	 * Stores post content through wp_update_post(), so a revision is kept, with the post's status and dates as
	 * stored: on save WordPress would publish a scheduled post whose time has passed (at once, or through the
	 * publish event it schedules at the past date), and give a draft today's date.
	 *
	 * Whether the write happened is read from the stored row, never from what wp_update_post() answers: WordPress
	 * can write the row and still answer with an error, and a fix that changed the row must be able to undo it.
	 * True when the stored row changed (see took()); false means the row is as it was.
	 *
	 * @param int    $id    Post id.
	 * @param string $value Raw content.
	 */
	private static function write_post( int $id, string $value ): bool {
		$place  = array(
			'kind' => 'post_content',
			'id'   => $id,
		);
		$before = self::read( $place );
		$stored = get_post( $id );
		$keep   = static function ( $data, $postarr ) use ( $id, $stored ) {
			if ( $stored instanceof \WP_Post && is_array( $data ) && (int) ( $postarr['ID'] ?? 0 ) === $id ) {
				$data['post_status']   = $stored->post_status;
				$data['post_date']     = $stored->post_date;
				$data['post_date_gmt'] = $stored->post_date_gmt;
			}
			return $data;
		};
		// A scheduled post whose time has passed: saving it schedules a publish event at its past date, which the
		// next cron run would act on. Its event is put back exactly as it was before the write.
		$missed = $stored instanceof \WP_Post && 'future' === $stored->post_status && strtotime( $stored->post_date_gmt . ' GMT' ) - time() < 60; // As wp_insert_post(): due within a minute.
		$event  = $missed ? wp_next_scheduled( 'publish_future_post', array( $id ) ) : false;
		// Last on purpose: a fix changes the content only, so the stored status and dates win over any plugin
		// that changes them on save, for this one write of this one post.
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
		try {
			wp_update_post(
				array(
					'ID'            => $id,
					'post_content'  => wp_slash( $value ),
					// Empty on purpose: WordPress then neither checks nor rewrites the stored page template. A
					// template the theme no longer has (a theme switch, a builder turned off) would otherwise end
					// the save with an error after the row was written, before the revision and the save hooks.
					'page_template' => '',
				),
				true
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
			if ( $missed ) {
				wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
				if ( false !== $event ) {
					wp_schedule_single_event( (int) $event, 'publish_future_post', array( $id ) );
				}
			}
		}
		return self::took( $before, $value, self::read( $place ) );
	}

	/**
	 * Whether a write changed a stored value, judged by what the place held before and holds now: true when it
	 * holds the value written, or anything other than what it held before (a save filter of the site stored the
	 * value its own way). False means the place is as it was. This is the one rule for "did the write happen",
	 * for a write that answered and for one that threw. With the value from before unknown (null), only the
	 * exact value written counts.
	 *
	 * @param string|null $before Value the place held before the write; null when unknown.
	 * @param string      $value  Value written.
	 * @param string|null $now    Value the place holds now; null when it cannot be read.
	 */
	public static function took( ?string $before, string $value, ?string $now ): bool {
		return null !== $now && ( $now === $value || ( null !== $before && $now !== $before ) );
	}

	/**
	 * Stores a raw value in a place through the WordPress APIs (post content keeps a revision).
	 *
	 * @param array<string,mixed> $place Place.
	 * @param mixed               $value Raw value, as read() returns it.
	 */
	public static function write( array $place, $value ): bool {
		global $wpdb;
		$value = (string) $value;
		$id    = (int) ( $place['id'] ?? 0 );
		switch ( $place['kind'] ) {
			case 'post_content':
				return self::write_post( $id, $value );
			case 'postmeta':
			case 'usermeta':
			case 'termmeta':
				$data = self::stored( $value );
				if ( null === $data ) {
					return false;
				}
				$type = substr( (string) $place['kind'], 0, -4 );
				$ok   = update_metadata_by_mid( $type, (int) $place['mid'], $data ) || self::read( $place ) === $value;
				if ( $ok && 'postmeta' === $place['kind'] && '_elementor_data' === $place['key'] ) {
					ElementorData::clear_post_css( $id );
				}
				return $ok;
			case 'user_url':
				// Not wp_update_user(): esc_url_raw() would turn a /relative link into http:///relative.
				$ok = false !== $wpdb->update( $wpdb->users, array( 'user_url' => $value ), array( 'ID' => $id ) );
				clean_user_cache( $id );
				return $ok;
			case 'term_description':
				$term = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $id ), ARRAY_A );
				if ( ! $term ) {
					return false;
				}
				$ok = false !== $wpdb->update( $wpdb->term_taxonomy, array( 'description' => $value ), array( 'term_taxonomy_id' => $id ) );
				clean_term_cache( (int) $term['term_id'], (string) $term['taxonomy'] );
				return $ok;
			case 'option':
				$data = self::stored( $value );
				if ( null === $data ) {
					return false;
				}
				return update_option( (string) $place['key'], $data ) || self::read( $place ) === $value;
			case 'wpml_string':
			case 'wpml_translation':
				$table = self::wpml_table( 'wpml_string' === $place['kind'] ? 'strings' : 'string_translations' );
				if ( null === $table ) {
					return false;
				}
				$ok = false !== $wpdb->update( $table, array( 'value' => $value ), array( 'id' => $id ) );
				self::clear_wpml_caches();
				return $ok;
		}
		return false;
	}

	/**
	 * A raw value as the WordPress APIs take it (they serialize arrays themselves). Null for a value holding an
	 * object, which is never written.
	 *
	 * @param string $raw Raw value.
	 * @return mixed
	 */
	private static function stored( string $raw ) {
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- classes are never instantiated.
		$data = unserialize( trim( $raw ), array( 'allowed_classes' => false ) );
		if ( false === $data && 'b:0;' !== trim( $raw ) ) {
			return null;
		}
		return self::holds_object( $data ) ? null : $data;
	}

	/**
	 * Whether data holds an object anywhere.
	 *
	 * @param mixed $data Data.
	 */
	private static function holds_object( $data ): bool {
		if ( is_object( $data ) ) {
			return true;
		}
		foreach ( is_array( $data ) ? $data : array() as $v ) {
			if ( self::holds_object( $v ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The transient that keeps the places a panel listed for one finding and address.
	 *
	 * @param int    $finding_id Finding.
	 * @param string $broken     Address.
	 * @param string $purpose    The fix the places are for: '' for Replace link, or another fix type.
	 */
	public static function cache_key( int $finding_id, string $broken, string $purpose = '' ): string {
		return 'strata_places_' . $finding_id . '_' . md5( $broken . ( '' === $purpose ? '' : '|' . $purpose ) );
	}

	/**
	 * Keeps places (labels and locations, never values) for the fix that follows.
	 *
	 * @param int                            $finding_id Finding.
	 * @param string                         $broken     Address.
	 * @param array<int,array<string,mixed>> $places     Places.
	 * @param bool                           $capped     Whether the search stopped early.
	 * @param string                         $purpose    See cache_key().
	 */
	public static function remember( int $finding_id, string $broken, array $places, bool $capped, string $purpose = '' ): void {
		set_transient(
			self::cache_key( $finding_id, $broken, $purpose ),
			array(
				'places' => $places,
				'capped' => $capped,
			),
			self::CACHE_TTL
		);
	}

	/**
	 * The places kept for a finding that still hold the address, or null when none are kept or none still do.
	 *
	 * @param int           $finding_id Finding.
	 * @param string        $broken     Address.
	 * @param callable|null $holds      See find().
	 * @param string        $purpose    See cache_key().
	 * @return array{places:array<int,array<string,mixed>>,capped:bool}|null
	 */
	public static function recall( int $finding_id, string $broken, ?callable $holds = null, string $purpose = '' ): ?array {
		$kept = get_transient( self::cache_key( $finding_id, $broken, $purpose ) );
		if ( ! is_array( $kept ) || empty( $kept['places'] ) || ! is_array( $kept['places'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $kept['places'] as $place ) {
			if ( ! is_array( $place ) || ! isset( $place['kind'], $place['id'], $place['key'], $place['label'] ) ) {
				continue;
			}
			$value = self::read( $place );
			if ( null === $value ) {
				continue;
			}
			if ( null !== $holds ? $holds( $value, $place ) : ( new ValueRewriter( $broken, self::PROBE, self::base( $place ) ) )->touches( $value ) ) {
				$out[] = $place;
			}
		}
		return array() === $out ? null : array(
			'places' => $out,
			'capped' => ! empty( $kept['capped'] ),
		);
	}

	/**
	 * Drops the places kept for a finding.
	 *
	 * @param int    $finding_id Finding.
	 * @param string $broken     Address.
	 * @param string $purpose    See cache_key().
	 */
	public static function forget( int $finding_id, string $broken, string $purpose = '' ): void {
		delete_transient( self::cache_key( $finding_id, $broken, $purpose ) );
	}

	/**
	 * LIKE patterns for a search key: the key followed by a character that ends an address, or the key at the
	 * end of the value, in its plain and its JSON-escaped (\\/) form.
	 *
	 * @param string $key Search key.
	 * @return string[]
	 */
	private static function patterns( string $key ): array {
		global $wpdb;
		if ( self::is_query_key( $key ) ) {
			return array_map(
				static function ( $needle ) use ( $wpdb ) {
					return '%' . $wpdb->esc_like( $needle ) . '%';
				},
				self::query_needles( $key )
			);
		}
		// One cheap pattern when the last path segment is distinctive and reads the same plain, JSON-escaped and
		// URL-encoded: `%don-tinney%`. ValueRewriter::touches() decides exactly afterwards. A non-ASCII segment
		// is stored encoded (caf%C3%A9), raw (café) or as JSON escapes, so it gets one pattern for each form.
		$segments = self::segments( $key );
		if ( null !== $segments ) {
			return array_map(
				static function ( $segment ) use ( $wpdb ) {
					return '%' . $wpdb->esc_like( $segment ) . '%';
				},
				$segments
			);
		}
		// The key is encoded; a copy may also be stored raw (/über-uns/), plain or JSON-escaped.
		$decoded = rawurldecode( $key );
		$forms   = array( $key, str_replace( '/', '\/', $key ) );
		if ( $decoded !== $key && self::is_utf8( $decoded ) ) {
			$forms[] = $decoded;
			$forms[] = str_replace( '/', '\/', $decoded );
			$escaped = self::json_escaped( $decoded );
			$forms[] = $escaped;
			// JSON written with plain slashes still escapes the letters, the form segments() searches.
			$forms[] = str_replace( '\/', '/', $escaped );
		}
		$out = array();
		foreach ( array_unique( $forms ) as $form ) {
			$form  = $wpdb->esc_like( $form );
			$out[] = '%' . $form;
			foreach ( self::KEY_ENDS as $end ) {
				$out[] = '%' . $form . $wpdb->esc_like( $end ) . '%';
			}
		}
		$encodings = array_unique( array( rawurlencode( $key ), rawurlencode( $decoded ) ) );
		foreach ( $encodings as $encoded ) {
			if ( $encoded === $key ) {
				continue;
			}
			$encoded = $wpdb->esc_like( $encoded );
			$out[]   = '%' . $encoded;
			foreach ( self::ENCODED_ENDS as $end ) {
				$out[] = '%' . $encoded . $wpdb->esc_like( $end ) . '%';
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether a key is the query form of a site root address.
	 *
	 * @param string $key Search key.
	 */
	private static function is_query_key( string $key ): bool {
		return '' !== $key && ( '?' === $key[0] || '&' === $key[0] );
	}

	/**
	 * The needles of a query key as stored: the argument (with its `?` when it is the first), plain, and with `?`
	 * and `=` percent-encoded as in vc_link.
	 *
	 * @param string $key Query key.
	 * @return string[]
	 */
	private static function query_needles( string $key ): array {
		$pair = '?' === $key[0] ? $key : substr( $key, 1 );
		return array( $pair, str_replace( array( '?', '=' ), array( '%3F', '%3D' ), $pair ) );
	}

	/**
	 * The forms the last path segment of a key is stored in when one short search on it will do, or null when
	 * the segment is too short or holds characters that read differently in other forms. A segment of 4 or more
	 * characters that rawurlencode() leaves alone is its only form; an encoded non-ASCII segment (caf%C3%A9.jpg)
	 * is also stored as the raw characters, and as JSON escapes by wp_json_encode(), which is how Elementor
	 * writes its data.
	 *
	 * @param string $key Search key.
	 * @return string[]|null
	 */
	private static function segments( string $key ): ?array {
		$segment = (string) substr( $key, (int) strrpos( '/' . $key, '/' ) );
		if ( strlen( $segment ) >= 4 && rawurlencode( $segment ) === $segment ) {
			return array( $segment );
		}
		$decoded = rawurldecode( $segment );
		if ( $decoded !== $segment && strlen( $decoded ) >= 4 && rawurlencode( $decoded ) === $segment ) {
			if ( ! self::is_utf8( $decoded ) ) {
				return array( $segment ); // See is_utf8(): the decoded forms cannot be searched for.
			}
			return array_values( array_unique( array( $segment, $decoded, self::json_escaped( $decoded ) ) ) );
		}
		return null;
	}

	/**
	 * Whether text is valid UTF-8. A decoded address that is not (/caf%E9/ is Latin-1) is never a search form:
	 * WordPress refuses a whole query that holds such bytes, so the search would find nothing at all, and a
	 * column in UTF-8 cannot hold them anyway. The encoded form still finds the link.
	 *
	 * @param string $text Text.
	 */
	private static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}

	/**
	 * Text as json_encode() writes it inside a string by default: non-ASCII as lowercase \uXXXX escapes and
	 * each slash escaped.
	 *
	 * @param string $text Text.
	 */
	private static function json_escaped( string $text ): string {
		$json = json_encode( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the default escaping is the point.
		return false === $json ? $text : (string) substr( $json, 1, -1 );
	}

	/**
	 * A cheap test every value the address is in passes, or null when there is none. With the one pattern
	 * search (`%don-tinney%`) the candidates include every longer slug that starts the same way
	 * (/old-page-1 finds /old-page-12), and the full check decodes each value. A copy of the address always
	 * has the last segment followed by something that cannot continue a slug, or by the end of the value.
	 *
	 * @param string $key Search key.
	 */
	private static function quick( string $key ): ?string {
		if ( self::is_query_key( $key ) ) {
			// The argument is not the start of a longer value (p=12 for p=1234). What comes before it is left to the
			// exact check: the encoded form follows %3F, which ends in a letter.
			$argument = self::any_of( self::query_needles( $key ) );
			// After a digit only another digit makes a longer value, so an address that ends a sentence
			// (/?p=1.) still passes. After anything else a dot may go on with the value (name=my-post.html).
			$value_goes_on = ctype_digit( substr( $key, -1 ) ) ? '[0-9]' : '[A-Za-z0-9_.~-]';
			return '/' . $argument . '(?!' . $value_goes_on . ')/';
		}
		$segments = self::segments( $key );
		if ( null === $segments ) {
			return null;
		}
		$segment      = self::any_of( $segments );
		$slug_goes_on = '[A-Za-z0-9_-]';
		return '/' . $segment . '(?!' . $slug_goes_on . ')/i';
	}

	/**
	 * The part of an expression (delimiter `/`) that matches any one of the texts, each read as it is written.
	 *
	 * @param string[] $texts Texts.
	 */
	private static function any_of( array $texts ): string {
		$literal = array();
		foreach ( $texts as $text ) {
			$literal[] = preg_quote( $text, '/' );
		}
		return '(?:' . implode( '|', $literal ) . ')';
	}

	/**
	 * A WPML String Translation table name when it exists, else null.
	 *
	 * @param string $short strings or string_translations.
	 */
	private static function wpml_table( string $short ): ?string {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_' . $short;
		if ( ! isset( self::$tables[ $table ] ) ) {
			self::$tables[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return self::$tables[ $table ] ? $table : null;
	}

	/**
	 * Whether to search WPML String Translation.
	 */
	private static function wpml_on(): bool {
		if ( null !== self::$wpml ) {
			return self::$wpml;
		}
		return defined( 'WPML_ST_VERSION' ) || defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * WPML strings and their translations.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function wpml( array $likes, bool &$capped ): array {
		if ( ! self::wpml_on() ) {
			return array();
		}
		self::$tables = array(); // Tables can appear or go between searches.
		$strings      = self::wpml_table( 'strings' );
		if ( null === $strings ) {
			return array();
		}
		$out = array();
		$sql = "SELECT id, name, context FROM $strings WHERE {LIKE:value} AND id > %d ORDER BY id LIMIT %d";
		foreach ( self::rows( $sql, 'id', array(), $likes, $capped ) as $r ) {
			$out[] = array(
				'kind'  => 'wpml_string',
				'id'    => (int) $r['id'],
				'key'   => (string) $r['name'],
				/* translators: 1: string name, 2: string context (where WPML found it). */
				'label' => sprintf( __( 'Translatable string: %1$s (%2$s)', 'strata-site-audit' ), (string) $r['name'], (string) $r['context'] ),
			);
		}
		$translations = self::wpml_table( 'string_translations' );
		if ( null === $translations ) {
			return $out;
		}
		$sql = "SELECT t.id, t.language, s.name FROM $translations t INNER JOIN $strings s ON s.id = t.string_id WHERE {LIKE:t.value} AND t.id > %d ORDER BY t.id LIMIT %d";
		foreach ( self::rows( $sql, 'id', array(), $likes, $capped ) as $r ) {
			$out[] = array(
				'kind'  => 'wpml_translation',
				'id'    => (int) $r['id'],
				'key'   => (string) $r['name'],
				/* translators: 1: language code, 2: string name. */
				'label' => sprintf( __( 'String translation (%1$s): %2$s', 'strata-site-audit' ), (string) $r['language'], (string) $r['name'] ),
			);
		}
		return $out;
	}

	/**
	 * Clears WPML's string caches after a write. Built from WPML's documentation (no WPML on the test site):
	 * icl_cache_clear() when present, and the wpml_st_ transients.
	 */
	private static function clear_wpml_caches(): void {
		global $wpdb;
		if ( function_exists( 'icl_cache_clear' ) ) {
			try {
				icl_cache_clear();
			} catch ( \Throwable $e ) {
				unset( $e ); // A failing cache never stops the fix.
			}
		}
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_wpml_st_' ) . '%' ) );
		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
	}

	/**
	 * Rows of one LIKE query, paged by id while the time budget lasts. The SQL holds `{LIKE:column}` for the
	 * patterns (once or more, after every placeholder in $args), then a `%d` for the last id seen and a `%d`
	 * for the page size.
	 *
	 * @param string            $sql    SQL.
	 * @param string            $cursor Column of each row that pages the query.
	 * @param array<int,string> $args   Values for placeholders before the patterns.
	 * @param string[]          $likes  Patterns.
	 * @param bool              $capped Set when rows were left unread.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( string $sql, string $cursor, array $args, array $likes, bool &$capped ): array {
		global $wpdb;
		$groups = array_fill( 0, max( 1, (int) preg_match_all( '/\{LIKE:/', $sql ) ), $likes );
		$sql    = (string) preg_replace_callback(
			'/\{LIKE:([a-z_.]+)\}/',
			static function ( $m ) use ( $likes ) {
				return '( ' . implode( ' OR ', array_fill( 0, count( $likes ), $m[1] . ' LIKE %s' ) ) . ' )';
			},
			$sql
		);
		$out    = array();
		$after  = 0;
		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only table names and placeholders.
			$page = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array_merge( ...$groups ), array( $after, self::SCAN_LIMIT ) ) ), ARRAY_A );
			$out  = array_merge( $out, $page );
			if ( count( $page ) < self::SCAN_LIMIT ) {
				return $out;
			}
			if ( microtime( true ) >= self::$deadline ) {
				$capped = true;
				return $out;
			}
			$last  = end( $page );
			$after = (int) $last[ $cursor ];
		}
	}

	/**
	 * Whether a user belongs to the current site.
	 *
	 * @param int $user_id User id.
	 */
	private static function member( int $user_id ): bool {
		$check = self::$member_check ?? 'is_user_member_of_blog';
		return (bool) call_user_func( $check, $user_id, get_current_blog_id() );
	}

	/**
	 * Placeholders for a list.
	 *
	 * @param array<int,string> $items Items.
	 */
	private static function holders( array $items ): string {
		return implode( ',', array_fill( 0, count( $items ), '%s' ) );
	}

	/**
	 * A post title for a label.
	 *
	 * @param string $title Raw title.
	 */
	private static function title( string $title ): string {
		$title = trim( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
		return '' === $title ? __( '(no title)', 'strata-site-audit' ) : $title;
	}

	/**
	 * Post content and post fields of every post, in one pass: one query finds the posts whose content or
	 * fields hold a pattern, then posts() and post_meta() list the places on just those posts. On a builder
	 * site postmeta is huge, so it is read once per search, never once for content and again for fields.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function post_places( array $likes, bool &$capped ): array {
		global $wpdb;
		$quote = static function ( array $items ) use ( $wpdb ): string {
			return "'" . implode( "','", array_map( array( $wpdb, '_real_escape' ), $items ) ) . "'";
		};
		$st    = $quote( self::SKIP_STATUSES );
		$mk    = $quote( self::SKIP_META );
		$sql   = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type <> 'revision' AND p.post_status NOT IN ($st)
			AND ( {LIKE:p.post_content} OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key NOT IN ($mk) AND {LIKE:m.meta_value} ) )
			AND p.ID > %d ORDER BY p.ID LIMIT %d";
		$ids   = array_map( 'intval', array_column( self::rows( $sql, 'ID', array(), $likes, $capped ), 'ID' ) );
		$posts = array();
		$meta  = array();
		foreach ( array_chunk( $ids, self::SCAN_LIMIT ) as $chunk ) {
			$posts = array_merge( $posts, self::posts( $likes, $capped, $chunk ) );
			$meta  = array_merge( $meta, self::post_meta( $likes, $capped, $chunk ) );
		}
		return array_merge( $posts, $meta );
	}

	/**
	 * Post content.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @param int[]    $only   Only these posts, when given.
	 * @return array<int,array<string,mixed>>
	 */
	private static function posts( array $likes, bool &$capped, array $only = array() ): array {
		global $wpdb;
		$st  = self::holders( self::SKIP_STATUSES );
		$in  = array() === $only ? '' : ' AND ID IN (' . implode( ',', array_map( 'intval', $only ) ) . ')';
		$out = array();
		$sql = "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status NOT IN ($st)$in AND {LIKE:post_content} AND ID > %d ORDER BY ID LIMIT %d";
		foreach ( self::rows( $sql, 'ID', self::SKIP_STATUSES, $likes, $capped ) as $r ) {
			$out[] = array(
				'kind'  => 'post_content',
				'id'    => (int) $r['ID'],
				'key'   => 'post_content',
				/* translators: %s: post title. */
				'label' => sprintf( __( 'Post: %s (content)', 'strata-site-audit' ), self::title( (string) $r['post_title'] ) ),
			);
		}
		return $out;
	}

	/**
	 * Post fields: custom fields, ACF fields, page builder data, menu item links.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @param int[]    $only   Only these posts, when given.
	 * @return array<int,array<string,mixed>>
	 */
	private static function post_meta( array $likes, bool &$capped, array $only = array() ): array {
		global $wpdb;
		$st  = self::holders( self::SKIP_STATUSES );
		$mk  = self::holders( self::SKIP_META );
		$in  = array() === $only ? '' : ' AND m.post_id IN (' . implode( ',', array_map( 'intval', $only ) ) . ')';
		$out = array();
		$sql = "SELECT m.meta_id, m.post_id, m.meta_key, p.post_title FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE p.post_type <> 'revision' AND p.post_status NOT IN ($st) AND m.meta_key NOT IN ($mk)$in AND {LIKE:m.meta_value} AND m.meta_id > %d ORDER BY m.meta_id LIMIT %d";
		foreach ( self::rows( $sql, 'meta_id', array_merge( self::SKIP_STATUSES, self::SKIP_META ), $likes, $capped ) as $r ) {
			$key   = (string) $r['meta_key'];
			$title = self::title( (string) $r['post_title'] );
			if ( '_menu_item_url' === $key ) {
				/* translators: %s: menu item title. */
				$label = sprintf( __( 'Menu item: %s', 'strata-site-audit' ), $title );
			} elseif ( '_elementor_data' === $key ) {
				/* translators: %s: post title. */
				$label = sprintf( __( 'Post: %s (Elementor)', 'strata-site-audit' ), $title );
			} else {
				/* translators: 1: post title, 2: field name. */
				$label = sprintf( __( 'Post: %1$s (field %2$s)', 'strata-site-audit' ), $title, $key );
			}
			$out[] = array(
				'kind'  => 'postmeta',
				'id'    => (int) $r['post_id'],
				'key'   => $key,
				'mid'   => (int) $r['meta_id'],
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * User website fields.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function users( array $likes, bool &$capped ): array {
		global $wpdb;
		$out = array();
		$sql = "SELECT ID, display_name FROM {$wpdb->users} WHERE {LIKE:user_url} AND ID > %d ORDER BY ID LIMIT %d";
		foreach ( self::rows( $sql, 'ID', array(), $likes, $capped ) as $r ) {
			if ( ! self::member( (int) $r['ID'] ) ) {
				continue;
			}
			$out[] = array(
				'kind'  => 'user_url',
				'id'    => (int) $r['ID'],
				'key'   => 'user_url',
				/* translators: %s: user display name. */
				'label' => sprintf( __( 'User profile: %s (website)', 'strata-site-audit' ), (string) $r['display_name'] ),
			);
		}
		return $out;
	}

	/**
	 * User fields: biography, ACF user fields, other profile fields.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function user_meta( array $likes, bool &$capped ): array {
		global $wpdb;
		$mk   = self::holders( self::SKIP_META );
		$out  = array();
		$sql  = "SELECT m.umeta_id, m.user_id, m.meta_key, u.display_name FROM {$wpdb->usermeta} m INNER JOIN {$wpdb->users} u ON u.ID = m.user_id
			WHERE m.meta_key NOT IN ($mk) AND {LIKE:m.meta_value} AND m.umeta_id > %d ORDER BY m.umeta_id LIMIT %d";
		$base = preg_quote( $wpdb->base_prefix, '/' );
		$role = '/^' . $base . '(\d+_)?(capabilities|user_level)$/';
		foreach ( self::rows( $sql, 'umeta_id', self::SKIP_META, $likes, $capped ) as $r ) {
			$key = (string) $r['meta_key'];
			if ( preg_match( $role, $key ) ) {
				continue;
			}
			// A field another site of the network keeps under its own table prefix.
			if ( preg_match( '/^' . $base . '(\d+)_/', $key, $m ) && get_current_blog_id() !== (int) $m[1] ) {
				continue;
			}
			if ( ! self::member( (int) $r['user_id'] ) ) {
				continue;
			}
			$name  = (string) $r['display_name'];
			$out[] = array(
				'kind'  => 'usermeta',
				'id'    => (int) $r['user_id'],
				'key'   => $key,
				'mid'   => (int) $r['umeta_id'],
				'label' => 'description' === $key
					/* translators: %s: user display name. */
					? sprintf( __( 'User profile: %s (bio)', 'strata-site-audit' ), $name )
					/* translators: 1: user display name, 2: field name. */
					: sprintf( __( 'User profile: %1$s (field %2$s)', 'strata-site-audit' ), $name, $key ),
			);
		}
		return $out;
	}

	/**
	 * Term descriptions.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function terms( array $likes, bool &$capped ): array {
		global $wpdb;
		$out = array();
		$sql = "SELECT tt.term_taxonomy_id, t.name FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE {LIKE:tt.description} AND tt.term_taxonomy_id > %d ORDER BY tt.term_taxonomy_id LIMIT %d";
		foreach ( self::rows( $sql, 'term_taxonomy_id', array(), $likes, $capped ) as $r ) {
			$out[] = array(
				'kind'  => 'term_description',
				'id'    => (int) $r['term_taxonomy_id'],
				'key'   => 'description',
				/* translators: %s: category or tag name. */
				'label' => sprintf( __( 'Term: %s (description)', 'strata-site-audit' ), self::title( (string) $r['name'] ) ),
			);
		}
		return $out;
	}

	/**
	 * Term fields.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function term_meta( array $likes, bool &$capped ): array {
		global $wpdb;
		$mk  = self::holders( self::SKIP_META );
		$out = array();
		$sql = "SELECT m.meta_id, m.term_id, m.meta_key, t.name FROM {$wpdb->termmeta} m INNER JOIN {$wpdb->terms} t ON t.term_id = m.term_id
			WHERE m.meta_key NOT IN ($mk) AND {LIKE:m.meta_value} AND m.meta_id > %d ORDER BY m.meta_id LIMIT %d";
		foreach ( self::rows( $sql, 'meta_id', self::SKIP_META, $likes, $capped ) as $r ) {
			$key   = (string) $r['meta_key'];
			$out[] = array(
				'kind'  => 'termmeta',
				'id'    => (int) $r['term_id'],
				'key'   => $key,
				'mid'   => (int) $r['meta_id'],
				/* translators: 1: category or tag name, 2: field name. */
				'label' => sprintf( __( 'Term: %1$s (field %2$s)', 'strata-site-audit' ), self::title( (string) $r['name'] ), $key ),
			);
		}
		return $out;
	}

	/**
	 * Options: classic widgets, theme settings, Customizer and plugin settings.
	 *
	 * @param string[] $likes  Patterns.
	 * @param bool     $capped Capped flag.
	 * @return array<int,array<string,mixed>>
	 */
	private static function options( array $likes, bool &$capped ): array {
		global $wpdb;
		$skip     = array_merge( self::SKIP_OPTIONS, array( $wpdb->get_blog_prefix() . 'user_roles' ) );
		$prefixes = array_map(
			static function ( $p ) use ( $wpdb ) {
				return $wpdb->esc_like( $p ) . '%';
			},
			self::SKIP_OPTION_PREFIXES
		);
		$names    = self::holders( $skip );
		$not_like = implode( ' AND ', array_fill( 0, count( $prefixes ), 'option_name NOT LIKE %s' ) );
		$out      = array();
		$sql      = "SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name NOT IN ($names) AND $not_like AND {LIKE:option_value} AND option_id > %d ORDER BY option_id LIMIT %d";
		foreach ( self::rows( $sql, 'option_id', array_merge( $skip, $prefixes ), $likes, $capped ) as $r ) {
			$name = (string) $r['option_name'];
			foreach ( self::SKIP_OPTION_PREFIXES as $p ) {
				if ( 0 === strpos( $name, $p ) ) {
					continue 2;
				}
			}
			if ( 0 === strpos( $name, 'widget_' ) ) {
				/* translators: %s: widget type, such as text or custom_html. */
				$label = sprintf( __( 'Widget: %s', 'strata-site-audit' ), substr( $name, 7 ) );
			} elseif ( 0 === strpos( $name, 'theme_mods_' ) ) {
				$label = __( 'Theme settings', 'strata-site-audit' );
			} else {
				/* translators: %s: option name. */
				$label = sprintf( __( 'Setting: %s', 'strata-site-audit' ), $name );
			}
			$out[] = array(
				'kind'  => 'option',
				'id'    => 0,
				'key'   => $name,
				'label' => $label,
			);
		}
		return $out;
	}
}
