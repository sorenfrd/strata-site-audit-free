<?php
/**
 * URL normalization for the crawler.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves relative URLs and produces one canonical form per URL. Pure PHP, no WordPress calls.
 */
class UrlNormalizer {
	/**
	 * Path extensions of files (documents, media, fonts, scripts, styles), checked without their body.
	 */
	const FILE_EXTENSIONS = array( 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'rtf', 'zip', 'gz', 'rar', '7z', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'heic', 'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'm4v', 'mov', 'webm', 'avi', 'wmv', 'css', 'js', 'mjs', 'map', 'json', 'xml', 'woff', 'woff2', 'ttf', 'otf', 'eot' );

	/** @var string */
	private $home_host;
	/** @var string */
	private $home_path;
	/**
	 * Folders under this site's address that belong to other sites (see leave_out()).
	 *
	 * @var string[]
	 */
	private $others = array();

	/**
	 * @param string $home_url Site home URL.
	 */
	public function __construct( string $home_url ) {
		$p               = parse_url( $home_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure class, no WP dependency.
		$this->home_host = $this->host_key( (string) ( $p['host'] ?? '' ), isset( $p['port'] ) ? (int) $p['port'] : null, (string) ( $p['scheme'] ?? 'http' ) );
		$this->home_path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
	}

	/**
	 * Names the folders of other sites that sit under this site's address: on a network in sub-folders the
	 * main site at example.com holds example.com/shop/, which is another site with its own audit. in_site()
	 * then answers false for them. A folder that is not under this site's own, or is its own, changes nothing.
	 *
	 * @param string[] $paths Paths of the other sites, such as `/shop/`.
	 * @return $this
	 */
	public function leave_out( array $paths ): self {
		$this->others = array();
		foreach ( $paths as $path ) {
			$path = rtrim( (string) $path, '/' );
			if ( '' !== $path && $path !== $this->home_path && ( '' === $this->home_path || 0 === strpos( $path, $this->home_path . '/' ) ) ) {
				$this->others[] = $path;
			}
		}
		return $this;
	}

	/**
	 * Absolute canonical URL, or null for things that are not web links.
	 *
	 * @param string $url  Raw URL.
	 * @param string $base Page URL it was found on.
	 */
	public function normalize( string $url, string $base ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		// A tab or line break inside an address is dropped, as browsers do (parse_url() would turn it into "_").
		$url = str_replace( array( "\r", "\n", "\t" ), '', $url );
		if ( '' === $url || '#' === $url[0] ) {
			return null;
		}
		if ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', $url, $m ) && ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$b = parse_url( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( 0 === strpos( $url, '//' ) ) {
			$url = ( $b['scheme'] ?? 'https' ) . ':' . $url;
		}
		if ( '/' === $url[0] ) {
			// A root-relative path like /time/10:30/ makes parse_url() fail; put a host in front and keep the rest.
			$u = parse_url( 'http://placeholder.invalid' . $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( is_array( $u ) ) {
				unset( $u['scheme'], $u['host'], $u['port'], $u['user'], $u['pass'] );
			}
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) ) {
			// A relative address such as "times/10:30" or "?t=10:30": parse_url() would read a host and a port
			// into it. Put a host in front, keep the rest, and take the slash that was added off the path again.
			$added = '?' === $url[0] ? '' : '/';
			$u     = parse_url( 'http://placeholder.invalid' . $added . $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( is_array( $u ) ) {
				unset( $u['scheme'], $u['host'], $u['port'], $u['user'], $u['pass'] );
				if ( '' !== $added && isset( $u['path'] ) ) {
					$u['path'] = (string) substr( $u['path'], 1 );
				}
			}
		} else {
			$u = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		}
		if ( false === $u ) {
			return null;
		}
		if ( ! isset( $u['scheme'] ) ) {
			if ( ! isset( $b['scheme'], $b['host'] ) ) {
				return null;
			}
			$u['scheme'] = $b['scheme'];
			$u['host']   = $b['host'];
			if ( isset( $b['port'] ) ) {
				$u['port'] = $b['port'];
			}
			$path = (string) ( $u['path'] ?? '' );
			if ( '' === $path ) {
				$u['path'] = (string) ( $b['path'] ?? '/' );
				if ( ! isset( $u['query'] ) && isset( $b['query'] ) ) {
					$u['query'] = $b['query'];
				}
			} elseif ( '/' !== $path[0] ) {
				$dir       = (string) ( $b['path'] ?? '/' );
				$dir       = substr( $dir, 0, (int) strrpos( $dir, '/' ) + 1 );
				$u['path'] = $dir . $path;
			}
		}
		$scheme = strtolower( (string) $u['scheme'] );
		$host   = strtolower( (string) ( $u['host'] ?? '' ) );
		if ( '' === $host ) {
			return null;
		}
		$port = isset( $u['port'] ) ? (int) $u['port'] : null;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = null;
		}
		$path  = $this->encode_path( $this->remove_dots( '' === (string) ( $u['path'] ?? '' ) ? '/' : (string) $u['path'] ) );
		$query = isset( $u['query'] ) && '' !== $u['query'] ? '?' . str_replace( ' ', '%20', $u['query'] ) : '';
		return $scheme . '://' . $host . ( null === $port ? '' : ':' . $port ) . $path . $query;
	}

	/** Query arguments of links that do something when followed: shop carts and wishlists, comment replies, anything signed with a nonce. */
	const ACTION_ARGS = array( 'add-to-cart', 'remove_item', 'undo_item', 'add_to_wishlist', 'remove_from_wishlist', 'replytocom', '_wpnonce' );

	/**
	 * Whether following a link does something instead of showing a page: it puts a product in a cart, removes
	 * one, opens a reply form (the same page again, once per comment), or carries a nonce. The crawl leaves
	 * these alone: they are not pages, and asking for them changes carts and starts sessions.
	 *
	 * @param string $abs Absolute URL.
	 */
	public static function is_action( string $abs ): bool {
		$query = (string) parse_url( $abs, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( '' === $query ) {
			return false;
		}
		$args = array();
		parse_str( $query, $args );
		return array() !== array_intersect( array_keys( $args ), self::ACTION_ARGS );
	}

	/**
	 * Whether an address carries a query parameter from a list of names to ignore (tracking parameters such as
	 * `utm_source`). A name may end in `*` to stand for every name that starts with what is before it. Names are
	 * matched whatever their case; a value is never a name.
	 *
	 * The crawl checks such a link under the address as written and does not read it as a page: it is the same
	 * page as the address without the parameter, which is read when something links to it.
	 *
	 * @param string   $abs   Absolute URL.
	 * @param string[] $names Parameter names, such as `utm_*` or `fbclid`.
	 */
	public static function has_ignored_param( string $abs, array $names ): bool {
		if ( array() === $names ) {
			return false;
		}
		$query = (string) parse_url( $abs, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( '' === $query ) {
			return false;
		}
		$args = array();
		parse_str( $query, $args );
		foreach ( array_keys( $args ) as $arg ) {
			$arg = strtolower( (string) $arg );
			foreach ( $names as $name ) {
				$name = strtolower( trim( (string) $name ) );
				if ( '' === $name || '*' === $name ) {
					continue;
				}
				if ( '*' === substr( $name, -1 ) ? 0 === strpos( $arg, substr( $name, 0, -1 ) ) : $arg === $name ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether an absolute URL is a page of this site: internal, and at or under the folder the site lives in.
	 * A site in a folder (example.com/blog, or a site of a network in sub-folders) shares its host with other
	 * sites, whose pages are theirs to audit, and so does the main site of such a network with the sites in
	 * its folders (leave_out()). The crawl reads only pages in the site; is_internal() stays the
	 * rule for everything else, since uploads and theme files of the site can sit outside its folder.
	 *
	 * @param string $abs Absolute URL.
	 */
	public function in_site( string $abs ): bool {
		if ( ! $this->is_internal( $abs ) ) {
			return false;
		}
		$path = (string) parse_url( $abs, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		foreach ( $this->others as $other ) {
			if ( $path === $other || 0 === strpos( $path, $other . '/' ) ) {
				return false;
			}
		}
		if ( '' === $this->home_path ) {
			return true;
		}
		return $path === $this->home_path || 0 === strpos( $path, $this->home_path . '/' );
	}

	/**
	 * Whether an absolute URL belongs to this site (same host ignoring www, same port).
	 *
	 * @param string $abs Absolute URL.
	 */
	public function is_internal( string $abs ): bool {
		$p = parse_url( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! isset( $p['host'] ) ) {
			return false;
		}
		return $this->host_key( (string) $p['host'], isset( $p['port'] ) ? (int) $p['port'] : null, (string) ( $p['scheme'] ?? 'http' ) ) === $this->home_host;
	}

	/**
	 * Whether a URL's path ends in a file extension (query and fragment ignored, any case).
	 *
	 * @param string $url URL.
	 */
	public static function is_file_url( string $url ): bool {
		$path = parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure class, no WP dependency.
		if ( ! is_string( $path ) ) {
			return false;
		}
		$name = (string) substr( $path, (int) strrpos( '/' . $path, '/' ) );
		$dot  = strrpos( $name, '.' );
		if ( false === $dot ) {
			return false;
		}
		return in_array( strtolower( substr( $name, $dot + 1 ) ), self::FILE_EXTENSIONS, true );
	}

	/**
	 * Whether nothing but a fragment follows the address in a trimmed value: either there is no `#`, or what
	 * follows it holds no whitespace, control character, `<`, `>` or double quote. Anything else is read as part of
	 * the fragment (raw non-ASCII anchors, brackets, a second `#`, percent escapes of any kind), because such
	 * anchors are written in stored links all the time. A space, a line break or markup after the `#` means the
	 * value goes on past the address and is not a bare address.
	 *
	 * @param string $value Trimmed value.
	 */
	public static function ends_in_a_fragment_only( string $value ): bool {
		$hash = strpos( $value, '#' );
		if ( false === $hash ) {
			return true;
		}
		$fragment = substr( $value, $hash + 1 );
		// A failed match (invalid UTF-8) is not a clean fragment either, so only a plain 0 counts.
		return 0 === preg_match( '/[\x00-\x20\x7f<>"]/', $fragment ) && 0 === preg_match( '/\p{Z}/u', $fragment );
	}

	/**
	 * Path of an absolute URL.
	 *
	 * @param string $abs Absolute URL.
	 */
	public function path( string $abs ): string {
		$path = parse_url( $abs, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		return is_string( $path ) && '' !== $path ? $path : '/';
	}

	/**
	 * Whether the URL path starts with one of the excluded paths (segment boundary), relative to the home path.
	 *
	 * @param string   $abs   Absolute URL.
	 * @param string[] $paths Excluded paths.
	 */
	public function is_excluded( string $abs, array $paths ): bool {
		$path = $this->path( $abs );
		if ( '' !== $this->home_path && 0 === strpos( $path, $this->home_path . '/' ) ) {
			$path = substr( $path, strlen( $this->home_path ) );
		}
		return self::path_excluded( $path, $paths );
	}

	/**
	 * Whether a path equals or sits under an excluded path (segment boundary, or a query right after it).
	 *
	 * @param string   $path  Path relative to the home path, starting with a slash.
	 * @param string[] $paths Excluded paths.
	 */
	public static function path_excluded( string $path, array $paths ): bool {
		foreach ( $paths as $ex ) {
			$ex = '/' . trim( (string) $ex, '/' );
			if ( '/' === $ex ) {
				continue;
			}
			if ( $path === $ex || 0 === strpos( $path, $ex . '/' ) || 0 === strpos( $path, $ex . '?' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Host identity for comparisons.
	 *
	 * @param string   $host   Host.
	 * @param int|null $port   Port.
	 * @param string   $scheme Scheme.
	 */
	private function host_key( string $host, ?int $port, string $scheme ): string {
		$host = strtolower( $host );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		unset( $scheme );
		if ( null === $port || 80 === $port || 443 === $port ) {
			return $host;
		}
		return $host . ':' . $port;
	}

	/**
	 * RFC 3986 dot-segment removal.
	 *
	 * @param string $path Path.
	 */
	private function remove_dots( string $path ): string {
		$out = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
				continue;
			}
			$out[] = $seg;
		}
		$result = implode( '/', $out );
		if ( preg_match( '#/\.\.?$#', $path ) ) {
			$result .= '/';
		}
		return '' === $result ? '/' : ( '/' === $result[0] ? $result : '/' . $result );
	}

	/**
	 * Percent-encodes spaces and non-ASCII bytes, keeping existing escapes.
	 *
	 * @param string $path Path.
	 */
	private function encode_path( string $path ): string {
		return (string) preg_replace_callback(
			'/[^\x21-\x7E]/',
			static function ( $m ) {
				return '%' . strtoupper( bin2hex( $m[0] ) );
			},
			$path
		);
	}
}
