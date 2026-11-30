<?php
/**
 * Every place a shortcode is stored.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Scanners\ShortcodesScanner;

/**
 * Finds the places that hold one shortcode tag: post content, Elementor data and the two classic widget
 * options. Places come back in the LinkPlaces shape, so LinkPlaces::read() and LinkPlaces::write() work on them.
 * A place counts only when ShortcodeStripper would change its value, so text inside code, comments and escaped
 * brackets never counts. A place the stripper would change but cannot change safely (see
 * ShortcodeStripper::strip()) is returned with `unsure` set, so the fix can name it instead of passing over it.
 */
final class ShortcodePlaces {
	/** Rows read per query. */
	const PAGE = 200;

	/** Widget options that hold shortcodes. */
	const WIDGET_OPTIONS = array( 'widget_text', 'widget_block' );

	/**
	 * Tag.
	 *
	 * @var string
	 */
	private $tag;

	/**
	 * Strips the tag.
	 *
	 * @var ShortcodeStripper
	 */
	private $stripper;

	/**
	 * Time after which the search stops, as a microtime.
	 *
	 * @var float
	 */
	private $deadline;

	/**
	 * Places found.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $out = array();

	/**
	 * Places already seen, by identity.
	 *
	 * @var array<string,bool>
	 */
	private $seen = array();

	/**
	 * Set when the search stopped early.
	 *
	 * @var bool
	 */
	private $capped = false;

	/**
	 * Constructor.
	 *
	 * @param string $tag Tag, case sensitive.
	 */
	private function __construct( string $tag ) {
		$this->tag      = $tag;
		$this->stripper = new ShortcodeStripper( $tag );
		$this->deadline = microtime( true ) + LinkPlaces::$budget;
	}

	/**
	 * Places that hold the tag, the posts it was found on first.
	 *
	 * @param string    $tag               Tag, case sensitive.
	 * @param int[]     $found_on_post_ids Posts the scan found it on; always searched, whatever the time budget.
	 * @param bool|null $capped            Set to whether more places may exist than were returned.
	 * @param-out bool  $capped
	 * @return array<int,array<string,mixed>>
	 */
	public static function find( string $tag, array $found_on_post_ids, ?bool &$capped = null ): array {
		$capped = false;
		if ( '' === $tag ) {
			return array();
		}
		$search = new self( $tag );
		$search->run( array_values( array_filter( array_map( 'intval', $found_on_post_ids ) ) ) );
		$capped = $search->capped;
		return $search->out;
	}

	/**
	 * The whole search.
	 *
	 * @param int[] $found_on Posts to search first.
	 */
	private function run( array $found_on ): void {
		if ( array() !== $found_on && ! $this->posts( $found_on ) ) {
			return;
		}
		if ( ! $this->time_left() || ! $this->content() || ! $this->elementor() ) {
			return;
		}
		foreach ( self::WIDGET_OPTIONS as $option ) {
			if ( ! $this->time_left() ) {
				return;
			}
			$widgets = self::placed( $option );
			if ( array() === $widgets ) {
				continue;
			}
			$this->add(
				array(
					'kind'    => 'option',
					'id'      => 0,
					'key'     => $option,
					/* translators: %s: widget type, such as text or custom_html. */
					'label'   => sprintf( __( 'Widget: %s', 'strata-site-audit' ), substr( $option, 7 ) ),
					'widgets' => $widgets,
				),
				false
			);
			if ( $this->capped ) {
				return;
			}
		}
	}

	/**
	 * The widgets of one option that sit in a sidebar, with the field that holds their shortcodes: widget
	 * number => `text` or `content`. Inactive widgets are not placed.
	 *
	 * @param string $option Widget option, `widget_text` or `widget_block`.
	 * @return array<int,string>
	 */
	public static function placed( string $option ): array {
		$sidebars = get_option( 'sidebars_widgets' );
		$prefix   = substr( $option, 7 );
		$field    = 'text' === $prefix ? 'text' : 'content';
		$out      = array();
		if ( ! is_array( $sidebars ) ) {
			return $out;
		}
		foreach ( $sidebars as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || 'array_version' === $sidebar || ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $widget ) {
				if ( is_string( $widget ) && preg_match( '/^' . $prefix . '-(\d+)$/', $widget, $m ) ) {
					$out[ (int) $m[1] ] = $field;
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Whether the time budget is left; marks the search capped when it is not.
	 */
	private function time_left(): bool {
		if ( microtime( true ) >= $this->deadline ) {
			$this->capped = true;
			return false;
		}
		return true;
	}

	/**
	 * Adds a place when its value holds the tag.
	 *
	 * @param array<string,mixed> $place     Place.
	 * @param bool                $elementor Whether the value is Elementor JSON.
	 */
	private function add( array $place, bool $elementor ): void {
		$id = $place['kind'] . '|' . $place['id'] . '|' . $place['key'] . '|' . ( $place['mid'] ?? '' );
		if ( isset( $this->seen[ $id ] ) ) {
			return;
		}
		$this->seen[ $id ] = true;
		$value             = LinkPlaces::read( $place );
		if ( null === $value ) {
			return;
		}
		$unsure = false;
		if ( ! self::strip( $this->stripper, $place, $value, $elementor, $unsure ) ) {
			if ( ! $unsure ) {
				return;
			}
			// It holds the tag, but not where it can be taken out safely: the fix leaves it and names it.
			$place['unsure'] = true;
		}
		if ( count( $this->out ) >= LinkPlaces::CAP ) {
			$this->capped = true;
			return;
		}
		$this->out[] = $place;
	}

	/**
	 * Whether stripping changes the value of a place: widget options only in their placed widgets.
	 *
	 * @param ShortcodeStripper   $stripper   Stripper.
	 * @param array<string,mixed> $place      Place.
	 * @param string              $value      Value.
	 * @param bool                $elementor  Whether the value is Elementor JSON.
	 * @param bool                $unsure     Set when the value holds the tag where it cannot be removed safely.
	 */
	private static function strip( ShortcodeStripper $stripper, array $place, string $value, bool $elementor, bool &$unsure ): bool {
		if ( isset( $place['widgets'] ) ) {
			return $stripper->touches_widgets( $value, self::fields( $place ) );
		}
		return $stripper->strip( $value, $elementor, $unsure ) !== $value;
	}

	/**
	 * The widget fields of a place, with integer widget numbers (a stored place has string keys).
	 *
	 * @param array<string,mixed> $place Place.
	 * @return array<int,string>
	 */
	public static function fields( array $place ): array {
		$out = array();
		foreach ( (array) ( $place['widgets'] ?? array() ) as $number => $field ) {
			$out[ (int) $number ] = (string) $field;
		}
		return $out;
	}

	/**
	 * LIKE patterns for the opening and the closing tag. Elementor JSON escapes the slash of a closing tag.
	 *
	 * @param bool $json Whether the value is JSON.
	 * @return string[]
	 */
	private function likes( bool $json ): array {
		global $wpdb;
		return array(
			'%' . $wpdb->esc_like( '[' . $this->tag ) . '%',
			'%' . $wpdb->esc_like( $json ? '[\\/' . $this->tag : '[/' . $this->tag ) . '%',
		);
	}

	/**
	 * Post type and status conditions with their values.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	private function filter(): array {
		$types    = ShortcodesScanner::post_types();
		$statuses = LinkPlaces::SKIP_STATUSES;
		$sql      = ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_status NOT IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
		return array( $sql, array_merge( $types, $statuses ) );
	}

	/**
	 * Searches the posts the scan named: their content and their Elementor data.
	 *
	 * @param int[] $ids Post ids.
	 * @return bool False when the search is over.
	 */
	private function posts( array $ids ): bool {
		global $wpdb;
		list( $where, $values ) = $this->filter();
		$in                     = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built in filter(); ids are integers.
		$sql   = "SELECT p.ID, p.post_title FROM {$wpdb->posts} p WHERE p.ID IN ($in)$where";
		$posts = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared on the same line.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ) as $r ) {
			$posts[ (int) $r['ID'] ] = (string) $r['post_title'];
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $posts[ $id ] ) ) {
				continue;
			}
			$this->add( $this->content_place( $id, $posts[ $id ] ), false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the meta row id is the place.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data' ORDER BY meta_id", $id ) ) as $mid ) {
				$this->add( $this->elementor_place( $id, (int) $mid, $posts[ $id ] ), true );
			}
			if ( $this->capped ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Post content place.
	 *
	 * @param int    $id    Post id.
	 * @param string $title Raw post title.
	 * @return array<string,mixed>
	 */
	private function content_place( int $id, string $title ): array {
		return array(
			'kind'  => 'post_content',
			'id'    => $id,
			'key'   => 'post_content',
			/* translators: %s: post title. */
			'label' => sprintf( __( 'Post: %s (content)', 'strata-site-audit' ), $this->title( $title ) ),
		);
	}

	/**
	 * Elementor data place.
	 *
	 * @param int    $id    Post id.
	 * @param int    $mid   Meta row id.
	 * @param string $title Raw post title.
	 * @return array<string,mixed>
	 */
	private function elementor_place( int $id, int $mid, string $title ): array {
		return array(
			'kind'  => 'postmeta',
			'id'    => $id,
			'key'   => '_elementor_data',
			'mid'   => $mid,
			/* translators: %s: post title. */
			'label' => sprintf( __( 'Post: %s (Elementor)', 'strata-site-audit' ), $this->title( $title ) ),
		);
	}

	/**
	 * A post title for a label.
	 *
	 * @param string $title Raw title.
	 */
	private function title( string $title ): string {
		$title = trim( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
		return '' === $title ? __( '(no title)', 'strata-site-audit' ) : $title;
	}

	/**
	 * Post content that holds the tag, paged by post id.
	 *
	 * @return bool False when the search is over.
	 */
	private function content(): bool {
		global $wpdb;
		list( $where, $values ) = $this->filter();
		$likes                  = $this->likes( false );
		$after                  = 0;
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built in filter().
		$sql = "SELECT p.ID, p.post_title FROM {$wpdb->posts} p WHERE ( p.post_content LIKE %s OR p.post_content LIKE %s )$where AND p.ID > %d ORDER BY p.ID LIMIT %d";
		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared on the same line.
			$page = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $likes, $values, array( $after, self::PAGE ) ) ), ARRAY_A );
			foreach ( $page as $r ) {
				if ( ! $this->time_left() ) {
					return false;
				}
				$this->add( $this->content_place( (int) $r['ID'], (string) $r['post_title'] ), false );
				if ( $this->capped ) {
					return false;
				}
			}
			if ( count( $page ) < self::PAGE ) {
				return true;
			}
			if ( ! $this->time_left() ) {
				return false;
			}
			$last  = end( $page );
			$after = (int) $last['ID'];
		}
	}

	/**
	 * Elementor data that holds the tag, paged by meta row id.
	 *
	 * @return bool False when the search is over.
	 */
	private function elementor(): bool {
		global $wpdb;
		list( $where, $values ) = $this->filter();
		$likes                  = $this->likes( true );
		$after                  = 0;
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built in filter().
		$sql = "SELECT m.meta_id, m.post_id, p.post_title FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s )$where AND m.meta_id > %d ORDER BY m.meta_id LIMIT %d";
		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared on the same line.
			$page = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $likes, $values, array( $after, self::PAGE ) ) ), ARRAY_A );
			foreach ( $page as $r ) {
				if ( ! $this->time_left() ) {
					return false;
				}
				$this->add( $this->elementor_place( (int) $r['post_id'], (int) $r['meta_id'], (string) $r['post_title'] ), true );
				if ( $this->capped ) {
					return false;
				}
			}
			if ( count( $page ) < self::PAGE ) {
				return true;
			}
			if ( ! $this->time_left() ) {
				return false;
			}
			$last  = end( $page );
			$after = (int) $last['meta_id'];
		}
	}
}
