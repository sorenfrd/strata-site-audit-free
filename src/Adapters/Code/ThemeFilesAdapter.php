<?php
/**
 * Theme files.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\GuardedCodeSource;
use Strata\Contracts\LeftOutCssSource;
use Strata\Contracts\OversizedCodeSource;
use Strata\Contracts\StylesheetSource;
use Strata\Domain\CodeUnit;

/**
 * PHP, CSS and JS files of the active theme and its parent. Scans read them all. The source of a PHP file is
 * handed to a user only when WordPress would show it to them in the Theme File Editor (see refusal()). Strata
 * never writes a theme file, so there is no change to guard.
 *
 * Which folders: the two WordPress runs the site from (get_stylesheet_directory() and
 * get_template_directory()), wherever they are. A theme folder that is a link to a release folder, or one in a
 * theme root registered outside wp-content/themes, is read like any other: its real path is the root every
 * file is checked against (see theme_folder()). The root comes from WordPress, never from what a file says.
 * Nothing outside those two real folders is read: a file or a folder inside a theme that is a link out of it
 * is left out, and said to be left out (see stylesheets()), and a path with `..` or a link in it is judged by
 * where it really ends.
 */
class ThemeFilesAdapter implements CodeSourceAdapter, OversizedCodeSource, GuardedCodeSource, LeftOutCssSource, StylesheetSource {
	const EXTENSIONS = array( 'php', 'css', 'js' );
	const SKIP_DIRS  = array( 'vendor', 'node_modules', '.git', '.github', 'tests', 'test' );
	const MAX_BYTES  = 1048576;
	const MAX_FILES  = 2000;

	/** Most entries (files and folders, of any kind) one walk of a theme folder looks at. See walk(). */
	const MAX_ENTRIES = 50000;

	/**
	 * The folders of SKIP_DIRS that are walked all the same, for their stylesheets only: the site serves a
	 * stylesheet from them like any other, so each is listed and read for what it names, as no unit (see walk()).
	 */
	const CSS_ONLY_DIRS = array( 'vendor', 'node_modules', 'tests', 'test' );

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'theme';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Theme files', 'strata-site-audit' );
	}

	/**
	 * Why the current user may not be sent the source of a theme file, or null. A PHP file holds what the site
	 * keeps private (licence keys, API credentials), so it goes only to a user who has edit_themes: core denies
	 * that capability when DISALLOW_FILE_EDIT is set or file changes are off and, on a network, to anyone who
	 * is not a super admin (map_meta_cap, case 'edit_themes'). Stylesheets and scripts are served to every visitor, so they stay readable.
	 *
	 * @param string $native_id Id, "child/functions.php".
	 */
	public static function refusal( string $native_id ): ?string {
		// An allow-list: anything but a stylesheet or a script is held back, whatever its name looks like.
		if ( 'served' === self::access_kind( $native_id ) ) {
			return null;
		}
		return current_user_can( 'edit_themes' ) ? null : CodeAccess::RESTRICTED;
	}

	/**
	 * The two groups refusal() tells apart: files the site serves to every visitor, and every other file.
	 *
	 * @param string $native_id Id, "child/functions.php".
	 */
	public static function access_kind( string $native_id ): string {
		return in_array( strtolower( pathinfo( $native_id, PATHINFO_EXTENSION ) ), array( 'css', 'js' ), true ) ? 'served' : 'private';
	}

	/**
	 * One id for each group of units refusal() may refuse on this site, for CodeAccess::restricted(): a theme
	 * always has files that are not served.
	 *
	 * @return string[]
	 */
	public static function probes(): array {
		return array( 'parent/functions.php' );
	}

	/**
	 * Always active.
	 */
	public function is_active(): bool {
		return true;
	}

	/**
	 * Units for child and parent theme.
	 *
	 * @return iterable<CodeUnit>
	 */
	public function list_units(): iterable {
		$child   = get_stylesheet_directory();
		$parent  = get_template_directory();
		$targets = $child === $parent ? array( 'parent' => $parent ) : array(
			'child'  => $child,
			'parent' => $parent,
		);
		$count   = 0;
		foreach ( $targets as $where => $dir ) {
			$real_dir = $this->theme_folder( $dir );
			if ( null === $real_dir || '' === $real_dir ) {
				continue;
			}
			$theme = basename( $dir );
			foreach ( $this->files( $real_dir ) as $rel => $path ) {
				if ( ++$count > static::MAX_FILES ) {
					return;
				}
				$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				$code = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local theme file.
				yield new CodeUnit(
					'theme:' . $where . '/' . $rel,
					'theme',
					$ext,
					$code,
					$where,
					true,
					'child' === $where ? 20 : 10,
					self::editor_url( $rel, $theme ),
					$path,
					false,
					$theme . '/' . $rel
				);
			}
		}
	}

	/**
	 * Files of one language in the child and parent theme that are over MAX_BYTES, so they are not units and
	 * are never read. One walk of the theme folders, sizes only.
	 *
	 * @param string $language php, css or js.
	 * @return string[] Labels, as "theme/path/in/theme.css".
	 */
	public function oversized( string $language ): array {
		$child   = get_stylesheet_directory();
		$parent  = get_template_directory();
		$targets = $child === $parent ? array( $parent ) : array( $child, $parent );
		$out     = array();
		foreach ( $targets as $dir ) {
			$real_dir = $this->theme_folder( $dir );
			if ( null === $real_dir || '' === $real_dir ) {
				continue;
			}
			foreach ( array_keys( $this->files( $real_dir, true ) ) as $rel ) {
				if ( strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ) === $language ) {
					$out[] = basename( $dir ) . '/' . $rel;
				}
			}
		}
		return $out;
	}

	/**
	 * The stylesheets of the child and parent theme that are never units: minified files (*.min.css), CSS
	 * files that come after MAX_FILES files in the order list_units() reads them, and CSS files below a folder
	 * the code scan skips (vendor, node_modules, tests, test). They are not analysed as CSS,
	 * but the site may serve them, so the media scan searches them for url() references through get_unit().
	 * Sizes only: nothing is read here, and no query runs. Per theme, the files past the cap come first.
	 *
	 * @return array<int, array{id:string, label:string, bytes:int}>
	 */
	public function left_out_css(): array {
		$out   = array();
		$files = $this->css_files();
		// The theme's own files first, of both themes; the files below the folders walked for stylesheets
		// alone last, so a bound on how many are read falls on those (a node_modules tree can hold hundreds).
		foreach ( array( false, true ) as $skipped ) {
			foreach ( $files as $sheets ) {
				foreach ( array( 'late', 'minified' ) as $kind ) {
					foreach ( $sheets as $sheet ) {
						if ( $kind === $sheet['kind'] && $skipped === $sheet['skipped'] ) {
							$out[] = array(
								'id'    => $sheet['id'],
								'label' => $sheet['label'],
								'bytes' => $sheet['bytes'],
							);
						}
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Every CSS file of the child and parent theme, the child's first, each theme's by path: the units, the
	 * minified files, the files past the cap on the number of files and the files over MAX_BYTES (which
	 * get_unit() does not hand over). Sizes only: nothing is read here, and no query runs.
	 *
	 * What the walk refuses is listed too, marked `refused`, so nobody takes "not listed" for "names no file":
	 * a stylesheet that is a link out of the theme, a linked folder that leaves the theme and may hold a
	 * stylesheet (named by its path in the theme, with a closing slash), and a theme folder that is no theme
	 * (see theme_folder(); named by the folder). A linked folder that points to a place inside the theme, or
	 * holds no stylesheet, leaves nothing out and is not listed. Strata never reads outside the theme; it
	 * says what it did not read.
	 *
	 * @return array<int, array{id:string, label:string, bytes:int, unit:bool, refused:bool}>
	 */
	public function stylesheets(): array {
		$out   = array();
		$files = $this->css_files();
		// The same order as left_out_css(): what is below vendor, node_modules, tests and test comes last, after
		// the own stylesheets of both themes, so a reader with a bound (the check before a trash reads 300
		// files) spends it on the theme first and leaves out those.
		foreach ( array( false, true ) as $skipped ) {
			foreach ( $files as $sheets ) {
				foreach ( $sheets as $sheet ) {
					if ( $skipped !== $sheet['skipped'] ) {
						continue;
					}
					$out[] = array(
						'id'      => $sheet['id'],
						'label'   => $sheet['label'],
						'bytes'   => $sheet['bytes'],
						'unit'    => 'unit' === $sheet['kind'],
						'refused' => 'refused' === $sheet['kind'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * The CSS files of each theme folder from one walk of it, with what each is to list_units(): a unit, late
	 * (past the cap on the number of files, or below a folder that holds no unit), minified, oversized or
	 * refused (see stylesheets()). The cap is counted over the same files in the same order as list_units(), so
	 * it falls on the same file.
	 *
	 * @return array<string, array<int, array{id:string, label:string, bytes:int, kind:string, skipped:bool}>> By child or
	 *         parent; `skipped` for a stylesheet below a folder walked for stylesheets alone.
	 */
	private function css_files(): array {
		$child   = get_stylesheet_directory();
		$parent  = get_template_directory();
		$targets = $child === $parent ? array( 'parent' => $parent ) : array(
			'child'  => $child,
			'parent' => $parent,
		);
		$out     = array();
		$count   = 0;
		foreach ( $targets as $where => $dir ) {
			$real_dir = $this->theme_folder( $dir );
			if ( null === $real_dir ) {
				continue; // No such folder (a child theme whose parent is missing): nothing to read.
			}
			$out[ $where ] = array();
			if ( '' === $real_dir ) {
				// The folder is there, but it is no theme (see theme_folder()). Strata does not read it, and says so.
				$out[ $where ][] = array(
					'id'      => $where . '/',
					'label'   => '' === basename( $dir ) ? $dir : basename( $dir ),
					'bytes'   => 0,
					'kind'    => 'refused',
					'skipped' => false,
				);
				continue;
			}
			foreach ( $this->walk( $real_dir ) as $rel => $file ) {
				if ( $file['refused'] ) {
					// The path '' is the theme folder itself: the walk stopped before it had seen all of it.
					$out[ $where ][] = array(
						'id'      => $where . '/' . $rel,
						'label'   => '' === (string) $rel ? basename( $dir ) : basename( $dir ) . '/' . $rel,
						'bytes'   => 0,
						'kind'    => 'refused',
						'skipped' => false,
					);
					continue;
				}
				if ( $file['minified'] ) {
					$kind = 'minified';
				} elseif ( $file['bytes'] > self::MAX_BYTES ) {
					$kind = 'oversized';
				} elseif ( $file['skipped'] ) {
					// Below a folder that holds no unit: not counted toward the cap, and read like a file past it.
					$kind = 'late';
				} else {
					$kind = ++$count > static::MAX_FILES ? 'late' : 'unit';
				}
				if ( 'css' !== strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ) ) {
					continue;
				}
				$out[ $where ][] = array(
					'id'      => $where . '/' . $rel,
					'label'   => basename( $dir ) . '/' . $rel,
					'bytes'   => $file['bytes'],
					'kind'    => $kind,
					'skipped' => $file['skipped'],
				);
			}
		}
		return $out;
	}

	/**
	 * The Theme File Editor link for a file, or null when the site turns that editor off.
	 *
	 * @param string $rel   Path inside the theme.
	 * @param string $theme Theme folder.
	 */
	private static function editor_url( string $rel, string $theme ): ?string {
		if ( ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ! wp_is_file_mod_allowed( 'capability_edit_themes' ) ) {
			return null;
		}
		return admin_url( 'theme-editor.php?file=' . rawurlencode( $rel ) . '&theme=' . rawurlencode( $theme ) );
	}

	/**
	 * One unit by native id ("child/functions.php"), without walking the whole theme.
	 *
	 * @param string $native_id Native id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		foreach ( $this->list_units_for( $native_id ) as $unit ) {
			return $unit;
		}
		return null;
	}

	/**
	 * Units matching one native id.
	 *
	 * @param string $native_id Native id.
	 * @return iterable<CodeUnit>
	 */
	private function list_units_for( string $native_id ): iterable {
		$parts = explode( '/', $native_id, 2 );
		if ( 2 !== count( $parts ) ) {
			return;
		}
		list( $where, $rel ) = $parts;
		$child               = get_stylesheet_directory();
		$parent              = get_template_directory();
		$dir                 = 'child' === $where ? $child : $parent;
		$real_dir            = $this->theme_folder( $dir );
		$path                = $this->real( $dir . '/' . $rel );
		$ext                 = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
		// Judged by where the path really ends, so `..` and links in it cannot lead out of the theme folder.
		if ( null === $real_dir || '' === $real_dir || false === $path || ! is_file( $path ) || ! $this->inside( $path, $real_dir ) || ! in_array( $ext, self::EXTENSIONS, true ) || filesize( $path ) > self::MAX_BYTES ) {
			return;
		}
		$theme = basename( $dir );
		yield new CodeUnit(
			'theme:' . $native_id,
			'theme',
			$ext,
			(string) file_get_contents( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local theme file.
			$where,
			true,
			'child' === $where ? 20 : 10,
			self::editor_url( $rel, $theme ),
			$path,
			false,
			$theme . '/' . $rel
		);
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @param bool   $on        State.
	 * @throws \LogicException Always.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		throw new \LogicException( 'Theme files cannot be toggled.' );
	}

	/**
	 * Relative path => absolute real path for eligible files inside $dir: the files up to MAX_BYTES, or with
	 * $oversized the files over it. With $minified, the minified stylesheets instead (of any size), which are
	 * in neither of the other two lists. A stylesheet below a folder of CSS_ONLY_DIRS is never in the first
	 * list (it is no unit) and is in the other two by the same rules as any stylesheet.
	 *
	 * @param string $dir       Real theme dir.
	 * @param bool   $oversized Whether to list the files over MAX_BYTES instead.
	 * @param bool   $minified  Whether to list the *.min.css files instead.
	 * @return array<string,string>
	 */
	private function files( string $dir, bool $oversized = false, bool $minified = false ): array {
		$out = array();
		foreach ( $this->walk( $dir ) as $rel => $file ) {
			if ( $file['refused'] || $file['minified'] !== $minified || ( ! $minified && ( $file['bytes'] > self::MAX_BYTES ) !== $oversized ) ) {
				continue;
			}
			if ( $file['skipped'] && ! $oversized && ! $minified ) {
				continue;
			}
			$out[ $rel ] = $file['path'];
		}
		return $out;
	}

	/**
	 * Whether the walk never goes into a folder of this name: a folder of SKIP_DIRS that is not one of
	 * CSS_ONLY_DIRS (version control data, which the site does not serve stylesheets from).
	 *
	 * @param string $name Folder name.
	 */
	private static function unwalked( string $name ): bool {
		return in_array( $name, self::SKIP_DIRS, true ) && ! in_array( $name, self::CSS_ONLY_DIRS, true );
	}

	/**
	 * One walk of a theme folder: every PHP, CSS and JS file in it by its path inside the theme, sorted, with
	 * its real path, its size and whether it is a minified stylesheet. Minified scripts are never listed.
	 * Nothing outside the folder is read: a stylesheet that is a link out of it is listed as `refused`, with
	 * no path and no size, and a linked file of another kind is left out. No linked folder is walked into.
	 * One whose stylesheets this walk does not reach is listed as `refused` (see left_out()); so is a link PHP
	 * cannot follow, unless it plainly leads nowhere (see dangling()).
	 *
	 * The folders of SKIP_DIRS hold no code unit: their PHP and scripts are another project's (a library, a
	 * package, tests), and nothing in them is listed. But the site serves a stylesheet from vendor/ or
	 * node_modules/ like any other, so the folders of CSS_ONLY_DIRS are walked for their stylesheets alone,
	 * each listed with `skipped` set: no unit, and read for what it names like a stylesheet past the cap on
	 * the number of files. They are walked after everything else, so that a huge one can never cost a code
	 * unit its place: see the next paragraph.
	 *
	 * The walk looks at no more than MAX_ENTRIES entries, those of the skipped folders included. Past that it
	 * stops, and what it did not get to is said to be left out: the theme folder itself (listed as `refused`
	 * under the path '') when it stopped among the theme's own files, else the folder of CSS_ONLY_DIRS it
	 * stopped below and each one it had not started (each `refused` under its path with a closing slash).
	 *
	 * @param string $dir Real theme dir.
	 * @return array<string, array{path:string, bytes:int, minified:bool, refused:bool, skipped:bool}>
	 */
	protected function walk( string $dir ): array {
		clearstatcache(); // A size from an earlier walk in this process is not the size now.
		$out     = array();
		$linked  = array(); // Paths of the links left out, each with whether it is listed as a folder.
		$later   = array(); // The folders of CSS_ONLY_DIRS met on the way, walked for stylesheets at the end.
		$seen    = 0;
		$refused = array(
			'path'     => '',
			'bytes'    => 0,
			'minified' => false,
			'refused'  => true,
			'skipped'  => false,
		);
		// The entries of a folder and everything below it. With $css_only the folders of CSS_ONLY_DIRS are gone
		// into as well (the walk is inside one); without it they are noted for later.
		$open = function ( string $root, bool $css_only ) use ( &$linked, &$later, &$seen, $dir ): \RecursiveIteratorIterator {
			return new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
					function ( \SplFileInfo $f ) use ( &$linked, &$later, &$seen, $dir, $css_only ) {
						if ( ++$seen > static::MAX_ENTRIES ) {
							throw new \OverflowException( 'The theme folder has more entries than one walk looks at.' );
						}
						$unwalked = self::unwalked( $f->getFilename() );
						if ( $this->linked_folder( $f ) ) {
							if ( ! $unwalked && $this->left_out( $f->getPathname(), $dir ) ) {
								$linked[ $f->getPathname() ] = true;
							}
							return false;
						}
						if ( $this->dangling( $f ) ) {
							// It may be a folder or a file, and its name does not say which (slick.js may be a folder with
							// a stylesheet in it), so it is left out whatever it is called: as a stylesheet when its name
							// ends in .css, as a folder otherwise.
							if ( ! $unwalked ) {
								$linked[ $f->getPathname() ] = 'css' !== strtolower( $f->getExtension() );
							}
							return false;
						}
						if ( ! $f->isDir() ) {
							return true;
						}
						if ( $unwalked ) {
							return false;
						}
						if ( ! $css_only && in_array( $f->getFilename(), self::CSS_ONLY_DIRS, true ) ) {
							$later[] = $f->getPathname();
							return false;
						}
						return true;
					}
				)
			);
		};
		$rel  = static function ( string $path ) use ( $dir ): string {
			return ltrim( str_replace( '\\', '/', substr( $path, strlen( $dir ) ) ), '/' );
		};
		$take = function ( \SplFileInfo $file, bool $css_only ) use ( &$out, $rel, $dir, $refused ): void {
			$name     = $file->getFilename();
			$ext      = strtolower( $file->getExtension() );
			$minified = 1 === preg_match( '/\.min\.css$/', $name );
			if ( $css_only ? 'css' !== $ext : ( ! $minified && ( ! in_array( $ext, self::EXTENSIONS, true ) || preg_match( '/\.min\.(js|css)$/', $name ) ) ) ) {
				return;
			}
			$real = $this->real( $file->getPathname() );
			if ( false === $real ) {
				return; // A link to nothing, or a file that went away: the site serves nothing there.
			}
			if ( ! $this->inside( $real, $dir ) ) {
				if ( 'css' === $ext ) {
					$out[ $rel( $file->getPathname() ) ] = $refused;
				}
				return;
			}
			$out[ $rel( $file->getPathname() ) ] = array(
				'path'     => $real,
				'bytes'    => (int) filesize( $real ),
				'minified' => $minified,
				'refused'  => false,
				'skipped'  => $css_only,
			);
		};
		try {
			foreach ( $open( $dir, false ) as $file ) {
				$take( $file, false );
			}
		} catch ( \OverflowException $e ) {
			$out[''] = $refused;
			$later   = array(); // Nothing more is looked at: the theme folder itself is said to be left out.
		}
		sort( $later ); // The same folders in the same order on every machine, whatever order the disk lists in.
		foreach ( $later as $n => $folder ) {
			try {
				foreach ( $open( (string) $folder, true ) as $file ) {
					$take( $file, true );
				}
			} catch ( \OverflowException $e ) {
				// The walk stopped below this folder: it, and each folder not started, is named as left out
				// (by its path with a closing slash, as a folder is), not the theme as a whole.
				foreach ( array_slice( $later, $n ) as $unread ) {
					$out[ $rel( (string) $unread ) . '/' ] = $refused;
				}
				break;
			}
		}
		foreach ( $linked as $path => $folder ) {
			$out[ $rel( (string) $path ) . ( $folder ? '/' : '' ) ] = $refused;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * The real path of a folder WordPress runs a theme from, which is the root every file of that theme is
	 * checked against. Null when there is no such folder, and '' when the folder is there but is no theme:
	 * - it has no style.css, which every theme has (a damaged theme setting such as "../plugins" names one);
	 * - it is the top of a disk;
	 * - it is, or holds, a folder of themes, the content folder or the site's own folder. WordPress gives the
	 *   folder of themes itself when the theme setting is empty, and reading it would read every theme. A
	 *   theme that registers a folder of themes inside itself is refused whole for the same reason: Strata
	 *   cannot tell the theme's own files from the themes in it.
	 *
	 * Where the folder is does not matter otherwise: it may be a link to a release folder, or in a theme root
	 * registered outside wp-content/themes.
	 *
	 * @param string $dir Theme folder as WordPress gives it.
	 */
	private function theme_folder( string $dir ): ?string {
		$real = $this->real( $dir );
		if ( false === $real || ! is_dir( $real ) ) {
			return null;
		}
		if ( dirname( $real ) === $real || ! is_file( $real . DIRECTORY_SEPARATOR . 'style.css' ) ) {
			return '';
		}
		$below = rtrim( $real, '/\\' ) . DIRECTORY_SEPARATOR;
		global $wp_theme_directories;
		foreach ( array_merge( array( WP_CONTENT_DIR . '/themes', WP_CONTENT_DIR, ABSPATH ), (array) $wp_theme_directories ) as $place ) {
			$place = $this->real( (string) $place );
			if ( false !== $place && ( $place === $real || 0 === strpos( $place, $below ) ) ) {
				return '';
			}
		}
		return $real;
	}

	/**
	 * Whether a linked folder of a theme holds stylesheets the walk of the theme does not reach:
	 * - it leaves the theme folder for a place that may hold a stylesheet. The names in that place are looked
	 *   at, never a file's content, and none of them is kept or shown: the link is named by its own path;
	 * - it points into a folder of the theme the walk never goes into (see unwalked()) that may hold a
	 *   stylesheet. The site serves that stylesheet under the link's path, and the walk lists it nowhere.
	 * A link to any other place inside the theme leaves nothing out: its files are listed where they really are.
	 *
	 * @param string $link Path of the linked folder.
	 * @param string $dir  Real theme dir.
	 */
	private function left_out( string $link, string $dir ): bool {
		$real = $this->real( $link );
		if ( false === $real || $real === $dir ) {
			return false;
		}
		if ( $this->inside( $real, $dir ) ) {
			$within = explode( '/', str_replace( '\\', '/', substr( $real, strlen( $dir ) + 1 ) ) );
			return array() !== array_filter( $within, array( self::class, 'unwalked' ) ) && $this->may_hold_css( $real );
		}
		return $this->may_hold_css( $real );
	}

	/**
	 * Whether a folder the walk does not go into may hold a stylesheet, by the names in it: a file that ends
	 * in .css, in the folder or below it, outside the folders the walk never goes into. Also when that cannot be told:
	 * the folder cannot be listed, it holds a link to a folder (which is not followed) or a link PHP cannot
	 * follow, or it has more than MAX_FILES entries (the search stops there).
	 *
	 * @param string $folder Real folder.
	 */
	private function may_hold_css( string $folder ): bool {
		$seen  = 0;
		$stack = array( $folder );
		while ( array() !== $stack ) {
			try {
				foreach ( $this->listing( (string) array_pop( $stack ) ) as $entry ) {
					/** @var \SplFileInfo $entry */
					if ( ++$seen > static::MAX_FILES ) {
						return true;
					}
					if ( self::unwalked( $entry->getFilename() ) ) {
						continue;
					}
					if ( $this->linked_folder( $entry ) || $this->dangling( $entry ) ) {
						return true;
					}
					if ( $entry->isDir() ) {
						$stack[] = $entry->getPathname();
					} elseif ( 'css' === strtolower( $entry->getExtension() ) ) {
						return true;
					}
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The entries of one folder, by name.
	 *
	 * @param string $folder Real folder.
	 * @return \Traversable<\SplFileInfo>
	 * @throws \UnexpectedValueException When the folder cannot be listed.
	 */
	protected function listing( string $folder ): \Traversable {
		return new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS );
	}

	/**
	 * Whether a real path is below a real folder.
	 *
	 * @param string $real Real path.
	 * @param string $root Real folder.
	 */
	protected function inside( string $real, string $root ): bool {
		return 0 === strpos( $real, $root . DIRECTORY_SEPARATOR );
	}

	/**
	 * Where a path really ends, or false when PHP cannot find its end: nothing is there, or the PHP user may
	 * not go there (open_basedir, a folder it has no right to enter). Never a warning: a path outside
	 * open_basedir would write one that names the outside path, and false is the answer either way.
	 *
	 * @param string $path Path.
	 * @return string|false
	 */
	protected function real( string $path ) {
		return @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above: the answer false is handled by every caller.
	}

	/**
	 * Whether an entry is a link: a symbolic link, or a junction on Windows, which reports as neither a file
	 * nor a folder.
	 *
	 * @param \SplFileInfo $entry Entry.
	 */
	protected function is_link( \SplFileInfo $entry ): bool {
		return $entry->isLink() || ! ( $entry->isDir() || $entry->isFile() );
	}

	/**
	 * Whether an entry of a theme folder is a link to a folder. The walk does not go into one.
	 *
	 * @param \SplFileInfo $entry Entry.
	 */
	protected function linked_folder( \SplFileInfo $entry ): bool {
		if ( ! $this->is_link( $entry ) ) {
			return false;
		}
		$real = $this->real( $entry->getPathname() );
		return false !== $real && is_dir( $real );
	}

	/**
	 * Whether an entry is a link PHP cannot follow that may still lead somewhere. The web server can serve
	 * what PHP may not read (a target outside open_basedir, or in a folder the PHP user cannot enter), so such
	 * a link counts as something left out. Only a link that plainly leads nowhere does not: PHP is not
	 * confined, the link's stored target can be read, PHP may look into the deepest folder it can see on the
	 * way to the target, and the next part of the way is no entry there (see entry_exists()). Those two are
	 * all that is asked: no folder is listed and no file is read.
	 *
	 * @param \SplFileInfo $entry Entry.
	 */
	protected function dangling( \SplFileInfo $entry ): bool {
		$link = $entry->getPathname();
		if ( ! $this->is_link( $entry ) || false !== $this->real( $link ) ) {
			return false;
		}
		if ( $this->confined() ) {
			return true;
		}
		$target = $this->stored_target( $link );
		if ( ! is_string( $target ) || '' === $target ) {
			return true;
		}
		if ( 1 !== preg_match( '#^([/\\\\]|[A-Za-z]:)#', $target ) ) {
			$target = dirname( $link ) . DIRECTORY_SEPARATOR . $target;
		}
		// The deepest folder on the way to the target that PHP can see, and the next part of the way under it.
		// The way ends there only when PHP may look into that folder and the next part is no entry in it at
		// all. A next part that is there in any form (a link PHP cannot follow, a folder it may not enter)
		// may lead on unseen, and so may a folder PHP cannot look into.
		$next = $target;
		for ( $at = dirname( $target ), $n = 0; $n < 64; $at = dirname( $at ), $n++ ) {
			$state = $this->folder_state( $at );
			if ( 'none' !== $state ) {
				return 'open' !== $state || $this->entry_exists( $next );
			}
			if ( dirname( $at ) === $at ) {
				break;
			}
			$next = $at;
		}
		return true;
	}

	/**
	 * What PHP can do with a folder: 'none' when it sees no folder there (which is also the answer for a link
	 * it cannot follow), 'open' when it may list and enter it, 'shut' otherwise.
	 *
	 * @param string $path Path.
	 */
	protected function folder_state( string $path ): string {
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- a folder PHP may not ask about answers false, which is handled.
		if ( ! @is_dir( $path ) ) {
			return 'none';
		}
		$open = @is_readable( $path ) && ( '\\' === DIRECTORY_SEPARATOR || @is_executable( $path ) );
		// phpcs:enable
		return $open ? 'open' : 'shut';
	}

	/**
	 * Whether a path is there as an entry of any kind, asked without following it: a link whose target PHP
	 * cannot reach is still there.
	 *
	 * @param string $path Path.
	 */
	protected function entry_exists( string $path ): bool {
		return false !== @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- lstat warns when nothing is there, which is the answer false.
	}

	/**
	 * The target a link stores, as written in it, or false when it cannot be read.
	 *
	 * @param string $link Path of the link.
	 * @return string|false
	 */
	protected function stored_target( string $link ) {
		return @readlink( $link ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an entry that is no link, or cannot be read, answers false, which is handled.
	}

	/**
	 * Whether PHP is confined to some folders (open_basedir), so that a target it cannot find may still be there.
	 */
	protected function confined(): bool {
		return '' !== trim( (string) ini_get( 'open_basedir' ) );
	}
}
