<?php
/**
 * Checks an address a person typed before Strata writes it into the site.
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Redirect\RedirectSources;
use Strata\Repository\StrataRedirectRepository;

/**
 * One rule for every address Strata writes from a person's input (Replace link, Create redirect, the Pro 404
 * redirect): an http or https URL with a host, or a path on this site that starts with a single slash. Nothing
 * else is written, so no javascript:, data: or protocol-relative //host address can reach the site, even with
 * kses off. And one loop check for every redirect Strata creates.
 */
final class RedirectTarget {
	/** Hops followed through existing redirects when looking for a loop. */
	const MAX_HOPS = 10;

	/**
	 * The address cleaned the way WordPress stores URLs, or null when it is not an http(s) URL or a site path.
	 *
	 * @param string $raw Address as typed.
	 */
	public static function clean( string $raw ): ?string {
		$raw = trim( $raw );
		// Control characters, backslashes (browsers read them as slashes), quotes, angle brackets and spaces are
		// never part of an address a person means; refusing them beats silently changing what was typed.
		if ( '' === $raw || preg_match( '/[\\\\\x00-\x20\x7f"\'<>`]/', $raw ) ) {
			return null;
		}
		if ( '/' === $raw[0] ) {
			if ( 0 === strpos( $raw, '//' ) ) {
				return null; // Protocol relative: another host.
			}
		} elseif ( ! preg_match( '#^https?://[^/?\#@]+(?:[/?\#]|$)#i', $raw ) ) {
			return null;
		}
		$clean = esc_url_raw( $raw, array( 'http', 'https' ) );
		return '' === $clean ? null : $clean;
	}

	/**
	 * Why a redirect for this address cannot be made, or null. Strata's redirects match the path only, so an
	 * address told apart by its query string would send every visit to its path away. An address with a query
	 * string is refused when
	 * - its path is the site root or any .php script, or
	 * - the query holds a WordPress query variable (p, page_id, cat, s, a post type or taxonomy), or
	 * - the path alone works: a post resolves for it, or the link row of the current scan answered 2xx.
	 * An address with a query whose path is itself gone, or with no query, is not refused.
	 *
	 * @param string $url Address or site path.
	 */
	public static function query_refusal( string $url ): ?string {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return null;
		}
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$rel   = self::home_relative( $path );
		$vars  = array();
		$slash = '/' === substr( $path, -1 );
		parse_str( $query, $vars );
		$told_apart = '' === $rel
			|| '.php' === strtolower( substr( $rel, -4 ) )
			|| array() !== array_intersect( array_keys( $vars ), self::query_variables() )
			|| self::path_works( $rel, $slash );
		if ( ! $told_apart ) {
			return null;
		}
		return sprintf(
			/* translators: %s: URL path. */
			__( 'This address is told apart by its query string, and a redirect matches the path only, so it would redirect every visit to %s. Fix the link instead.', 'strata-site-audit' ),
			'' === $path ? '/' : $path
		);
	}

	/**
	 * Why an address cannot be the source of a redirect whatever its query string, or null: it is the site root
	 * (with or without the trailing slash, below the home path on a site in a sub-folder). Strata's redirects
	 * match the path only, so a redirect from the root would catch the home page.
	 *
	 * @param string $url Address or site path.
	 */
	public static function root_refusal( string $url ): ?string {
		if ( '' !== self::home_relative( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return null;
		}
		return __( 'A redirect from the site root would catch the home page, so Strata does not add one. Fix the link instead.', 'strata-site-audit' );
	}

	/**
	 * Why an address cannot be the source of a redirect whatever its target, or null: its path is longer than a
	 * rule in the table of Strata itself holds (StrataRedirectRepository::SOURCE_MAX characters as stored). The
	 * database would refuse the row or cut the path, and a cut path is another address.
	 *
	 * The limit is that of this one table. When the sources are given and the rule would be written by another
	 * redirect plugin (RedirectSources::writable()), nothing is refused here: that plugin has its own storage
	 * and gives its own answer. The plugin is asked for only when the path is too long, so an ordinary address
	 * costs the length count and nothing else.
	 *
	 * @param string               $url     Address or site path.
	 * @param RedirectSources|null $sources Where the rule would be written, or null for the table of Strata itself.
	 */
	public static function length_refusal( string $url, ?RedirectSources $sources = null ): ?string {
		if ( ! StrataRedirectRepository::too_long( $url ) ) {
			return null;
		}
		if ( null !== $sources && 'strata' !== $sources->writable()->id() ) {
			return null;
		}
		return __( 'This address is too long for a redirect rule (255 characters at most).', 'strata-site-audit' );
	}

	/**
	 * Why a path from the visitor 404 log cannot get a redirect, or null. The log keeps the path only, so a
	 * request for /?p=123 or /index.php?p=123 is logged as / or /index.php, and a redirect from either would catch
	 * every visit to the site root. Any other logged path is accepted: it was a 404, so it does not work now.
	 *
	 * @param string $path Logged path.
	 */
	public static function logged_404_refusal( string $path ): ?string {
		if ( ! self::logged_as_root( $path ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: URL path. */
			__( 'The 404 log does not keep query strings, so this may be a request such as /?p=123. A redirect from %s would catch every visit to the site root, so it was not added.', 'strata-site-audit' ),
			'' === $path ? '/' : $path
		);
	}

	/**
	 * The same reason as logged_404_refusal(), in the words for a list that shows it before anyone tried to add
	 * the redirect; null for a path a redirect can start from. There is one reason only: the path is what the log
	 * keeps of a request for the site root.
	 *
	 * @param string $path Logged path.
	 */
	public static function logged_404_note( string $path ): ?string {
		if ( ! self::logged_as_root( $path ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: URL path. */
			__( 'The log drops query strings, so a redirect from %s would catch every visit to the site root.', 'strata-site-audit' ),
			'' === $path ? '/' : $path
		);
	}

	/**
	 * Whether a logged path is the site root or its index.php: what the log keeps of /?p=123 and /index.php?p=123.
	 *
	 * @param string $path Logged path.
	 */
	private static function logged_as_root( string $path ): bool {
		$rel = strtolower( self::home_relative( $path ) );
		return '' === $rel || 'index.php' === $rel;
	}

	/**
	 * A site path without the home sub-path and the slashes around it: shop/ on /blog/shop/ of a site at /blog.
	 *
	 * @param string $path Path of an address.
	 */
	public static function home_relative( string $path ): string {
		$rel  = trim( $path, '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === stripos( $rel . '/', $home . '/' ) ) {
			$rel = trim( substr( $rel, strlen( $home ) ), '/' );
		}
		return $rel;
	}

	/**
	 * Whether the path without its query is an address that works: a post visitors can view resolves for it, or the
	 * current scan's link row for it answered 2xx. The crawl records an address as the page linked it, so the row
	 * is looked up with and without the trailing slash, both in one query.
	 *
	 * A post counts when visitors can view it: published, or in a status a plugin registered as public. A draft,
	 * a private, pending or scheduled post does not: WordPress resolves it for the admin who is logged in, and
	 * visitors get a 404 there. An attachment is as viewable as the post it is attached to, and viewable when
	 * unattached (get_post_status() answers that for `inherit`). The status is read from the post
	 * url_to_postid() loaded, so the check asks the database nothing more; only an attachment whose parent is
	 * not in the cache costs one read of the parent.
	 *
	 * @param string $rel   Path below the home URL, without slashes around it; never empty.
	 * @param bool   $slash Whether the address ended in a slash.
	 */
	private static function path_works( string $rel, bool $slash ): bool {
		$bare    = home_url( '/' . $rel );
		$slashed = $bare . '/';
		$post    = url_to_postid( $slash ? $slashed : $bare );
		if ( $post > 0 && is_post_status_viewable( (string) get_post_status( $post ) ) ) {
			return true;
		}
		$scan = self::links_scan();
		if ( null === $scan ) {
			return false;
		}
		return ( new \Strata\Repository\LinkRepository() )->any_answered_ok( $scan, array( $bare, $slashed ) );
	}

	/**
	 * Whether the current scan followed a redirect from this address: its link row has hops. An address that
	 * redirected then and is reported broken is broken through that redirect.
	 *
	 * @param string $url Address as the finding holds it.
	 */
	public static function redirected_at_scan( string $url ): bool {
		$scan = self::links_scan();
		if ( null === $scan ) {
			return false;
		}
		$row = ( new \Strata\Repository\LinkRepository() )->get( $scan, $url );
		return null !== $row && array() !== (array) ( $row['hops'] ?? array() );
	}

	/**
	 * The scan the current view reads link rows from, or null. One lookup of the latest finished scan per call;
	 * the view itself is built once per scan and kept in the runtime cache (the request's, unless an object cache
	 * persists it, and a finished scan's map does not change).
	 */
	private static function links_scan(): ?int {
		$scans  = new \Strata\Repository\ScanRepository();
		$latest = $scans->latest_completed();
		if ( null === $latest ) {
			return null;
		}
		$key  = 'links_scan_of_' . $latest;
		$kept = wp_cache_get( $key, 'strata_redirect_target' );
		if ( false === $kept ) {
			$view = $scans->view( $latest );
			$kept = null === $view ? 0 : (int) $view->scan_for( 'links' );
			wp_cache_set( $key, $kept, 'strata_redirect_target', 60 );
		}
		return (int) $kept > 0 ? (int) $kept : null;
	}

	/**
	 * Names WordPress reads from a query string as part of the request.
	 *
	 * @return string[]
	 */
	private static function query_variables(): array {
		global $wp;
		$names = isset( $wp->public_query_vars ) ? (array) $wp->public_query_vars : array();
		return array_values( array_unique( array_merge( $names, self::object_variables() ) ) );
	}

	/**
	 * Query variables that name one object (post, page, attachment, a public post type or taxonomy entry), in
	 * the order a link is most likely to be told apart by them.
	 *
	 * @return string[]
	 */
	public static function object_variables(): array {
		$names = array( 'p', 'page_id', 'attachment_id', 'name', 'pagename' );
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$names[] = $type->query_var;
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$names[] = $taxonomy->query_var;
		}
		return array_values( array_filter( array_map( 'strval', $names ) ) );
	}

	/**
	 * Why a redirect from $from to $target would loop, or null. It loops when the target is the page itself, or
	 * when redirects that already exist lead from the target back to it.
	 *
	 * @param string               $from    Path being redirected.
	 * @param string               $target  Target, a site path or a URL.
	 * @param RedirectSources|null $sources Existing redirects to follow, or null to check the target alone.
	 */
	public static function loop( string $from, string $target, ?RedirectSources $sources = null ): ?string {
		$start = self::local( $from );
		$next  = self::local( $target );
		if ( null === $start || null === $next ) {
			return null; // Another site: it cannot lead back here through this site's redirects.
		}
		if ( $next === $start ) {
			return __( 'The target is the page itself; that redirect would loop.', 'strata-site-audit' );
		}
		if ( null === $sources ) {
			return null;
		}
		$rules = array();
		foreach ( $sources->redirects() as $r ) {
			if ( ! $r->regex && $r->enabled ) {
				$key = self::local( $r->from );
				if ( null !== $key && ! isset( $rules[ $key ] ) ) {
					$rules[ $key ] = $r->to;
				}
			}
		}
		$seen = array( $next => true );
		for ( $hop = 0; $hop < self::MAX_HOPS && isset( $rules[ $next ] ); $hop++ ) {
			$next = self::local( $rules[ $next ] );
			if ( null === $next ) {
				return null;
			}
			if ( $next === $start ) {
				return sprintf(
					/* translators: %s: the target path. */
					__( 'A redirect that already exists sends %s back to this page, so the new redirect would loop. Pick another target.', 'strata-site-audit' ),
					$target
				);
			}
			if ( isset( $seen[ $next ] ) ) {
				return null; // A loop among other pages; this page is not part of it.
			}
			$seen[ $next ] = true;
		}
		return null;
	}

	/**
	 * A path on this site in the form redirects store it, or null for an address on another host.
	 *
	 * @param string $url Path or URL.
	 */
	private static function local( string $url ): ?string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' !== $host && strtolower( $host ) !== strtolower( $home ) ) {
			return null;
		}
		return strtolower( StrataRedirectRepository::normalize( $url ) );
	}
}
