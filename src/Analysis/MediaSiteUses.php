<?php
/**
 * Uses of media outside posts: site settings, global styles, menus, widgets, term images and ACF fields.
 *
 * @package Strata
 */

namespace Strata\Analysis;

use Strata\Scanners\MediaScanner;

defined( 'ABSPATH' ) || exit;

/**
 * One definition of the site-wide uses of attachments, read by the media scan (its options step) and by the
 * check made before a file is trashed, so the two always agree. Each read is a handful of queries over small
 * tables (global styles, menus, widgets, term meta, ACF field settings), whatever the number of files.
 */
final class MediaSiteUses {
	/** The site settings that hold one attachment, by name. */
	const SETTINGS = array( 'site_icon', 'custom_logo', 'header_image', 'background_image' );

	/** Widgets whose settings name files, by option. */
	const WIDGETS = array( 'widget_text', 'widget_custom_html', 'widget_block', 'widget_media_image', 'widget_media_video', 'widget_media_audio', 'widget_media_gallery' );

	/** ACF field types that store attachment ids. */
	const ACF_TYPES = array( 'image', 'file', 'gallery' );

	/**
	 * ACF field keys read in this request; null until read.
	 *
	 * @var string[]|null
	 */
	private static $keys = null;

	/**
	 * Reads the ACF field settings again on the next call (each scan and each live check starts fresh).
	 */
	public static function reset(): void {
		self::$keys = null;
	}

	/**
	 * Every site-wide use, by attachment id. Each place has a name (the key a usage is stored under), a
	 * title and what holds the file there.
	 *
	 * The live check asks about a few files only: it passes $keep, so a file URL in a menu or a widget is
	 * looked up only when it could be one of those files (an image class or an id needs no lookup). The scan
	 * passes nothing and reads every use.
	 *
	 * @param callable|null $keep Given a file URL, whether to look up its attachment. Null looks up every URL.
	 * @return array<int, array<string, array{name:string, title:string, place:string}>> By attachment, then by name.
	 */
	public static function find( ?callable $keep = null ): array {
		self::reset();
		$out      = array();
		$add      = static function ( int $att, string $name, string $title, string $place ) use ( &$out ): void {
			if ( $att > 0 ) {
				$out[ $att ][ $name ] = array(
					'name'  => $name,
					'title' => $title,
					'place' => $place,
				);
			}
		};
		$settings = __( 'Site settings', 'strata-site-audit' );
		$add( (int) get_option( 'site_icon' ), 'site_icon', $settings, LiveMediaUse::setting_label( 'site_icon' ) );
		$add( (int) get_theme_mod( 'custom_logo' ), 'custom_logo', $settings, LiveMediaUse::setting_label( 'custom_logo' ) );
		$add( (int) ( ( (array) get_theme_mod( 'header_image_data' ) )['attachment_id'] ?? 0 ), 'header_image', $settings, LiveMediaUse::setting_label( 'header_image' ) );
		$add( self::background( $keep ), 'background_image', $settings, LiveMediaUse::setting_label( 'background_image' ) );
		foreach ( self::global_styles( $keep ) as $use ) {
			/* translators: %s: theme name. */
			$place = sprintf( __( 'styles of the theme %s', 'strata-site-audit' ), $use['theme'] );
			$add( $use['att'], 'global-styles:' . $use['post'], __( 'Site Editor', 'strata-site-audit' ), $place );
		}
		foreach ( self::menus( $keep ) as $use ) {
			/* translators: %s: menu item title. */
			$place = sprintf( __( 'menu item "%s"', 'strata-site-audit' ), $use['label'] );
			$add( $use['att'], 'menu:' . $use['item'], __( 'Menus', 'strata-site-audit' ), $place );
		}
		foreach ( self::widgets( $keep ) as $use ) {
			$add( $use['att'], 'widget:' . $use['widget'], __( 'Widgets', 'strata-site-audit' ), $use['label'] );
		}
		foreach ( self::terms() as $use ) {
			$add( $use['att'], 'term:' . $use['term'] . ':' . $use['key'], $use['label'], 'thumbnail_id' === $use['key'] ? __( 'category image', 'strata-site-audit' ) : __( 'ACF field', 'strata-site-audit' ) );
		}
		foreach ( self::acf_options() as $use ) {
			/* translators: %s: ACF field name. */
			$add( $use['att'], 'acf-option:' . $use['key'], __( 'Options page', 'strata-site-audit' ), sprintf( __( 'ACF field %s', 'strata-site-audit' ), $use['key'] ) );
		}
		foreach ( self::plugin_uses( $keep ) as $use ) {
			$add( $use['att'], $use['name'], $use['title'], $use['place'] );
		}
		return $out;
	}

	/** Post meta that holds one attachment id: the social images an SEO plugin shows for a post. */
	const META_IDS = array( '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_twitter-image-id', 'rank_math_facebook_image_id', 'rank_math_twitter_image_id' );

	/** Options that hold attachment ids, with the keys that hold them ('' when the option is the id itself). */
	const OPTION_IDS = array(
		'woocommerce_placeholder_image' => array( '' ),
		'wpseo_social'                  => array( 'og_default_image_id', 'og_frontpage_image_id' ),
		'wpseo_titles'                  => array( 'company_logo_id', 'person_logo_id' ),
	);

	/**
	 * Files a plugin or the theme uses with no link in any content: the header images of a rotating header, the
	 * shop's placeholder image, the default social images of an SEO plugin, the social image of one post, and
	 * the files a shop sells as downloads. Trashing one of these breaks something no page shows as an image.
	 *
	 * @param callable|null $keep See find().
	 * @return array<int, array{att:int, name:string, title:string, place:string}>
	 */
	private static function plugin_uses( ?callable $keep ): array {
		global $wpdb;
		$out      = array();
		$settings = __( 'Site settings', 'strata-site-audit' );
		// "Randomize uploaded headers": WordPress keeps no single image, every uploaded header takes its turn.
		if ( 'random-uploaded-image' === get_theme_mod( 'header_image' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uploaded headers are few; read as the site is now.
			$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_is_custom_header' AND meta_value = %s", get_stylesheet() ) );
			foreach ( $ids as $id ) {
				$out[] = array(
					'att'   => (int) $id,
					'name'  => 'header_image',
					'title' => $settings,
					'place' => __( 'a header image shown in turn', 'strata-site-audit' ),
				);
			}
		}
		foreach ( self::OPTION_IDS as $option => $keys ) {
			$value = get_option( $option );
			foreach ( $keys as $key ) {
				$id = '' === $key ? $value : ( is_array( $value ) ? ( $value[ $key ] ?? 0 ) : 0 );
				if ( is_numeric( $id ) && (int) $id > 0 ) {
					$out[] = array(
						'att'   => (int) $id,
						'name'  => 'option:' . $option . ( '' === $key ? '' : ':' . $key ),
						'title' => $settings,
						/* translators: %s: name of a setting as the database holds it. */
						'place' => sprintf( __( 'the setting %s', 'strata-site-audit' ), '' === $key ? $option : $option . ' (' . $key . ')' ),
					);
				}
			}
		}
		$in = implode( ',', array_fill( 0, count( self::META_IDS ) + 1, '%s' ) );
		// These values are an id or a short list of files. Only their start is read, so a value some other
		// plugin stored under the same key never comes into memory whole.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- indexed by meta key; the placeholders are built from the list.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_key, SUBSTRING( m.meta_value, 1, 20000 ) AS held, p.post_title FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN ($in) AND m.meta_value <> '' AND p.post_status NOT IN ('trash','auto-draft','inherit')", array_merge( self::META_IDS, array( '_downloadable_files' ) ) ), ARRAY_A );
		foreach ( $rows as $r ) {
			$title = '' !== (string) $r['post_title'] ? (string) $r['post_title'] : '#' . (int) $r['post_id'];
			if ( '_downloadable_files' !== $r['meta_key'] ) {
				if ( is_numeric( $r['held'] ) && (int) $r['held'] > 0 ) {
					$out[] = array(
						'att'   => (int) $r['held'],
						'name'  => 'meta:' . (int) $r['post_id'] . ':' . $r['meta_key'],
						'title' => $title,
						'place' => __( 'social image', 'strata-site-audit' ),
					);
				}
				continue;
			}
			// A shop's downloads: a list of files by address.
			$files = is_serialized( $r['held'] ) ? @unserialize( $r['held'], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a cut value does not unserialize; no objects are made.
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				$url = is_array( $file ) ? (string) ( $file['file'] ?? '' ) : '';
				if ( '' === $url || ! MediaReferences::in_uploads( $url ) || ( null !== $keep && ! $keep( $url ) ) ) {
					continue;
				}
				$out[] = array(
					'att'   => MediaReferences::attachment_for_url( $url ),
					'name'  => 'meta:' . (int) $r['post_id'] . ':_downloadable_files',
					'title' => $title,
					'place' => __( 'file for download', 'strata-site-audit' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The attachment the Customizer background image shows. WordPress keeps only its URL.
	 *
	 * @param callable|null $keep See find().
	 */
	private static function background( ?callable $keep ): int {
		$url = get_theme_mod( 'background_image' );
		if ( ! is_string( $url ) || '' === $url || ! MediaReferences::in_uploads( $url ) || ( null !== $keep && ! $keep( $url ) ) ) {
			return 0;
		}
		return MediaReferences::attachment_for_url( $url );
	}

	/**
	 * Attachments the Site Editor's global styles name (Appearance > Editor > Styles): a background image of
	 * the site or of a block type (styles.background.backgroundImage with id and url, also under
	 * styles.blocks), and any file URL or url() in the styles, such as their custom CSS.
	 *
	 * WordPress keeps the styles as JSON in one published wp_global_styles post per theme that was ever
	 * customized. Each is read, the active theme's or not, so a file is kept while any of them names it. One
	 * read by post type and status, whatever the number of files; a site has a handful of these posts at most.
	 *
	 * @param callable|null $keep See find().
	 * @return array<int, array{att:int, post:int, theme:string}>
	 */
	private static function global_styles( ?callable $keep ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one small read, indexed by post type and status.
		$rows = (array) $wpdb->get_results( "SELECT ID, post_name, post_content FROM {$wpdb->posts} WHERE post_type = 'wp_global_styles' AND post_status = 'publish' ORDER BY ID ASC", ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$json = json_decode( (string) $r['post_content'], true );
			if ( ! is_array( $json ) ) {
				continue;
			}
			$atts = array();
			self::style_refs( $json, $keep, $atts, 0 );
			if ( array() === $atts ) {
				continue;
			}
			// WordPress names the post after the theme: wp-global-styles-{stylesheet}.
			$slug  = rawurldecode( (string) preg_replace( '/^wp-global-styles-/', '', (string) $r['post_name'] ) );
			$theme = wp_get_theme( $slug );
			$name  = '' !== $slug && $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
			foreach ( array_keys( $atts ) as $att ) {
				$out[] = array(
					'att'   => (int) $att,
					'post'  => (int) $r['ID'],
					'theme' => $name,
				);
			}
		}
		return $out;
	}

	/**
	 * Collects the attachments a decoded piece of global styles names.
	 *
	 * @param array<mixed>    $node  Styles, or a part of them.
	 * @param callable|null   $keep  See find().
	 * @param array<int,bool> $atts  Filled with attachment id => true.
	 * @param int             $depth How deep the part sits; very deep data is not followed.
	 */
	private static function style_refs( array $node, ?callable $keep, array &$atts, int $depth ): void {
		if ( $depth > 20 ) {
			return;
		}
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( 'backgroundImage' === $key && isset( $value['id'] ) && is_numeric( $value['id'] ) && (int) $value['id'] > 0 ) {
					$atts[ (int) $value['id'] ] = true;
				}
				self::style_refs( $value, $keep, $atts, $depth + 1 );
				continue;
			}
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			foreach ( false !== stripos( $value, 'url(' ) ? MediaReferences::from_css( $value ) : array( $value ) as $url ) {
				if ( MediaReferences::in_uploads( $url ) && ( null === $keep || $keep( $url ) ) ) {
					$att = MediaReferences::attachment_for_url( $url );
					if ( $att > 0 ) {
						$atts[ $att ] = true;
					}
				}
			}
		}
	}

	/**
	 * Attachments menu items point at: an attachment item, or a custom link to a file in the uploads folder.
	 *
	 * @param callable|null $keep See find().
	 * @return array<int, array{att:int, item:int, label:string}>
	 */
	private static function menus( ?callable $keep ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- menus are small; one read for every item.
		$rows  = (array) $wpdb->get_results( "SELECT p.ID, p.post_title, m.meta_key, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND m.meta_key IN ('_menu_item_object', '_menu_item_object_id', '_menu_item_url')", ARRAY_A );
		$items = array();
		foreach ( $rows as $r ) {
			$items[ (int) $r['ID'] ]['title']                   = (string) $r['post_title'];
			$items[ (int) $r['ID'] ][ (string) $r['meta_key'] ] = (string) $r['meta_value'];
		}
		$out = array();
		foreach ( $items as $item => $m ) {
			$att = 0;
			if ( 'attachment' === ( $m['_menu_item_object'] ?? '' ) ) {
				$att = (int) ( $m['_menu_item_object_id'] ?? 0 );
			} elseif ( '' !== ( $m['_menu_item_url'] ?? '' ) && MediaReferences::in_uploads( $m['_menu_item_url'] ) && ( null === $keep || $keep( $m['_menu_item_url'] ) ) ) {
				$att = MediaReferences::attachment_for_url( $m['_menu_item_url'] );
			}
			if ( $att > 0 ) {
				$out[] = array(
					'att'   => $att,
					'item'  => $item,
					'label' => '' !== trim( $m['title'] ) ? $m['title'] : get_the_title( $att ),
				);
			}
		}
		return $out;
	}

	/**
	 * Attachments widgets show: text and HTML read as post content, media widgets by id or URL.
	 *
	 * @param callable|null $keep See find().
	 * @return array<int, array{att:int, widget:string, label:string}>
	 */
	private static function widgets( ?callable $keep ): array {
		$out = array();
		foreach ( self::WIDGETS as $option ) {
			$type = substr( $option, strlen( 'widget_' ) );
			foreach ( (array) get_option( $option, array() ) as $n => $instance ) {
				if ( ! is_array( $instance ) ) {
					continue;
				}
				$atts = array();
				foreach ( array( 'text', 'content' ) as $field ) {
					if ( isset( $instance[ $field ] ) && is_string( $instance[ $field ] ) ) {
						$atts = array_merge( $atts, array_keys( MediaScanner::content_refs( $instance[ $field ], $keep ) ) );
					}
				}
				if ( ! empty( $instance['attachment_id'] ) && is_numeric( $instance['attachment_id'] ) ) {
					$atts[] = (int) $instance['attachment_id'];
				} elseif ( ! empty( $instance['url'] ) && is_string( $instance['url'] ) && MediaReferences::in_uploads( $instance['url'] ) && ( null === $keep || $keep( $instance['url'] ) ) ) {
					$atts[] = MediaReferences::attachment_for_url( $instance['url'] );
				}
				if ( isset( $instance['ids'] ) ) {
					$atts = array_merge( $atts, is_array( $instance['ids'] ) ? array_map( 'intval', $instance['ids'] ) : MediaReferences::ids_list( (string) $instance['ids'] ) );
				}
				$title = isset( $instance['title'] ) && is_string( $instance['title'] ) && '' !== trim( $instance['title'] ) ? $instance['title'] : $type;
				foreach ( array_unique( $atts ) as $att ) {
					$out[] = array(
						'att'    => (int) $att,
						'widget' => $type . '-' . $n,
						/* translators: %s: widget title or type. */
						'label'  => sprintf( __( 'widget "%s"', 'strata-site-audit' ), $title ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Attachments terms hold: a category image (WooCommerce thumbnail_id) or an ACF field on the term.
	 *
	 * @return array<int, array{att:int, term:int, key:string, label:string}>
	 */
	private static function terms(): array {
		global $wpdb;
		$keys = self::acf_keys();
		$out  = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- term images are few; indexed by meta key.
		$rows = (array) $wpdb->get_results( "SELECT m.term_id, m.meta_value, t.name FROM {$wpdb->termmeta} m INNER JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE m.meta_key = 'thumbnail_id'", ARRAY_A );
		foreach ( $rows as $r ) {
			$out[] = array(
				'att'   => (int) $r['meta_value'],
				'term'  => (int) $r['term_id'],
				'key'   => 'thumbnail_id',
				'label' => (string) $r['name'],
			);
		}
		if ( array() !== $keys ) {
			$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per key.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.term_id, v.meta_key, v.meta_value, t.name FROM {$wpdb->termmeta} r INNER JOIN {$wpdb->termmeta} v ON v.term_id = r.term_id AND r.meta_key = CONCAT('_', v.meta_key) INNER JOIN {$wpdb->terms} t ON t.term_id = v.term_id WHERE r.meta_value IN ($in)", ...$keys ), ARRAY_A );
			foreach ( $rows as $r ) {
				foreach ( self::ids_in( $r['meta_value'] ) as $att ) {
					$out[] = array(
						'att'   => $att,
						'term'  => (int) $r['term_id'],
						'key'   => (string) $r['meta_key'],
						'label' => (string) $r['name'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Attachments ACF fields on options pages hold: the option <post id>_<name>, with _<post id>_<name> naming
	 * the field. The post id is `options` unless the page was registered with one of its own, so the pair is
	 * known by the field key the second option holds, not by its prefix.
	 *
	 * @return array<int, array{att:int, key:string}>
	 */
	private static function acf_options(): array {
		global $wpdb;
		$keys = self::acf_keys();
		if ( array() === $keys ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per key.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.option_name, v.option_value FROM {$wpdb->options} r INNER JOIN {$wpdb->options} v ON r.option_name = CONCAT('_', v.option_name) WHERE r.option_value IN ($in)", ...$keys ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			foreach ( self::ids_in( $r['option_value'] ) as $att ) {
				$out[] = array(
					'att' => $att,
					'key' => 0 === strpos( (string) $r['option_name'], 'options_' ) ? substr( (string) $r['option_name'], strlen( 'options_' ) ) : (string) $r['option_name'],
				);
			}
		}
		return $out;
	}

	/**
	 * Attachments the ACF image, file and gallery fields stored on one post hold.
	 *
	 * @param array<string, array<int,string>> $meta Every meta of the post, as get_post_meta( $id ) returns it.
	 * @return int[]
	 */
	public static function acf_post_ids( array $meta ): array {
		$keys = array_flip( self::acf_keys() );
		if ( array() === $keys ) {
			return array();
		}
		$out = array();
		foreach ( $meta as $key => $values ) {
			$ref = $meta[ '_' . $key ][0] ?? null;
			if ( '_' !== substr( (string) $key, 0, 1 ) && is_string( $ref ) && isset( $keys[ $ref ] ) ) {
				$out = array_merge( $out, self::ids_in( $values[0] ?? '' ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Keys of the ACF fields that store attachment ids (image, file, gallery): fields saved in the database,
	 * and with ACF loaded the fields registered in PHP or local JSON, which have no post. Empty without ACF.
	 *
	 * @return string[]
	 */
	public static function acf_keys(): array {
		global $wpdb;
		if ( null !== self::$keys ) {
			return self::$keys;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- field settings are few; indexed by post type.
		$rows = (array) $wpdb->get_results( "SELECT post_name, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_status = 'publish'", ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$settings = maybe_unserialize( (string) $r['post_content'] );
			if ( is_array( $settings ) && in_array( $settings['type'] ?? '', self::ACF_TYPES, true ) ) {
				$out[] = (string) $r['post_name'];
			}
		}
		if ( function_exists( 'acf_get_local_fields' ) ) {
			// Sub fields of repeaters and groups are in this list too, each under its own key.
			foreach ( (array) acf_get_local_fields() as $field ) {
				if ( is_array( $field ) && is_string( $field['key'] ?? null ) && '' !== $field['key'] && in_array( $field['type'] ?? '', self::ACF_TYPES, true ) ) {
					$out[] = $field['key'];
				}
			}
		}
		$out        = array_values( array_unique( $out ) );
		self::$keys = $out;
		return $out;
	}

	/**
	 * Attachment ids in a stored field value: one id, or a list of ids (serialized or not).
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	public static function ids_in( $value ): array {
		$value = maybe_unserialize( $value );
		$list  = is_array( $value ) ? $value : array( $value );
		$out   = array();
		foreach ( $list as $v ) {
			if ( is_numeric( $v ) && (int) $v > 0 ) {
				$out[] = (int) $v;
			}
		}
		return $out;
	}
}
