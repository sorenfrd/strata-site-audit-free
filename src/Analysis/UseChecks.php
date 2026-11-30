<?php
/**
 * Where Strata looks for uses before something goes to the trash or is deleted.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\PlaceLabels;
use Strata\Domain\Usage;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;

/**
 * The one list of places Strata checks for uses of a media file, a template, a popup or a synced pattern,
 * with what it found in each. Every Move to trash, Merge and trash and Delete permanently question shows it,
 * so the words always match what is really checked: media reads the same live check the trash fixer and the
 * permanent delete run (LiveMediaUse, MediaSiteUses), templates the uses the builder scan recorded
 * (ElementorReferences and the scan's outside references) plus the Theme Builder conditions as they are now.
 */
final class UseChecks {
	/** Files checked for one question; past this the rest are checked as they are deleted. */
	const MEDIA_FILES = 25;

	/** Uses named under one place; past this they are counted. */
	const USES_SHOWN = 5;

	/**
	 * Where a media file can be used, in the order the list shows them.
	 *
	 * @return array<string,string> Key => label.
	 */
	public static function media_places(): array {
		return array(
			'content'   => __( 'Post, page and template content: images, links, media blocks and inline styles', 'strata-site-audit' ),
			'featured'  => __( 'Featured images', 'strata-site-audit' ),
			'gallery'   => __( 'WooCommerce product galleries', 'strata-site-audit' ),
			'elementor' => __( 'Elementor data and page settings', 'strata-site-audit' ),
			'acf'       => __( 'ACF image, file and gallery fields', 'strata-site-audit' ),
			'menus'     => __( 'Menus', 'strata-site-audit' ),
			'widgets'   => __( 'Widgets', 'strata-site-audit' ),
			'terms'     => __( 'WooCommerce category images', 'strata-site-audit' ),
			'settings'  => __( 'Site icon, logo, header and background image', 'strata-site-audit' ),
			'css'       => __( 'Custom CSS and theme stylesheets', 'strata-site-audit' ),
		);
	}

	/**
	 * Every place Strata checks for uses of these media files right now, with the uses it found.
	 *
	 * @param int[]                $ids    Attachment ids.
	 * @param int                  $limit  Most files checked; the rest are left to the check made as each is deleted.
	 * @param AssetRepository|null $assets Assets, for the CSS uses the last media scan recorded and what it could not read.
	 * @param ScanRepository|null  $scans  Scans, for that media scan.
	 * @return array{items:array<int,array<string,mixed>>,cannot_see:string,basis:string,files:int,capped:bool}
	 */
	public static function media( array $ids, int $limit = self::MEDIA_FILES, ?AssetRepository $assets = null, ?ScanRepository $scans = null ): array {
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$checked = array_slice( $ids, 0, max( 0, $limit ) );
		$found   = array_fill_keys( array_keys( self::media_places() ), array() );
		$site    = LiveMediaUse::site_uses( $checked );
		$posts   = LiveMediaUse::places_many( $checked );
		$styles  = LiveMediaUse::style_uses( $checked );
		$held    = LiveMediaUse::held( $checked );
		$record  = self::recorded_css( $checked, $assets, $scans );
		$vias    = array();
		foreach ( array( 'content', 'featured', 'gallery', 'elementor', 'acf' ) as $via ) {
			$vias[ LiveMediaUse::place_label( $via ) ] = $via;
		}
		$many = count( $checked ) > 1;
		foreach ( $checked as $id ) {
			$file = $many ? self::file_name( $id ) : '';
			foreach ( $site[ $id ] ?? array() as $use ) {
				$key             = self::site_key( (string) $use['name'] );
				$found[ $key ][] = self::use_entry( $use['title'], $use['place'], self::site_edit_url( $key ), $file );
			}
			foreach ( $posts[ $id ] ?? array() as $place ) {
				if ( (int) $place['post_id'] <= 0 ) {
					continue; // Site uses are read above, with their names.
				}
				foreach ( array_map( 'trim', explode( ',', (string) $place['place'] ) ) as $label ) {
					$key             = $vias[ $label ] ?? 'content';
					$found[ $key ][] = self::use_entry( $place['title'], '', admin_url( 'post.php?post=' . (int) $place['post_id'] . '&action=edit' ), $file );
				}
			}
			// The Additional CSS and the theme's stylesheets as they are now. A theme file has no link.
			foreach ( $styles[ $id ] ?? array() as $use ) {
				$found['css'][] = self::use_entry( $use['title'], '', $use['theme'] ? '' : admin_url( 'customize.php?autofocus[section]=custom_css' ), $file );
			}
			// CSS the last media scan found the file in and the read just made did not: a snippet plugin's or a
			// builder's CSS, which only the scan reads, or a stylesheet past what the check reads. The trash or
			// delete keeps the file for it, so the list names it.
			foreach ( array_diff( $record[ $id ] ?? array(), array_column( $styles[ $id ] ?? array(), 'title' ) ) as $label ) {
				/* translators: %s: the name of some CSS, such as a snippet's title or a theme file. */
				$found['css'][] = self::use_entry( sprintf( __( '%s (found by the last media scan)', 'strata-site-audit' ), $label ), '', '', $file );
			}
			// A file kept because not every theme stylesheet could be read: the words the trash or delete uses.
			if ( isset( $held[ $id ] ) ) {
				$found['css'][] = self::use_entry( $held[ $id ], '', '', $file );
			}
			// What the scan could not read to the end may name any file, and keeps every file out of the trash.
			// A thing with a name (a stylesheet, the code of a page) is listed with the CSS. Posts, settings or
			// styles that could not be read at all are listed with the content, in the words the trash uses.
			// No link: it is a theme file, a plugin's CSS or content, not the Additional CSS of the Customizer.
			foreach ( self::unread( $assets, $scans ) as $key => $label ) {
				if ( \Strata\Scanners\MediaScanner::CONTENT_KEY === $key ) {
					$found['content'][] = self::use_entry( \Strata\Fixes\Fixers\TrashMediaFixer::content_unread_message(), '', '', $file );
					continue;
				}
				/* translators: %s: what was not read: the name of a stylesheet, such as a theme file, or the code of a page as in "the code in Home". */
				$found['css'][] = self::use_entry( sprintf( __( '%s (not read to the end, so it may use this file)', 'strata-site-audit' ), $label ), '', '', $file );
			}
		}
		return array(
			'items'      => self::items( self::media_places(), $found ),
			'cannot_see' => __( 'Strata cannot see files used from theme or plugin PHP code, on other sites or in emails.', 'strata-site-audit' ),
			'basis'      => __( 'Checked just now.', 'strata-site-audit' ),
			'files'      => count( $checked ),
			'capped'     => count( $ids ) > count( $checked ),
		);
	}

	/**
	 * Every place the builder scan looks for uses of a template, popup or synced pattern, with the uses it
	 * recorded, and the Theme Builder display conditions as they are now.
	 *
	 * @param string  $kind       template, popup or reusable_block.
	 * @param Usage[] $usages     Uses the last scan recorded.
	 * @param int     $conditions Display conditions it has now.
	 * @param AssetRepository|null $assets Assets, to read the documents the last builder scan could not read.
	 * @param ScanRepository|null  $scans  Scans.
	 * @return array{items:array<int,array<string,mixed>>,cannot_see:string,basis:string,files:int,capped:bool}
	 */
	public static function template( string $kind, array $usages, int $conditions, ?AssetRepository $assets = null, ?ScanRepository $scans = null ): array {
		$pattern = 'reusable_block' === $kind;
		$places  = $pattern
			? array(
				'content' => __( 'Posts, pages and templates that insert it', 'strata-site-audit' ),
				'widgets' => __( 'Block widgets', 'strata-site-audit' ),
			)
			: array(
				'content'    => __( 'Pages, posts, templates and popups: Elementor widgets and links that show it, and [elementor-template] shortcodes', 'strata-site-audit' ),
				'widgets'    => __( 'Widgets with an [elementor-template] shortcode', 'strata-site-audit' ),
				'menus'      => __( 'Menu links that open it', 'strata-site-audit' ),
				'conditions' => __( 'Theme Builder display conditions', 'strata-site-audit' ),
			);
		if ( 'template' === $kind ) {
			unset( $places['menus'] ); // Only a popup opens from a menu link.
		}
		$found = array_fill_keys( array_keys( $places ), array() );
		$posts = array();
		foreach ( $usages as $u ) {
			if ( 'post' === $u->object_type ) {
				$posts[ $u->object_id ] = true;
			} elseif ( 'option' === $u->object_type ) {
				$found['widgets'][] = self::use_entry( __( 'Widgets', 'strata-site-audit' ), '', admin_url( 'widgets.php' ) );
			}
		}
		foreach ( PlaceLabels::describe( array_keys( $posts ) ) as $p ) {
			$key             = 'nav_menu_item' === $p['type'] && isset( $found['menus'] ) ? 'menus' : 'content';
			$found[ $key ][] = self::use_entry( (string) $p['title'], (string) $p['kind'], (string) $p['edit_url'] );
		}
		// A page the last builder scan could not read may use a template or popup (not a block pattern).
		$unread = $pattern || null === $assets || null === $scans ? 0 : \Strata\Scanners\BuilderInventoryScanner::unread_in_view( $scans, $assets );
		if ( $unread > 0 ) {
			$found['content'][] = self::use_entry( _n( 'A page was not read in the last scan, so it may use this', 'Some pages were not read in the last scan, so one may use this', $unread, 'strata-site-audit' ), '', '' );
		}
		$out = self::items( $places, $found );
		foreach ( $out as $i => $item ) {
			if ( 'conditions' === $item['key'] ) {
				$out[ $i ]['found'] = $conditions;
			}
		}
		return array(
			'items'      => $out,
			'cannot_see' => $pattern
				? __( 'Strata cannot see patterns inserted from theme or plugin PHP code, or used on other sites.', 'strata-site-audit' )
				: __( 'Strata cannot see templates shown from theme or plugin PHP code (a do_shortcode call, for example), or used on other sites.', 'strata-site-audit' ),
			'basis'      => $pattern ? __( 'From the last scan.', 'strata-site-audit' ) : __( 'From the last scan, and the display conditions as they are now.', 'strata-site-audit' ),
			'files'      => 0,
			'capped'     => false,
		);
	}

	/**
	 * The list in order: each place with how many uses were found and the first few named.
	 *
	 * @param array<string,string>                          $places Key => label.
	 * @param array<string,array<int,array<string,string>>> $found  Key => uses.
	 * @return array<int,array<string,mixed>>
	 */
	private static function items( array $places, array $found ): array {
		$out = array();
		foreach ( $places as $key => $label ) {
			$uses  = array_values( array_unique( $found[ $key ] ?? array(), SORT_REGULAR ) );
			$out[] = array(
				'key'   => $key,
				'label' => $label,
				'found' => count( $uses ),
				'uses'  => array_slice( $uses, 0, self::USES_SHOWN ),
			);
		}
		return $out;
	}

	/**
	 * One use: where, what holds it there, its edit link and, when several files are checked, which file.
	 *
	 * @param string $title    Title.
	 * @param string $place    What holds it there, or ''.
	 * @param string $edit_url Edit link, or ''.
	 * @param string $file     File name, or ''.
	 * @return array<string,string>
	 */
	private static function use_entry( string $title, string $place, string $edit_url, string $file = '' ): array {
		return array(
			'title'    => $title,
			'place'    => $place,
			'edit_url' => $edit_url,
			'file'     => $file,
		);
	}

	/**
	 * The list place of a site-wide use, from the name MediaSiteUses stores it under.
	 *
	 * @param string $name Name, such as site_icon, menu:12, widget:widget_text-2 or term:5:thumbnail_id.
	 */
	private static function site_key( string $name ): string {
		$type = explode( ':', $name, 2 )[0];
		if ( 'menu' === $type ) {
			return 'menus';
		}
		if ( 'widget' === $type ) {
			return 'widgets';
		}
		if ( 'term' === $type ) {
			return ':thumbnail_id' === substr( $name, -13 ) ? 'terms' : 'acf';
		}
		if ( 'acf-option' === $type ) {
			return 'acf';
		}
		return 'settings';
	}

	/**
	 * Where a site-wide use is edited.
	 *
	 * @param string $key List place.
	 */
	private static function site_edit_url( string $key ): string {
		$pages = array(
			'menus'    => 'nav-menus.php',
			'widgets'  => 'widgets.php',
			'settings' => 'customize.php',
		);
		return isset( $pages[ $key ] ) ? admin_url( $pages[ $key ] ) : '';
	}

	/**
	 * The CSS that names each file, as the last media scan recorded it: every use that is not in a post or a
	 * site setting. Two reads for all the files together.
	 *
	 * @param int[]                $ids    Attachment ids.
	 * @param AssetRepository|null $assets Assets.
	 * @param ScanRepository|null  $scans  Scans.
	 * @return array<int, string[]> Labels of the CSS, by attachment id.
	 */
	private static function recorded_css( array $ids, ?AssetRepository $assets, ?ScanRepository $scans ): array {
		if ( null === $assets || null === $scans || array() === $ids ) {
			return array();
		}
		$view = $scans->view();
		$scan = null === $view ? null : $view->scan_for( 'media' );
		if ( null === $scan ) {
			return array();
		}
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ 'attachment:' . $id ] = $id;
		}
		$found  = $assets->find_ids( $scan, 'media', array_keys( $keys ) );
		$usages = $assets->usages_of( array_values( $found ) );
		$out    = array();
		foreach ( $found as $key => $asset ) {
			foreach ( $usages[ $asset ] ?? array() as $u ) {
				if ( 'post' !== $u->object_type && 'option' !== $u->object_type ) {
					$out[ $keys[ $key ] ][] = (string) ( $u->context['label'] ?? __( 'Custom CSS', 'strata-site-audit' ) );
				}
			}
		}
		return array_map( 'array_unique', $out );
	}

	/**
	 * Labels of what the last media scan could not read to the end, by what identifies each
	 * (MediaScanner::unread()).
	 *
	 * @param AssetRepository|null $assets Assets.
	 * @param ScanRepository|null  $scans  Scans.
	 * @return array<int|string,string>
	 */
	private static function unread( ?AssetRepository $assets, ?ScanRepository $scans ): array {
		if ( null === $assets || null === $scans ) {
			return array();
		}
		$view = $scans->view();
		$scan = null === $view ? null : $view->scan_for( 'media' );
		return null === $scan ? array() : \Strata\Scanners\MediaScanner::unread( $assets, (int) $scan );
	}

	/**
	 * A file's name, to tell uses of several files apart.
	 *
	 * @param int $id Attachment id.
	 */
	private static function file_name( int $id ): string {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		return '' === $file ? '#' . $id : wp_basename( $file );
	}
}
