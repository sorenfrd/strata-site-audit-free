<?php
/**
 * Finds media references in content, page builder data and CSS.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Pure extraction helpers plus a cached URL to attachment lookup.
 */
final class MediaReferences {
	/** Longest side in pixels of a resized copy that is still within the audit's limit (MediaScanner::MAX_PIXELS). */
	const MAX_PIXELS = 2560;

	/**
	 * Blocks whose attributes name attachments.
	 */
	const BLOCKS = 'image|cover|media-text|gallery|video|audio|file';

	/** Bytes of CSS searched for url() at a time, and how far each piece runs into the next (see from_css()). */
	const CSS_PIECE   = 65536;
	const CSS_OVERLAP = 4096;

	/**
	 * URL lookups already made in this request.
	 *
	 * @var array<string,int>
	 */
	private static $cache = array();

	/**
	 * Clears the lookup cache (tests and long-running processes).
	 */
	public static function reset(): void {
		self::$cache = array();
	}

	/**
	 * References in post content. Each entry has an id or a url, and alt: true when the tag has a
	 * non-empty alt, false when the image relies on the attachment's alt text, null when alt does not apply.
	 *
	 * @param string $html Post content.
	 * An img tag's entries also carry full: whether the page loads the original file there (tag_serves_full()).
	 *
	 * @return array<int, array{id?: int, url?: string, alt: ?bool, full?: ?bool}>
	 */
	public static function from_content( string $html ): array {
		$out = array();
		if ( preg_match_all( '/<img\b[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				$alt  = preg_match( '/\balt\s*=\s*(["\'])(.*?)\1/is', $tag, $a ) ? '' !== trim( html_entity_decode( $a[2], ENT_QUOTES ) ) : false;
				$full = self::tag_serves_full( $tag );
				$ids  = preg_match_all( '/\bwp-image-(\d+)\b/', $tag, $m ) ? array_values( array_unique( array_map( 'intval', $m[1] ) ) ) : array();
				if ( count( $ids ) > 1 ) {
					// Image classes of more than one attachment: the file the tag loads says which one it shows
					// (shown_attachment(), the rule Add alt text fills by). The other classes are still uses of
					// their attachments, but the tag's alt says nothing about them. When the file is of none of
					// them the tag is left alone by the fix, so its alt counts for no attachment.
					$src   = preg_match( '/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $s ) ? html_entity_decode( $s[2], ENT_QUOTES ) : '';
					$shown = self::shown_attachment( $ids, $src );
					foreach ( $ids as $id ) {
						$out[] = $id === $shown
							? array(
								'id'   => $id,
								'alt'  => $alt,
								'full' => $full,
							)
							: array(
								'id'  => $id,
								'alt' => null,
							);
					}
					if ( 0 === $shown ) {
						$alt = null;
					}
				} elseif ( array() !== $ids ) {
					$out[] = array(
						'id'   => $ids[0],
						'alt'  => $alt,
						'full' => $full,
					);
				}
				foreach ( self::tag_urls( $tag ) as $url ) {
					$out[] = array(
						'url'  => $url,
						'alt'  => $alt,
						'full' => $full,
					);
				}
			}
		}
		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', $html, $links ) ) {
			foreach ( $links[2] as $href ) {
				$href = html_entity_decode( $href, ENT_QUOTES );
				if ( self::in_uploads( $href ) ) {
					$out[] = array(
						'url' => $href,
						'alt' => null,
					);
				}
			}
		}
		// Any other mention of a file in the uploads folder: a background in an inline style, a video, a
		// data attribute, a URL in text. Each is a use, as it is for the check made before a file is trashed.
		$seen = array_flip( array_filter( array_column( $out, 'url' ) ) );
		foreach ( self::mentions( $html ) as $url ) {
			if ( ! isset( $seen[ $url ] ) ) {
				$out[] = array(
					'url' => $url,
					'alt' => null,
				);
			}
		}
		if ( preg_match_all( '/<!--\s+wp:(' . self::BLOCKS . ')\s+(\{.*?\})\s+\/?-->/s', $html, $blocks, PREG_SET_ORDER ) ) {
			foreach ( $blocks as $b ) {
				$attrs = json_decode( $b[2], true );
				if ( ! is_array( $attrs ) ) {
					continue;
				}
				$ids = array_merge(
					isset( $attrs['id'] ) ? array( $attrs['id'] ) : array(),
					isset( $attrs['mediaId'] ) ? array( $attrs['mediaId'] ) : array(),
					isset( $attrs['ids'] ) && is_array( $attrs['ids'] ) ? $attrs['ids'] : array()
				);
				foreach ( $ids as $id ) {
					if ( is_numeric( $id ) && (int) $id > 0 ) {
						$out[] = array(
							'id'  => (int) $id,
							'alt' => null,
						);
					}
				}
			}
		}
		// An ACF block keeps its field values in its comment (`data`: name => value, `_name` => field key), with
		// no image tag and no address: the image, file and gallery fields among them name attachments.
		if ( false !== strpos( $html, 'wp:acf/' ) && isset( $GLOBALS['wpdb'] ) && preg_match_all( '/<!--\s+wp:acf\/[a-z0-9_-]+\s+(\{.*?\})\s+\/?-->/s', $html, $blocks ) ) {
			$keys = array_flip( MediaSiteUses::acf_keys() );
			foreach ( array() === $keys ? array() : $blocks[1] as $json ) {
				$attrs = json_decode( $json, true );
				$data  = is_array( $attrs ) && is_array( $attrs['data'] ?? null ) ? $attrs['data'] : array();
				foreach ( $data as $name => $value ) {
					$field = $data[ '_' . $name ] ?? null;
					if ( '_' === substr( (string) $name, 0, 1 ) || ! is_string( $field ) || ! isset( $keys[ $field ] ) ) {
						continue;
					}
					foreach ( MediaSiteUses::ids_in( $value ) as $id ) {
						$out[] = array(
							'id'  => $id,
							'alt' => null,
						);
					}
				}
			}
		}
		if ( preg_match_all( '/\[gallery\b[^\]]*\bids\s*=\s*(["\'])(.*?)\1/i', $html, $galleries ) ) {
			foreach ( $galleries[2] as $list ) {
				foreach ( self::ids_list( $list ) as $id ) {
					$out[] = array(
						'id'  => $id,
						'alt' => false,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * The attachment an img tag shows, or 0 when that cannot be told: the one rule the media scan and Add alt
	 * text share. One image class names it. With image classes of several attachments (a tag copied from one
	 * image and pointed at another) the file the tag loads decides, and only among those attachments. With no
	 * image class it is the attachment of the file the tag loads.
	 *
	 * @param int[]  $ids Attachment ids named by the tag's wp-image-N classes.
	 * @param string $src The tag's src, decoded, or '' when it has none.
	 */
	public static function shown_attachment( array $ids, string $src ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( 1 === count( $ids ) ) {
			return $ids[0];
		}
		$by_file = '' === $src ? 0 : self::attachment_for_url( $src );
		if ( array() === $ids ) {
			return $by_file;
		}
		return in_array( $by_file, $ids, true ) ? $by_file : 0;
	}

	/**
	 * Elementor nodes that hold both an attachment id and a URL (image controls).
	 *
	 * @param array<mixed> $data Decoded _elementor_data.
	 * @return array<int, array{id: int, url: string}>
	 */
	public static function from_elementor( array $data ): array {
		return self::elementor_node( $data );
	}

	/**
	 * Each distinct URL inside url(...) in CSS, without data URIs.
	 *
	 * Long CSS is searched a piece at a time, so one search never runs over a megabyte of text (a search that
	 * hits the regular expression limits finds nothing, and says nothing). Each piece runs CSS_OVERLAP bytes
	 * into the next one: a url() no longer than that is whole in one of the two, and a url() cut at either
	 * end of a piece has no closing or no opening part there, so it matches nothing.
	 *
	 * @param string $css CSS text.
	 * @return string[]
	 */
	public static function from_css( string $css ): array {
		$out    = array();
		$length = strlen( $css );
		for ( $at = 0; $at < $length; $at += self::CSS_PIECE ) {
			$piece = $length <= self::CSS_PIECE + self::CSS_OVERLAP ? $css : substr( $css, $at, self::CSS_PIECE + self::CSS_OVERLAP );
			if ( preg_match_all( '/url\(\s*(["\']?)(.*?)\1\s*\)/i', $piece, $m ) ) {
				foreach ( $m[2] as $url ) {
					$url = trim( $url );
					if ( '' !== $url && 0 !== stripos( $url, 'data:' ) ) {
						$out[ $url ] = true;
					}
				}
			}
			if ( $piece === $css ) {
				break;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * A url() of a stylesheet file as a path from the site root, when it is written relative to the stylesheet
	 * (`../../uploads/2024/05/hero.jpg` in a theme's CSS), so the file it names can be looked up. A URL
	 * written in full or from the root, a fragment and a data URI are returned as written.
	 *
	 * @param string $url    URL from a url().
	 * @param string $folder URL path of the folder the stylesheet is served from, with both slashes
	 *                       ("/wp-content/themes/x/css/"), or '' for CSS that is not a file.
	 */
	public static function from_folder( string $url, string $folder ): string {
		if ( '' === $folder || '' === $url || '/' === $url[0] || '#' === $url[0] || 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ) {
			return $url;
		}
		$tail = '';
		if ( 1 === preg_match( '/[?#].*$/s', $url, $m ) ) {
			$tail = $m[0];
			$url  = substr( $url, 0, strlen( $url ) - strlen( $tail ) );
		}
		$parts = array();
		foreach ( explode( '/', $folder . $url ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $parts );
			} elseif ( '' !== $part && '.' !== $part ) {
				$parts[] = $part;
			}
		}
		return '/' . implode( '/', $parts ) . $tail;
	}

	/**
	 * Positive integers in a comma separated list.
	 *
	 * @param string $csv List such as "5, 6,12".
	 * @return int[]
	 */
	public static function ids_list( string $csv ): array {
		$out = array();
		foreach ( explode( ',', $csv ) as $part ) {
			$part = trim( $part );
			if ( ctype_digit( $part ) && (int) $part > 0 ) {
				$out[] = (int) $part;
			}
		}
		return $out;
	}

	/**
	 * The attachment a URL in the uploads folder belongs to, or 0.
	 * Resized copies (-300x200) and big-image copies (-scaled) map to their attachment.
	 *
	 * @param string $url Absolute or root-relative URL.
	 */
	public static function attachment_for_url( string $url ): int {
		$raw = self::upload_relative( $url, false );
		if ( null === $raw ) {
			return 0;
		}
		if ( isset( self::$cache[ $raw ] ) ) {
			return self::$cache[ $raw ];
		}
		$base = untrailingslashit( wp_get_upload_dir()['baseurl'] );
		// The path as written and decoded: a file saved with "%5B" in its name is linked as written, and
		// "photo one.jpg" is linked as "photo%20one.jpg".
		$candidates = array();
		foreach ( array_unique( array( rawurldecode( $raw ), $raw ) ) as $rel ) {
			$plain        = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $rel );
			$candidates[] = $rel;
			$candidates[] = $plain;
			$candidates[] = (string) preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $plain );
		}
		$id = 0;
		foreach ( array_unique( $candidates ) as $candidate ) {
			$id = (int) attachment_url_to_postid( $base . '/' . $candidate );
			if ( $id > 0 ) {
				break;
			}
		}
		if ( 0 === $id ) {
			$id = self::scaled_again( $candidates );
		}
		self::$cache[ $raw ] = $id;
		return $id;
	}

	/**
	 * The attachment stored as a numbered scaled copy (photo-scaled-2.jpg) of one of these paths: an image that
	 * already had a -scaled file and was resized again is stored under such a name, while pages still name it
	 * photo.jpg, photo-scaled.jpg or one of its sizes. One query, and only for an address nothing else matched.
	 *
	 * @param string[] $paths Paths below the uploads folder, as attachment_for_url() tried them.
	 */
	private static function scaled_again( array $paths ): int {
		global $wpdb;
		foreach ( array_unique( $paths ) as $path ) {
			if ( 1 !== preg_match( '/^(.*?)(?:-scaled(?:-\d+)?)?(\.[a-z0-9]+)$/i', $path, $m ) || '' === $m[1] ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed read for an address that matched nothing; the answer is kept in self::$cache.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 20",
					$wpdb->esc_like( $m[1] . '-scaled-' ) . '%'
				)
			);
			$want = '/^' . preg_quote( $m[1], '/' ) . '-scaled-\d+' . preg_quote( $m[2], '/' ) . '$/i';
			foreach ( $rows as $row ) {
				if ( 1 === preg_match( $want, (string) $row->meta_value ) ) {
					return (int) $row->post_id;
				}
			}
		}
		return 0;
	}

	/**
	 * The forms a file name can take in content: as stored, decoded and percent encoded. Every URL that
	 * attachment_for_url() maps to a file contains one of them.
	 *
	 * @param string $name File name or stem.
	 * @return string[]
	 */
	public static function name_forms( string $name ): array {
		$plain = rawurldecode( $name );
		return array_values( array_unique( array_filter( array( $name, $plain, rawurlencode( $plain ), rawurlencode( $name ) ) ) ) );
	}

	/**
	 * Whether a URL points into this site's uploads folder.
	 *
	 * @param string $url URL.
	 */
	public static function in_uploads( string $url ): bool {
		return null !== self::upload_relative( $url );
	}

	/**
	 * Path below the uploads folder, or null for URLs elsewhere.
	 *
	 * @param string $url    URL.
	 * @param bool   $decode Whether to decode percent encoding.
	 */
	private static function upload_relative( string $url, bool $decode = true ): ?string {
		$base      = wp_get_upload_dir()['baseurl'];
		$base_path = untrailingslashit( (string) wp_parse_url( $base, PHP_URL_PATH ) ) . '/';
		$host      = (string) wp_parse_url( $url, PHP_URL_HOST );
		// The same site written with or without www., over http or https.
		$bare = static function ( string $h ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		};
		if ( '' !== $host && $bare( $host ) !== $bare( (string) wp_parse_url( $base, PHP_URL_HOST ) ) ) {
			return null;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 0 !== strpos( $path, $base_path ) || strlen( $path ) <= strlen( $base_path ) ) {
			return null;
		}
		$rel = substr( $path, strlen( $base_path ) );
		return $decode ? rawurldecode( $rel ) : $rel;
	}

	/**
	 * Every URL into the uploads folder written anywhere in some content, absolute or root relative.
	 *
	 * @param string $html Content.
	 * @return string[]
	 */
	public static function mentions( string $html ): array {
		$path = untrailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );
		if ( '' === $path || false === stripos( $html, $path . '/' ) ) {
			return array();
		}
		$out = array();
		if ( preg_match_all( '~(?:(?:https?:)?//[^/\s"\'<>()\\\\]+)?' . preg_quote( $path, '~' ) . '/[^\s"\'<>()\\\\]+~i', $html, $m ) ) {
			foreach ( $m[0] as $url ) {
				$url = rtrim( html_entity_decode( $url, ENT_QUOTES ), '.,;:!?' );
				if ( self::in_uploads( $url ) ) {
					$out[ $url ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * Whether an img tag loads the original file, or a copy larger than the audit's limit: true for size-full or
	 * a src (or srcset candidate) that is the original file, false when it loads a smaller resized copy
	 * (-300x200 in the file name, or a size-medium class), null when it loads nothing (no src).
	 *
	 * @param string $tag One img tag.
	 */
	public static function tag_serves_full( string $tag ): ?bool {
		if ( ! preg_match( '/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) || '' === trim( $m[2] ) ) {
			return null;
		}
		if ( preg_match( '/\bclass\s*=\s*(["\'])[^"\']*\bsize-full\b/i', $tag ) ) {
			return true;
		}
		$urls = array( html_entity_decode( $m[2], ENT_QUOTES ) );
		if ( preg_match( '/\bsrcset\s*=\s*(["\'])(.*?)\1/is', $tag, $set ) ) {
			foreach ( preg_split( '/,(?=\s*\S)/', html_entity_decode( $set[2], ENT_QUOTES ) ) as $candidate ) {
				$parts = preg_split( '/\s+/', trim( (string) $candidate ) );
				if ( ! empty( $parts[0] ) ) {
					$urls[] = $parts[0];
				}
			}
		}
		foreach ( $urls as $url ) {
			if ( self::url_serves_full( $url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file URL is the original file (or a resized copy over the audit's limit) rather than a smaller
	 * resized copy named -WIDTHxHEIGHT.
	 *
	 * @param string $url URL.
	 */
	public static function url_serves_full( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', $path, $m ) ) {
			return max( (int) $m[1], (int) $m[2] ) > self::MAX_PIXELS;
		}
		return true;
	}

	/**
	 * Upload URLs in an img tag's src and srcset.
	 *
	 * @param string $tag One img tag.
	 * @return string[]
	 */
	private static function tag_urls( string $tag ): array {
		$urls = array();
		if ( preg_match( '/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
			$urls[] = html_entity_decode( $m[2], ENT_QUOTES );
		}
		if ( preg_match( '/\bsrcset\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
			foreach ( explode( ',', html_entity_decode( $m[2], ENT_QUOTES ) ) as $candidate ) {
				$parts = preg_split( '/\s+/', trim( $candidate ) );
				if ( ! empty( $parts[0] ) ) {
					$urls[] = $parts[0];
				}
			}
		}
		return array_values( array_filter( array_unique( $urls ), array( self::class, 'in_uploads' ) ) );
	}

	/**
	 * Image references in one Elementor node and its children.
	 *
	 * @param mixed $node Node.
	 * @return array<int, array{id: int, url: string}>
	 */
	private static function elementor_node( $node ): array {
		if ( ! is_array( $node ) ) {
			return array();
		}
		$out = array();
		// An image control: a numeric id with a url beside it (empty when the URL was cleared but the file is
		// still chosen). A number under "id" with no url (a menu, a repeater item) is not a file.
		if ( isset( $node['id'] ) && array_key_exists( 'url', $node ) && is_numeric( $node['id'] ) && (int) $node['id'] > 0 && is_string( $node['url'] ) ) {
			$out[] = array(
				'id'  => (int) $node['id'],
				'url' => $node['url'],
			);
		}
		foreach ( $node as $child ) {
			if ( is_array( $child ) ) {
				$out = array_merge( $out, self::elementor_node( $child ) );
			} elseif ( is_string( $child ) && ( false !== strpos( $child, 'wp-image-' ) || false !== strpos( $child, '<img' ) || false !== strpos( $child, '[gallery' ) ) ) {
				// Markup inside a setting (a Text Editor or HTML widget) is drawn on the page as post content
				// is, so an image in it is a use of the file: without this a file only such a widget shows
				// would read as unused and could go to the trash.
				foreach ( self::from_content( $child ) as $ref ) {
					$id = (int) ( $ref['id'] ?? 0 );
					if ( 0 === $id && isset( $ref['url'] ) && self::in_uploads( (string) $ref['url'] ) ) {
						$id = self::attachment_for_url( (string) $ref['url'] );
					}
					if ( $id > 0 ) {
						$out[] = array(
							'id'  => $id,
							'url' => (string) ( $ref['url'] ?? '' ),
						);
					}
				}
			}
		}
		return $out;
	}
}
