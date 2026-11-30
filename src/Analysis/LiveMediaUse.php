<?php
/**
 * Whether anything on the site refers to an attachment right now, whatever the last scan saw.
 *
 * @package Strata
 */

namespace Strata\Analysis;

use Strata\Adapters\Code\ThemeFilesAdapter;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\StylesheetSource;
use Strata\Scanners\MediaScanner;

defined( 'ABSPATH' ) || exit;

/**
 * The check behind every "move this file to the trash" action: the scan can be old, so the site is asked again.
 */
final class LiveMediaUse {
	/** Most theme stylesheets one request reads, and most bytes of them: local file reads, no query. */
	const THEME_CSS_FILES = 300;
	const THEME_CSS_BYTES = 8388608;

	/**
	 * Answers checked ahead for a bulk action, by attachment id: true when in use. Null when nothing is primed.
	 *
	 * @var array<int,bool>|null
	 */
	private static $primed = null;

	/**
	 * Where each attachment is used, as places_many() found it while remember() runs; null otherwise.
	 *
	 * @var array<int, array<int, array{title:string, place:string, post_id:int}>>|null
	 */
	private static $remembered = null;

	/**
	 * Post contents read per query while confirming candidates, so a common needle never loads every
	 * matching post at once. Tests lower it.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int
	 */
	public static $content_batch = 100;

	/**
	 * The code sources asked for their stylesheets; null asks the ones the container gives the media scan.
	 * Tests set it.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var array<int, mixed>|null
	 */
	public static $stylesheet_sources = null;

	/**
	 * What theme_css() read, for the rest of the request; null until it is asked, and after forget().
	 *
	 * @var array{urls: array<string,string>, complete: bool, first: string, units: array<string,int>}|null
	 */
	private static $theme = null;

	/**
	 * The media scan the current view reads (null when there is none) and what it could not read to the end,
	 * for the rest of the request; null until it is asked, and after forget().
	 *
	 * @var array{scan: int|null, labels: array<int|string,string>}|null
	 */
	private static $unread = null;

	/**
	 * Whether the media scan of the current view read the theme the site runs now; null until it is asked,
	 * and after forget().
	 *
	 * @var bool|null
	 */
	private static $same_theme = null;

	/**
	 * Runs read-only work that asks about the same files more than once (a preview: the fixer's own check, then
	 * the list of places checked), answering every ask for a file from one search. Nothing the work does may
	 * add or remove a use.
	 *
	 * @param callable $work Work.
	 * @return mixed What the work returns.
	 */
	public static function remember( callable $work ) {
		$outer = null !== self::$remembered;
		if ( ! $outer ) {
			self::$remembered = array();
		}
		try {
			return $work();
		} finally {
			if ( ! $outer ) {
				self::$remembered = null;
			}
		}
	}

	/**
	 * Whether a site setting or any post refers to the attachment.
	 *
	 * @param int $id Attachment id.
	 */
	public static function any( int $id ): bool {
		if ( null !== self::$primed && isset( self::$primed[ $id ] ) ) {
			return self::$primed[ $id ];
		}
		return array() !== self::in_use( array( $id ) );
	}

	/**
	 * Checks many attachments in one pass ahead of a bulk action, so any() answers each from that pass. Only
	 * safe while the action changes nothing that could add a use (moving unused files to the trash). Call
	 * forget() when it is done.
	 *
	 * @param int[]      $attachments Attachment ids.
	 * @param int[]|null $within      See in_use().
	 */
	public static function prime( array $attachments, ?array $within = null ): void {
		// The answers are for an action that starts now: read the stylesheets and the scan's marker again.
		self::forget();
		$used         = array_flip( self::in_use( $attachments, $within ) );
		self::$primed = array();
		foreach ( $attachments as $a ) {
			self::$primed[ (int) $a ] = isset( $used[ (int) $a ] );
		}
	}

	/**
	 * Whether answers checked ahead by prime() are held. While they are, the action that primed them owns them:
	 * a fix inside it does not call forget().
	 */
	public static function primed(): bool {
		return null !== self::$primed;
	}

	/**
	 * Drops what prime() checked, and what this request read of the theme stylesheets and of the media scan's
	 * marker, so the next check reads them again. Every action that trashes or deletes on the answer calls it
	 * first: a long-running process never judges on an old read.
	 */
	public static function forget(): void {
		self::$primed     = null;
		self::$theme      = null;
		self::$unread     = null;
		self::$same_theme = null;
	}

	/**
	 * Which of these attachments anything refers to right now: a site setting, Additional CSS, a theme
	 * stylesheet, post content (image class or file URL), a featured image, a WooCommerce gallery, Elementor
	 * data and page settings or an ACF field. One pass for all of them, the same search as posts(): one
	 * combined read of post content and Elementor data whatever the number of files.
	 * A file that cannot be judged counts as in use: every file while the media scan left something unread,
	 * and the files held() names when not every theme stylesheet could be read.
	 * Only the posts the media scan reads count (its post types and statuses), so a file the scan calls unused
	 * because only a trashed page, an auto-draft or a revision names it stays unused here. A file a site
	 * setting uses is not searched for in posts, and the searches after the content pass skip files it found.
	 *
	 * @param int[]      $attachments Attachment ids.
	 * @param int[]|null $within      Null searches every post. A list limits the content and Elementor data
	 *                                search to those posts: pass it only when posts() for these files has just
	 *                                found them, so no other post can refer to them that way. Featured images,
	 *                                galleries, Elementor page settings and ACF fields are still checked
	 *                                everywhere: posts() does not search the last two.
	 * @return int[] The ids in use.
	 */
	public static function in_use( array $attachments, ?array $within = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $attachments ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		// A page builder Strata cannot read may show any file: none can be called unused (see held()).
		if ( array() !== UnreadBuilders::active() ) {
			return $ids;
		}
		if ( null !== self::$remembered && null === $within ) {
			$places = self::places_many( $ids );
			$held   = self::held( $ids );
			return array_values(
				array_filter(
					$ids,
					static function ( int $id ) use ( $places, $held ): bool {
						return array() !== ( $places[ $id ] ?? array() ) || isset( $held[ $id ] );
					}
				)
			);
		}
		$used  = array();
		$files = self::files( $ids );
		$site  = self::site_uses( $ids ) + self::css_uses( $ids, $files ) + self::theme_uses( $ids, $files );
		foreach ( $ids as $a ) {
			if ( isset( $site[ $a ] ) ) {
				$used[ $a ] = true;
			}
		}
		$rest = array_values( array_diff( $ids, array_keys( $used ) ) );
		if ( array() !== $rest ) {
			foreach ( self::search( $rest, $within, true, true, true ) as $hits ) {
				foreach ( array_keys( $hits ) as $a ) {
					$used[ $a ] = true;
				}
			}
		}
		if ( count( $used ) < count( $ids ) ) {
			if ( array() !== self::unread_css() ) {
				return $ids;
			}
			$used += self::held( $ids );
		}
		return array_values( array_intersect( $ids, array_keys( $used ) ) );
	}

	/**
	 * The files that cannot be judged because not every theme stylesheet could be read (see theme_css()), with
	 * why. A stylesheet that was not read may name any file. A file the media scan of the current view has a
	 * row for is not held here: that scan read the stylesheets with larger bounds, so its recorded uses and
	 * its marker of what it could not read decide, as the callers check them. That holds only while the site
	 * still runs the theme the scan read (MediaScanner::theme_read(): the same child and parent theme in the
	 * same versions, with every stylesheet that is a code unit as long as the scan read it: see
	 * scan_read_this_theme()). A file the scan has no row for (uploaded after it), and every file when there is no
	 * media scan, when the scan did not record its theme (an older scan) or when the theme has changed
	 * since, is held: nothing has looked for it there. None when every stylesheet was read. Three small reads
	 * for all the files, and only when the read is incomplete.
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array<int,string> Why each held file is kept, by attachment id.
	 */
	public static function held( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		// Every file is held while a page builder Strata cannot read is active: its pages may show any of them.
		// Asked of the site as it is now, not of the scan, so a builder switched on since holds at once.
		$builders = UnreadBuilders::active();
		if ( array() !== $builders ) {
			return array_fill_keys( $ids, UnreadBuilders::message( $builders ) );
		}
		$theme = self::theme_css();
		if ( $theme['complete'] ) {
			return array();
		}
		$seen = array();
		$scan = self::scan_marker()['scan'];
		if ( null !== $scan && self::scan_read_this_theme( $scan ) ) {
			$keys = array();
			foreach ( $ids as $id ) {
				$keys[ 'attachment:' . $id ] = $id;
			}
			foreach ( array_keys( \Strata\Core\Plugin::container()->get( 'assets' )->find_ids( $scan, 'media', array_keys( $keys ) ) ) as $key ) {
				$seen[ $keys[ $key ] ] = true;
			}
		}
		/* translators: %s: the name of a theme stylesheet, such as "my-theme/assets/extra.css". */
		$why = sprintf( __( 'Strata could not read every theme stylesheet (%s is the first one left out). Scan Media, then try again.', 'strata-site-audit' ), $theme['first'] );
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $seen[ $id ] ) ) {
				$out[ $id ] = $why;
			}
		}
		return $out;
	}

	/**
	 * Labels of the CSS the latest media scan could not read to the end (MediaScanner::unread_css()). Such CSS
	 * may name any file, so while there is some, every file counts as in use here, as the scan itself reports
	 * no file as unused: the scan and this check never disagree about what a use is. Read from the current
	 * view of the media area, by key: a few small reads, none of them over posts or post meta, made once for
	 * the request (see forget()).
	 *
	 * @return string[]
	 */
	public static function unread_css(): array {
		return array_values( self::scan_marker()['labels'] );
	}

	/**
	 * Whether the media scan read the theme the site runs now, asked once for the request: its record of the
	 * theme is there and names the same child and parent theme in the same versions, and every stylesheet the
	 * theme has now that is a code unit is as long as the scan read it.
	 *
	 * The version alone does not say it: a stylesheet is often edited, or added, without a new version. So the
	 * sizes the walk of the theme just listed (theme_css(), no file is read again) are compared with the sizes
	 * the scan recorded for its code units: one lookup for all of them. A stylesheet the scan has no row for,
	 * or one of another length, means the scan did not read this theme. An edit that leaves a file exactly as
	 * long as it was is not seen, and neither is one to a stylesheet that is no unit (a minified file, one past
	 * the cap on the number of files, one below vendor): the scan keeps no size for those.
	 *
	 * @param int $scan Media scan of the current view.
	 */
	private static function scan_read_this_theme( int $scan ): bool {
		if ( null === self::$same_theme ) {
			$assets           = \Strata\Core\Plugin::container()->get( 'assets' );
			$read             = MediaScanner::theme_read( $assets, $scan );
			self::$same_theme = null !== $read && MediaScanner::theme_now() === $read;
			$units            = self::$same_theme ? self::theme_css()['units'] : array();
			if ( array() !== $units ) {
				$recorded = $assets->meta_of( $scan, 'code_unit', array_map( 'strval', array_keys( $units ) ) );
				foreach ( $units as $key => $bytes ) {
					if ( ! isset( $recorded[ $key ] ) || (int) ( $recorded[ $key ]['bytes'] ?? -1 ) !== $bytes ) {
						self::$same_theme = false;
						break;
					}
				}
			}
		}
		return self::$same_theme;
	}

	/**
	 * The media scan the current view reads and the labels of what it could not read, read once for the
	 * request.
	 *
	 * @return array{scan: int|null, labels: array<int|string,string>} The scan, and its record of what it could not read by what identifies each entry.
	 */
	private static function scan_marker(): array {
		if ( null === self::$unread ) {
			$c            = \Strata\Core\Plugin::container();
			$view         = $c->get( 'scans' )->view();
			$scan         = null === $view ? null : $view->scan_for( 'media' );
			self::$unread = array(
				'scan'   => null === $scan ? null : (int) $scan,
				'labels' => null === $scan ? array() : MediaScanner::unread( $c->get( 'assets' ), (int) $scan ),
			);
		}
		return self::$unread;
	}

	/**
	 * The upload URLs the theme's stylesheets name right now, read once for the request (see forget()).
	 *
	 * Each code source that lists its stylesheets (the theme files) is asked for them, and the files are read
	 * in order through the source's get_unit(), at most THEME_CSS_FILES files and THEME_CSS_BYTES bytes: local
	 * file reads, no query. Each url() is read as the media scan reads it (relative to the stylesheet's folder).
	 * A file over the size a theme file is read at, a file that cannot be read (also one that comes back empty
	 * or shorter than its listed size, as a failed read does), a folder or a link the source refuses to read
	 * and everything from the first file past either bound are left out, which makes the read incomplete: see
	 * held() for what that means.
	 *
	 * @return array{urls: array<string,string>, complete: bool, first: string, units: array<string,int>} Upload
	 *         URL => label of the first stylesheet that names it; whether every stylesheet was read; the label of
	 *         the first one that was not; and the size listed for every stylesheet that is a code unit, by unit
	 *         key (see scan_read_this_theme()).
	 */
	private static function theme_css(): array {
		if ( null !== self::$theme ) {
			return self::$theme;
		}
		$out   = array(
			'urls'     => array(),
			'complete' => true,
			'first'    => '',
			'units'    => array(),
		);
		$skip  = static function ( string $label ) use ( &$out ): void {
			$out['complete'] = false;
			if ( '' === $out['first'] ) {
				$out['first'] = $label;
			}
		};
		$files = 0;
		$bytes = 0;
		foreach ( self::$stylesheet_sources ?? \Strata\Core\Plugin::container()->get( 'code_adapters' ) as $source ) {
			if ( ! $source instanceof StylesheetSource || ! $source instanceof CodeSourceAdapter ) {
				continue;
			}
			try {
				$sheets = $source->stylesheets();
			} catch ( \Throwable $e ) {
				$skip( $source->label() );
				continue;
			}
			foreach ( $sheets as $sheet ) {
				if ( ! empty( $sheet['unit'] ) && empty( $sheet['refused'] ) ) {
					$out['units'][ $source->id() . ':' . $sheet['id'] ] = (int) $sheet['bytes'];
				}
			}
			foreach ( $sheets as $sheet ) {
				$id    = (string) $sheet['id'];
				$label = (string) $sheet['label'];
				$size  = (int) $sheet['bytes'];
				if ( ! empty( $sheet['refused'] ) ) {
					// The source will not read it (a folder or a link outside the theme): it is not asked to.
					$skip( $label );
					continue;
				}
				if ( $size > ThemeFilesAdapter::MAX_BYTES ) {
					$skip( $label );
					continue;
				}
				if ( $files >= self::THEME_CSS_FILES || $bytes + $size > self::THEME_CSS_BYTES ) {
					$skip( $label );
					break 2;
				}
				++$files;
				$bytes += $size;
				try {
					$unit = $source->get_unit( $id );
				} catch ( \Throwable $e ) {
					$unit = null;
				}
				// A read that fails comes back empty or short, not as an error: only a file read to its listed
				// size was read.
				if ( null === $unit || 'css' !== $unit->language || strlen( $unit->code ) !== $size ) {
					$skip( $label );
					continue;
				}
				$folder = MediaScanner::css_folder( $source->id(), $id );
				foreach ( MediaReferences::from_css( $unit->code ) as $url ) {
					$url = MediaReferences::from_folder( $url, $folder );
					if ( ! isset( $out['urls'][ $url ] ) && MediaReferences::in_uploads( $url ) ) {
						$out['urls'][ $url ] = $label;
					}
				}
				unset( $unit );
			}
		}
		self::$theme = $out;
		return $out;
	}

	/**
	 * Which of these attachments a theme stylesheet names in a url() right now, looked up like css_uses():
	 * only the URLs that can be one of these files.
	 *
	 * @param int[]                                                              $ids   Attachment ids, unique and positive.
	 * @param array{urls: array<int, string[]>, stems: string[], keep: callable} $files files() of these ids.
	 * @return array<int,string> Label of the first stylesheet that names each file, by attachment id.
	 */
	private static function theme_uses( array $ids, array $files ): array {
		$keep = $files['keep'];
		$want = array_flip( $ids );
		$out  = array();
		foreach ( self::theme_css()['urls'] as $url => $label ) {
			$url = (string) $url;
			$att = $keep( $url ) ? MediaReferences::attachment_for_url( $url ) : 0;
			if ( isset( $want[ $att ] ) && ! isset( $out[ $att ] ) ) {
				$out[ $att ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Whether this request read every theme stylesheet (see theme_css()). When it did not, theme_names() and
	 * style_uses() answer for the stylesheets that were read only. held() then leaves a file the last media
	 * scan has a row for to the uses that scan recorded; a caller that does not check those (an Undo that
	 * deletes a file it wrote) asks here and keeps the file.
	 */
	public static function theme_read_complete(): bool {
		return self::theme_css()['complete'];
	}

	/**
	 * Which of these file names a theme stylesheet names in a url() right now, whatever attachment the address
	 * belongs to: the question an Undo asks before it deletes a file it wrote. A name counts when an address
	 * below uploads holds it as a whole file name (as written or percent decoded), not as part of a longer one.
	 * Read from theme_css(), so it costs no query and the theme is read once for the request. It says nothing
	 * about the stylesheets that could not be read: ask held() for those.
	 *
	 * @param string[] $names File names.
	 * @return array<string,string> File name => label of the first stylesheet that names it.
	 */
	public static function theme_names( array $names ): array {
		$names = array_values( array_unique( array_diff( array_map( 'strval', $names ), array( '' ) ) ) );
		$urls  = array() === $names ? array() : self::theme_css()['urls'];
		if ( array() === $urls ) {
			return array();
		}
		$want = array_flip( $names );
		$out  = array();
		foreach ( $urls as $url => $label ) {
			$path = (string) preg_replace( '/[?#].*$/s', '', (string) $url );
			foreach ( array_unique( array( wp_basename( $path ), wp_basename( rawurldecode( $path ) ) ) ) as $name ) {
				if ( isset( $want[ $name ] ) && ! isset( $out[ $name ] ) ) {
					$out[ $name ] = (string) $label;
				}
			}
		}
		return $out;
	}

	/**
	 * The Additional CSS and the theme stylesheets that name these attachments right now, for a list of where
	 * Strata looked: the live read the check before a trash or a delete makes, not what the last scan recorded.
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array<int, array<int, array{title:string, theme:bool}>> By attachment id: the name of the CSS and
	 *         whether it is a theme file (the Additional CSS is not).
	 */
	public static function style_uses( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$files = self::files( $ids );
		$out   = array();
		foreach ( array_keys( self::css_uses( $ids, $files ) ) as $id ) {
			$out[ $id ][] = array(
				'title' => __( 'Additional CSS', 'strata-site-audit' ),
				'theme' => false,
			);
		}
		foreach ( self::theme_uses( $ids, $files ) as $id => $label ) {
			$out[ $id ][] = array(
				'title' => $label,
				'theme' => true,
			);
		}
		return $out;
	}

	/**
	 * The site-wide uses (settings, menus, widgets, term images, ACF options) of these attachments, read as
	 * the scan reads them, looking up only the file URLs that can be one of these files.
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array<int, array<string, array{name:string, title:string, place:string}>> By attachment, then by name.
	 */
	public static function site_uses( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		return array_intersect_key( MediaSiteUses::find( self::files( $ids )['keep'] ), array_flip( $ids ) );
	}

	/**
	 * Which of these attachments the Additional CSS of the active theme names in a url(), read as the media scan
	 * reads that CSS (MediaReferences::from_css()), looking up only the URLs that can be one of these files.
	 *
	 * @param int[]                                                              $ids   Attachment ids, unique and positive.
	 * @param array{urls: array<int, string[]>, stems: string[], keep: callable} $files files() of these ids.
	 * @return array<int,true> By attachment id.
	 */
	private static function css_uses( array $ids, array $files ): array {
		$post = array() === $ids ? null : wp_get_custom_css_post();
		$css  = $post instanceof \WP_Post ? (string) $post->post_content : '';
		if ( '' === trim( $css ) ) {
			return array();
		}
		$keep = $files['keep'];
		$want = array_flip( $ids );
		$out  = array();
		foreach ( MediaReferences::from_css( $css ) as $url ) {
			$att = $keep( $url ) ? MediaReferences::attachment_for_url( $url ) : 0;
			if ( isset( $want[ $att ] ) ) {
				$out[ $att ] = true;
			}
		}
		return $out;
	}

	/**
	 * Where an attachment is used right now, by the same rules as in_use(), for a message that tells the
	 * person where to look: each place has a title (a post title or "Site settings") and what holds the file.
	 *
	 * @param int $id Attachment id.
	 * @return array<int, array{title:string, place:string, post_id:int}>
	 */
	public static function places( int $id ): array {
		return $id <= 0 ? array() : self::places_many( array( $id ) )[ $id ];
	}

	/**
	 * places() for many attachments in one pass: the same answer as asking for each file alone, with one site
	 * read and one search whatever the number of files.
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array<int, array<int, array{title:string, place:string, post_id:int}>> By attachment id, every id asked.
	 */
	public static function places_many( array $ids ): array {
		$positive = static function ( int $id ): bool {
			return $id > 0;
		};
		$ids      = array_values( array_unique( array_filter( array_map( 'intval', $ids ), $positive ) ) );
		if ( null !== self::$remembered ) {
			$missing = array_values( array_diff( $ids, array_keys( self::$remembered ) ) );
			if ( array() !== $missing ) {
				self::$remembered = self::find_places( $missing ) + self::$remembered;
			}
			return array_intersect_key( self::$remembered, array_flip( $ids ) );
		}
		return self::find_places( $ids );
	}

	/**
	 * The search behind places_many().
	 *
	 * @param int[] $ids Attachment ids, unique and positive.
	 * @return array<int, array<int, array{title:string, place:string, post_id:int}>>
	 */
	private static function find_places( array $ids ): array {
		$out = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $out;
		}
		foreach ( self::site_uses( $ids ) as $id => $uses ) {
			foreach ( $uses as $p ) {
				$out[ $id ][] = array(
					'title'   => $p['title'],
					'place'   => $p['place'],
					'post_id' => 0,
				);
			}
		}
		$files = self::files( $ids );
		foreach ( array_keys( self::css_uses( $ids, $files ) ) as $id ) {
			$out[ $id ][] = array(
				'title'   => __( 'Additional CSS', 'strata-site-audit' ),
				'place'   => self::place_label( 'css' ),
				'post_id' => 0,
			);
		}
		foreach ( self::theme_uses( $ids, $files ) as $id => $label ) {
			$out[ $id ][] = array(
				'title'   => $label,
				'place'   => self::place_label( 'theme-css' ),
				'post_id' => 0,
			);
		}
		foreach ( self::search( $ids, null, true, true ) as $post => $hits ) {
			foreach ( $hits as $id => $vias ) {
				if ( ! isset( $out[ $id ] ) ) {
					continue;
				}
				$out[ $id ][] = array(
					'title'   => self::post_title( (int) $post ),
					'place'   => implode( ', ', array_map( array( self::class, 'place_label' ), $vias ) ),
					'post_id' => (int) $post,
				);
			}
		}
		// What the scan could not read may use any file. A thing with a name (a stylesheet, the code of a page)
		// is listed by it. Posts, settings or styles that could not be read at all are no one thing that was
		// "not read to the end", so they are listed in words of their own.
		foreach ( self::scan_marker()['labels'] as $key => $label ) {
			$content = MediaScanner::CONTENT_KEY === $key;
			$title   = $label;
			$place   = __( 'not read to the end by the last media scan', 'strata-site-audit' );
			if ( $content ) {
				/* translators: Names the posts, settings and styles of the site in a list of places a file may be used in. Shown before "part of it was not read by the last media scan" in brackets, as in "Site content (part of it was not read by the last media scan)". */
				$title = __( 'Site content', 'strata-site-audit' );
				/* translators: Shown in brackets after "Site content", as in "Site content (part of it was not read by the last media scan)". "it" is the site content: use the form that agrees with your translation of "Site content". */
				$place = __( 'part of it was not read by the last media scan', 'strata-site-audit' );
			}
			foreach ( $ids as $id ) {
				$out[ $id ][] = array(
					'title'   => $title,
					'place'   => $place,
					'post_id' => 0,
				);
			}
		}
		return $out;
	}

	/**
	 * Places as a phrase: "About us (Elementor data), Home (content) and 2 more places".
	 *
	 * @param array<int, array{title:string, place:string}> $places Places.
	 * @param int                                           $shown  Places named before the rest are counted.
	 * @param int                                           $more   Further places that are not in the list and are only counted.
	 */
	public static function describe( array $places, int $shown = 2, int $more = 0 ): string {
		$names = array();
		foreach ( $places as $p ) {
			/* translators: 1: a post title or "Site settings", 2: what holds the file there, such as "Elementor data". */
			$names[] = '' === $p['place'] ? $p['title'] : sprintf( __( '%1$s (%2$s)', 'strata-site-audit' ), $p['title'], $p['place'] );
		}
		$names = array_values( array_unique( $names ) );
		$rest  = max( 0, count( $names ) - $shown ) + max( 0, $more );
		if ( $rest <= 0 ) {
			return implode( ', ', $names );
		}
		/* translators: 1: places named, 2: number of further places. */
		return sprintf( _n( '%1$s and %2$d more place', '%1$s and %2$d more places', $rest, 'strata-site-audit' ), implode( ', ', array_slice( $names, 0, $shown ) ), $rest );
	}

	/**
	 * What holds a file in a post, in a message.
	 *
	 * @param string $via content, featured, gallery, elementor, option, css, theme-css or acf.
	 */
	public static function place_label( string $via ): string {
		$labels = array(
			'content'   => __( 'content', 'strata-site-audit' ),
			'featured'  => __( 'featured image', 'strata-site-audit' ),
			'gallery'   => __( 'product gallery', 'strata-site-audit' ),
			'elementor' => __( 'Elementor data', 'strata-site-audit' ),
			'option'    => __( 'site setting', 'strata-site-audit' ),
			'css'       => __( 'custom CSS', 'strata-site-audit' ),
			'theme-css' => __( 'Theme stylesheet', 'strata-site-audit' ),
			'acf'       => __( 'ACF field', 'strata-site-audit' ),
		);
		return $labels[ $via ] ?? $via;
	}

	/**
	 * A site setting that holds a file, in a message.
	 *
	 * @param string $name site_icon, custom_logo, header_image or background_image.
	 */
	public static function setting_label( string $name ): string {
		$labels = array(
			'site_icon'        => __( 'site icon', 'strata-site-audit' ),
			'custom_logo'      => __( 'logo', 'strata-site-audit' ),
			'header_image'     => __( 'header image', 'strata-site-audit' ),
			'background_image' => __( 'background image', 'strata-site-audit' ),
		);
		return $labels[ $name ] ?? $name;
	}

	/**
	 * A post's title for a message, or its type and id when it has none.
	 *
	 * @param int $id Post id.
	 */
	public static function post_title( int $id ): string {
		$title = trim( wp_strip_all_tags( html_entity_decode( get_the_title( $id ), ENT_QUOTES ) ) );
		if ( '' !== $title ) {
			return $title;
		}
		/* translators: %d: post id. */
		return sprintf( __( 'Untitled post %d', 'strata-site-audit' ), $id );
	}

	/**
	 * Whether anything outside posts uses this attachment: a site setting (icon, logo, header image), a menu,
	 * a widget, a term image or an ACF options field.
	 *
	 * @param int $id Attachment id.
	 */
	public static function settings( int $id ): bool {
		return isset( self::site_uses( array( $id ) )[ $id ] );
	}

	/**
	 * Posts that reference any of these attachments right now (content, featured image,
	 * WooCommerce gallery, Elementor data), whatever the scan saw.
	 *
	 * @param int[] $attachments Attachment ids.
	 * @return int[]
	 */
	public static function posts( array $attachments ): array {
		$attachments = array_values( array_unique( array_filter( array_map( 'intval', $attachments ) ) ) );
		if ( array() === $attachments ) {
			return array();
		}
		return array_keys( self::search( $attachments, null, false ) );
	}

	/**
	 * The search behind posts(), in_use() and places(): which posts refer to which of these attachments.
	 *
	 * One query per place for all files, never one per file. Post content and Elementor data, the two that
	 * read every row on a large site, are read in one combined pass (posts_pass()). Featured images,
	 * galleries, Elementor page settings and ACF fields are matched per file in SQL on rows found through the
	 * meta key index, so no meta value is read into PHP for them.
	 *
	 * @param int[]      $ids    Attachment ids, unique and positive.
	 * @param int[]|null $within Posts the content and Elementor data search is limited to, or null for all.
	 * @param bool       $map    Whether to tell which files each post refers to. Without it a post found
	 *                           through Elementor data maps to an empty list.
	 * @param bool       $scoped Whether to search only the posts the media scan reads (its post types and
	 *                           statuses). Off for posts(): a merge rewrites every post that names a file.
	 * @param bool       $first  Whether one use per file is enough (in_use()): the searches after the content
	 *                           and Elementor pass look only for the files it did not find, and are skipped
	 *                           when it found them all.
	 * @return array<int, array<int, string[]>> Post id => attachment id => how the post uses it (content,
	 *                                          featured, gallery, elementor).
	 */
	private static function search( array $ids, ?array $within, bool $map = true, bool $scoped = false, bool $first = false ): array {
		global $wpdb;
		// The URLs below read each attachment and its metadata: load them all at once.
		_prime_post_caches( $ids, false, true );
		$narrow = '';
		if ( null !== $within ) {
			$within = array_values( array_unique( array_filter( array_map( 'intval', $within ) ) ) );
			$narrow = array() === $within ? '' : implode( ',', $within );
		}
		// The scan's post types and statuses, as a condition on wp_posts p with its placeholder values.
		$scope = '';
		$sargs = array();
		if ( $scoped ) {
			$types = array_values( array_diff( get_post_types(), MediaScanner::SKIP_TYPES ) );
			$scope = ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_status IN (' . implode( ',', array_fill( 0, count( MediaScanner::STATUSES ), '%s' ) ) . ')';
			$sargs = array_merge( $types, MediaScanner::STATUSES );
		}
		$hits  = array(); // Post id => attachment id => how it is used there.
		$posts = null === $within || '' !== $narrow;
		if ( $posts ) {
			$hits = self::posts_pass( $ids, $narrow, $map, $scope, $sargs );
		}
		// The files still to look for: all of them, or with $first the ones no post uses yet.
		$rest = $ids;
		if ( $first ) {
			$seen = array();
			foreach ( $hits as $uses ) {
				$seen += $uses;
			}
			$rest = array_values( array_diff( $ids, array_keys( $seen ) ) );
		}
		$add = static function ( array $rows, array $files ) use ( &$hits ): void {
			foreach ( $rows as $row ) {
				$key = (string) ( $row['meta_key'] ?? '_elementor_page_settings' );
				$via = '_thumbnail_id' === $key ? 'featured' : ( '_product_image_gallery' === $key ? 'gallery' : ( 'acf' === $key ? 'acf' : 'elementor' ) );
				foreach ( $files as $n => $a ) {
					if ( ! empty( $row[ 'u' . $n ] ) ) {
						$hits[ (int) $row['post_id'] ][ $a ][] = $via;
					}
				}
			}
		};
		if ( array() !== $rest ) {
			$add( self::featured( $rest, $scope, $sargs ), $rest );
		}
		if ( $map && array() !== $rest ) {
			// Never limited to $within: posts(), which found those posts, does not search these two.
			$add( self::page_settings( $rest, $scope, $sargs ), $rest );
			$add( self::acf( $rest, $scope, $sargs ), $rest );
		}
		foreach ( $hits as $post => $list ) {
			foreach ( $list as $a => $vias ) {
				$hits[ $post ][ $a ] = array_values( array_unique( $vias ) );
			}
		}
		return $hits;
	}

	/**
	 * The URLs of these attachments, the forms of their file name stems as content can hold them, and a URL
	 * filter that keeps only the URLs that can be one of these files (every URL attachment_for_url() maps to
	 * one of them contains a stem form).
	 *
	 * A generic stem (shorter than 4 characters, or only digits and separators, such as "7" or "2024-05")
	 * would match nearly every post as text, so it is kept only as the URL holds it: after a slash and
	 * before the extension or a size suffix ("/7." or "/7-"), and after a semicolon (";7." or ";7-"), which
	 * is where the name starts when the slash is written as an entity (&#47;). These only choose the posts
	 * to read: whether one uses the file is decided as the scan reads content.
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array{urls: array<int, string[]>, stems: string[], keep: callable}
	 */
	private static function files( array $ids ): array {
		// The URLs read each attachment and its metadata: load them all at once.
		_prime_post_caches( $ids, false, true );
		$urls  = array();
		$stems = array();
		foreach ( $ids as $a ) {
			$urls[ $a ] = self::urls( $a );
			foreach ( $urls[ $a ] as $url ) {
				$stem    = (string) preg_replace( '/(-\\d+x\\d+|-scaled)+$/', '', (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
				$generic = self::generic_stem( $stem );
				foreach ( '' === $stem ? array() : MediaReferences::name_forms( $stem ) as $form ) {
					if ( $generic ) {
						$stems[ '/' . $form . '.' ] = true;
						$stems[ '/' . $form . '-' ] = true;
						// The same after a semicolon: a slash written as an entity (&#47; or &sol;) ends in one.
						$stems[ ';' . $form . '.' ] = true;
						$stems[ ';' . $form . '-' ] = true;
					} else {
						$stems[ $form ] = true;
					}
				}
			}
		}
		$stems = array_map( 'strval', array_keys( $stems ) );
		$keep  = static function ( string $url ) use ( $stems ): bool {
			$forms = array( $url, rawurldecode( $url ) );
			foreach ( $stems as $stem ) {
				foreach ( $forms as $form ) {
					if ( false !== stripos( $form, $stem ) ) {
						return true;
					}
				}
			}
			return false;
		};
		return array(
			'urls'  => $urls,
			'stems' => $stems,
			'keep'  => $keep,
		);
	}

	/**
	 * Whether a file name stem is too common to search content for as plain text: shorter than 4 characters,
	 * or made only of digits and separators.
	 *
	 * @param string $stem File name without extension or size suffix.
	 */
	private static function generic_stem( string $stem ): bool {
		$plain = rawurldecode( $stem );
		return mb_strlen( $plain ) < 4 || 1 === preg_match( '/^[\\d\\s._-]+$/', $plain );
	}

	/**
	 * Post content and Elementor data, searched in one pass over the posts: each post's row with its Elementor
	 * data joined by the post id. Content candidates hold the image class, a block's id or a file name stem
	 * (which every size URL contains), then PHP confirms them as the scan reads content (wp-image-5 is not
	 * wp-image-55). Elementor candidates hold "id":5 or "id":"5", then PHP reads that page's image controls
	 * as the scan does (a menu id or a repeater item is not a use); only the pages SQL matched are read.
	 *
	 * One REGEXP per side: a single pass over the data whatever the number of files, where one LIKE per
	 * needle reads every value again for each. A database whose REGEXP refuses the pattern (a MySQL regexp
	 * time or stack limit) gets the same pass with LIKE, and so does a site that turns REGEXP off with the
	 * strata_media_use_regexp filter. The pass returns only ids and which side matched; the contents of the
	 * content candidates are then read by id, $content_batch at a time.
	 *
	 * @param int[]    $ids    Attachment ids.
	 * @param string   $narrow Comma separated post ids to limit the search to, or '' for all.
	 * @param bool     $map    Whether to tell which files each post refers to.
	 * @param string   $scope  A condition on wp_posts p limiting the posts searched, or '' for every post.
	 * @param string[] $sargs  The values for the placeholders in $scope.
	 * @return array<int, array<int, string[]>> Post id => attachment id => content and/or elementor.
	 */
	private static function posts_pass( array $ids, string $narrow, bool $map, string $scope, array $sargs ): array {
		global $wpdb;
		$files   = self::files( $ids );
		$needles = array();
		$classes = array();
		foreach ( $ids as $a ) {
			// Candidates for every kind of content use the scan counts: the image class, a block's id, and the
			// file name stem as stored, decoded and encoded.
			$needles[]     = 'wp-image-' . $a;
			$needles[]     = '"id":' . $a;
			$needles[]     = '"mediaId":' . $a;
			$classes[ $a ] = '/\\bwp-image-' . $a . '\\b/';
		}
		// Gallery blocks and shortcodes list ids in one attribute.
		$needles = array_values( array_unique( array_merge( $needles, $files['stems'], array( '"ids":[', '[gallery' ) ) ) );
		// An ACF block holds an id under a field's own name, so no needle above finds it: where the site has
		// ACF fields that hold files, every post with an ACF block is read.
		if ( array() !== MediaSiteUses::acf_keys() ) {
			$needles[] = 'wp:acf/';
		}
		$list = implode( '|', $ids );
		$in   = ( '' === $narrow ? '' : " AND p.ID IN ($narrow)" ) . $scope;
		// Elementor data is searched for two things, told apart in the answer: an image control's id (`el`), and
		// a file name as an address holds it (`es`), which is how data that does not decode names a file (see
		// MediaScanner::broken_elementor_refs()). The name is looked for with the slash before it and the dot or
		// hyphen after it ("/banner." and "/banner-", each form): an address in the stored JSON is written
		// "\/banner.png" or "\/banner-300x200.png" and holds one of them, while the bare word "image" or "icon",
		// which is in the data of nearly every page, does not make the page a candidate.
		$estems = array();
		foreach ( $files['stems'] as $stem ) {
			if ( '' !== $stem && ( '/' === $stem[0] || ';' === $stem[0] ) ) {
				$estems[ $stem ] = true; // A generic stem is in that form already.
			} elseif ( '' !== $stem ) {
				$estems[ '/' . $stem . '.' ] = true;
				$estems[ '/' . $stem . '-' ] = true;
			}
		}
		$estems = array_map( 'strval', array_keys( $estems ) );
		$sql    = static function ( string $content, string $elementor, string $names ) use ( $wpdb, $in ): string {
			$typed = "p.post_type NOT IN ('attachment','revision') AND ($content)";
			return "SELECT p.ID, ($typed) AS c, ($elementor) AS el, ($names) AS es FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE (($typed) OR ($elementor) OR ($names))$in";
		};
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one placeholder per value; $narrow is integers only.
		$rows = null;
		/**
		 * Whether the live media use check may search post content and Elementor data with one REGEXP each.
		 * Return false on a database whose REGEXP misbehaves, to always use one LIKE per needle (slower on
		 * large sites).
		 *
		 * @param bool $regexp Default true.
		 */
		if ( apply_filters( 'strata_media_use_regexp', true ) ) {
			$elementor = '"id":((' . $list . ')[,}]|"(' . $list . ')")';
			$content   = implode( '|', array_map( array( self::class, 'regex_literal' ), $needles ) );
			$names     = array() === $estems ? array() : array( implode( '|', array_map( array( self::class, 'regex_literal' ), $estems ) ) );
			$ncond     = array() === $estems ? '0 = 1' : "COALESCE(m.meta_value, '') REGEXP %s";
			$suppress  = $wpdb->suppress_errors( true );
			$rows      = $wpdb->get_results( $wpdb->prepare( $sql( 'p.post_content REGEXP %s', "COALESCE(m.meta_value, '') REGEXP %s", $ncond ), array_merge( array( $content, $elementor ), $names, array( $content, $elementor ), $names, $sargs ) ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				$rows = null;
			}
			$wpdb->suppress_errors( $suppress );
		}
		if ( null === $rows ) {
			$likes = array();
			foreach ( $needles as $n ) {
				$likes[] = '%' . $wpdb->esc_like( $n ) . '%';
			}
			$elikes = array();
			foreach ( $ids as $a ) {
				$elikes = array_merge( $elikes, array( '%' . $wpdb->esc_like( '"id":' . $a . ',' ) . '%', '%' . $wpdb->esc_like( '"id":' . $a . '}' ) . '%', '%' . $wpdb->esc_like( '"id":"' . $a . '"' ) . '%' ) );
			}
			$nlikes = array();
			foreach ( $estems as $stem ) {
				$nlikes[] = '%' . $wpdb->esc_like( $stem ) . '%';
			}
			$econd = implode( ' OR ', array_fill( 0, count( $elikes ), 'm.meta_value LIKE %s' ) );
			$ccond = implode( ' OR ', array_fill( 0, count( $likes ), 'p.post_content LIKE %s' ) );
			$ncond = array() === $nlikes ? '0 = 1' : implode( ' OR ', array_fill( 0, count( $nlikes ), 'm.meta_value LIKE %s' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( $sql( $ccond, $econd, $ncond ), array_merge( $likes, $elikes, $nlikes, $likes, $elikes, $nlikes, $sargs ) ), ARRAY_A );
		}
		$hits      = array();
		$elementor = array(); // Post id => whether its data holds one of the ids as an "id" (else only a name).
		$content   = array();
		foreach ( (array) $rows as $row ) {
			$post = (int) $row['ID'];
			if ( ! empty( $row['el'] ) || ! empty( $row['es'] ) ) {
				$elementor[ $post ] = ! empty( $row['el'] ) || ! empty( $elementor[ $post ] );
			}
			if ( ! empty( $row['c'] ) ) {
				// Keyed by post: a post with several _elementor_data rows comes back once per row.
				$content[ $post ] = true;
			}
		}
		$content = array_keys( $content );
		sort( $content );
		// The candidates' contents, a batch at a time: a needle many posts hold never loads them all at once.
		foreach ( array_chunk( $content, max( 1, self::$content_batch ) ) as $batch ) {
			$texts = (array) $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_map( 'intval', $batch ) ) . ')', ARRAY_A );
			foreach ( $texts as $row ) {
				$post = (int) $row['ID'];
				$text = (string) $row['post_content'];
				// The scan's own definition of a content use, so a file it calls unused is unused here too.
				$refs = MediaScanner::content_refs( $text, $files['keep'] );
				foreach ( $ids as $a ) {
					$hit = isset( $refs[ $a ] );
					if ( ! $hit && ! $map ) {
						// posts() finds what a merge rewrites: any mention of the class or a URL counts.
						$hit = (bool) preg_match( $classes[ $a ], $text );
						foreach ( $hit ? array() : $files['urls'][ $a ] as $url ) {
							if ( false !== stripos( $text, $url ) ) {
								$hit = true;
								break;
							}
						}
					}
					if ( $hit ) {
						$hits[ $post ][ $a ][] = 'content';
					}
				}
			}
			unset( $texts );
		}
		// phpcs:enable
		foreach ( $elementor as $post => $by_id ) {
			if ( ! $map && $by_id ) {
				// Matched by an id, without telling the files apart (posts() asks only which posts).
				$hits[ $post ] = $hits[ $post ] ?? array();
				continue;
			}
			// A page found by a file name alone is read before it counts, for posts() too: a merge copies and
			// rewrites every post named here, and a name in the data is no use of the file by itself.
			$cached = false !== wp_cache_get( $post, 'post_meta' );
			$found  = array_flip( MediaScanner::post_elementor_refs( $post ) );
			if ( ! $cached ) {
				// Builder data can be megabytes a page: do not keep it once read.
				wp_cache_delete( $post, 'post_meta' );
			}
			foreach ( $ids as $a ) {
				if ( isset( $found[ $a ] ) ) {
					if ( $map ) {
						$hits[ $post ][ $a ][] = 'elementor';
					} else {
						$hits[ $post ] = $hits[ $post ] ?? array();
					}
				}
			}
		}
		return $hits;
	}

	/**
	 * A literal string as a regular expression both MySQL and the SQLite driver read the same way.
	 *
	 * @param string $s Text.
	 */
	private static function regex_literal( string $s ): string {
		return (string) preg_replace( '/[.\\\\+*?\\[\\]^$(){}|]/', '\\\\$0', $s );
	}

	/**
	 * Featured images and WooCommerce galleries that hold any of these attachments, with u0, u1... flags per
	 * file worked out in SQL. Indexed by meta key, so searched everywhere.
	 *
	 * @param int[]    $ids   Attachment ids.
	 * @param string   $scope A condition on wp_posts p, or ''.
	 * @param string[] $sargs Values for $scope.
	 * @return array<int,array<string,mixed>>
	 */
	private static function featured( array $ids, string $scope, array $sargs ): array {
		global $wpdb;
		$cols  = array();
		$cargs = array();
		$wargs = array();
		$conds = array();
		foreach ( $ids as $n => $a ) {
			$v       = (string) $a;
			$e       = $wpdb->esc_like( $v );
			$gallery = '(meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)';
			$gargs   = array( $v, $e . ',%', '%,' . $e, '%,' . $e . ',%', '%, ' . $e, '%, ' . $e . ',%' );
			$cols[]  = "((meta_key = '_thumbnail_id' AND meta_value = %s) OR (meta_key = '_product_image_gallery' AND $gallery)) AS u$n";
			$cargs   = array_merge( $cargs, array( $v ), $gargs );
			$conds[] = $gallery;
			$wargs   = array_merge( $wargs, $gargs );
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$from = '' === $scope ? $wpdb->postmeta : "{$wpdb->postmeta} INNER JOIN {$wpdb->posts} p ON p.ID = post_id";
		$sql  = 'SELECT post_id, meta_key, ' . implode( ', ', $cols ) . " FROM $from WHERE ((meta_key = '_thumbnail_id' AND meta_value IN ($in)) OR (meta_key = '_product_image_gallery' AND (" . implode( ' OR ', $conds ) . ')))' . $scope;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one placeholder per value.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $cargs, array_map( 'strval', $ids ), $wargs, $sargs ) ), ARRAY_A );
	}

	/**
	 * Elementor page settings (a page's background, a kit's logo) that name any of these attachments: SQL
	 * finds candidates in the stored array, then PHP reads them as the scan does.
	 *
	 * @param int[]    $ids   Attachment ids.
	 * @param string   $scope A condition on wp_posts p, or ''.
	 * @param string[] $sargs Values for $scope.
	 * @return array<int,array<string,mixed>>
	 */
	private static function page_settings( array $ids, string $scope, array $sargs ): array {
		global $wpdb;
		$cols  = array();
		$cargs = array();
		$conds = array();
		foreach ( $ids as $n => $a ) {
			$pair    = array( '%' . $wpdb->esc_like( '"id";i:' . $a . ';' ) . '%', '%' . $wpdb->esc_like( '"id";s:' ) . '_' . $wpdb->esc_like( ':"' . $a . '";' ) . '%' );
			$cols[]  = "(meta_value LIKE %s OR meta_value LIKE %s) AS u$n";
			$conds[] = '(meta_value LIKE %s OR meta_value LIKE %s)';
			$cargs   = array_merge( $cargs, $pair );
		}
		$from = '' === $scope ? $wpdb->postmeta : "{$wpdb->postmeta} INNER JOIN {$wpdb->posts} p ON p.ID = post_id";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one placeholder per value.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, ' . implode( ', ', $cols ) . " FROM $from WHERE meta_key = '_elementor_page_settings' AND (" . implode( ' OR ', $conds ) . ")$scope", array_merge( $cargs, $cargs, $sargs ) ), ARRAY_A );
		return self::confirm_elementor( $rows, $ids );
	}

	/**
	 * ACF image, file and gallery fields in post meta that hold any of these attachments. None without ACF.
	 *
	 * @param int[]    $ids   Attachment ids.
	 * @param string   $scope A condition on wp_posts p, or ''.
	 * @param string[] $sargs Values for $scope.
	 * @return array<int,array<string,mixed>>
	 */
	private static function acf( array $ids, string $scope, array $sargs ): array {
		global $wpdb;
		$keys = MediaSiteUses::acf_keys();
		if ( array() === $keys ) {
			return array();
		}
		$cols  = array();
		$cargs = array();
		$conds = array();
		foreach ( $ids as $n => $a ) {
			// One id, or a serialized list of ids, which ACF stores as strings.
			$pair    = array( (string) $a, '%' . $wpdb->esc_like( '"' . $a . '"' ) . '%' );
			$cols[]  = "(v.meta_value = %s OR v.meta_value LIKE %s) AS u$n";
			$conds[] = '(v.meta_value = %s OR v.meta_value LIKE %s)';
			$cargs   = array_merge( $cargs, $pair );
		}
		$join = '' === $scope ? '' : " INNER JOIN {$wpdb->posts} p ON p.ID = v.post_id";
		$kin  = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one placeholder per value.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.post_id, 'acf' AS meta_key, " . implode( ', ', $cols ) . " FROM {$wpdb->postmeta} v INNER JOIN {$wpdb->postmeta} r ON r.post_id = v.post_id AND r.meta_key = CONCAT('_', v.meta_key)$join WHERE r.meta_value IN ($kin) AND (" . implode( ' OR ', $conds ) . ")$scope", array_merge( $cargs, $keys, $cargs, $sargs ) ), ARRAY_A );
		// Confirm each match as the scan reads the field (a gallery value "12" also holds "1" and "2" as text).
		$out = array();
		foreach ( $rows as $row ) {
			$post  = (int) $row['post_id'];
			$found = array_flip( MediaSiteUses::acf_post_ids( (array) get_post_meta( $post ) ) );
			$any   = false;
			foreach ( $ids as $n => $a ) {
				$row[ 'u' . $n ] = ! empty( $row[ 'u' . $n ] ) && isset( $found[ $a ] ) ? 1 : 0;
				$any             = $any || $row[ 'u' . $n ];
			}
			if ( $any ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Keeps the Elementor matches that are image controls, as the scan reads them: SQL finds every "id" with
	 * one of the numbers, which also matches a menu id or a repeater item. Only the pages SQL matched are read.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with u0, u1... flags.
	 * @param int[]                          $ids  Attachment ids, in flag order.
	 * @return array<int,array<string,mixed>>
	 */
	private static function confirm_elementor( array $rows, array $ids ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$post   = (int) $row['post_id'];
			$cached = false !== wp_cache_get( $post, 'post_meta' );
			$found  = array_flip( MediaScanner::post_elementor_refs( $post ) );
			if ( ! $cached ) {
				// Builder data can be megabytes a page: do not keep it once read.
				wp_cache_delete( $post, 'post_meta' );
			}
			$any = false;
			foreach ( $ids as $n => $a ) {
				$row[ 'u' . $n ] = ! empty( $row[ 'u' . $n ] ) && isset( $found[ $a ] ) ? 1 : 0;
				$any             = $any || $row[ 'u' . $n ];
			}
			if ( $any ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * The full URL and every size URL of an attachment.
	 *
	 * @param int $id Attachment id.
	 * @return string[]
	 */
	private static function urls( int $id ): array {
		$urls = array( (string) wp_get_attachment_url( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		foreach ( array_keys( (array) ( is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array() ) ) as $size ) {
			$src = wp_get_attachment_image_src( $id, (string) $size );
			if ( $src ) {
				$urls[] = (string) $src[0];
			}
		}
		return array_values( array_unique( array_filter( $urls ) ) );
	}
}
