<?php
/**
 * Page builder inventory scanner.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorAdapter;
use Strata\Adapters\Builder\ElementorReferences;
use Strata\Adapters\Builder\PlaceLabels;
use Strata\Analysis\ConditionMatcher;
use Strata\Analysis\Confidence;
use Strata\Analysis\HttpProbe;
use Strata\Analysis\LiveRender;
use Strata\Contracts\BuilderAdapter;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;
use Strata\Domain\WorkItem;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;

/**
 * Inventories builder widgets, templates, popups, globals, custom HTML and links, then finds dead assets.
 */
class BuilderInventoryScanner implements Scanner {
	const ID = 'builder-inventory';

	/** Places a finding lists in its evidence; the drawer loads the rest from the asset's usages. */
	const MAX_FOUND_ON = 50;

	/** Live pages requested per scan to check findings that claim a visible break. */
	const MAX_PROBES = 10;

	/** Kind of the asset that names the Elementor documents a scan could not read (see unread_documents()). */
	const UNREAD_KIND = 'builder_unread';

	/** Document ids the marker keeps; the count goes on past it. */
	const MAX_UNREAD_IDS = 500;

	/**
	 * Key of the note that the live check had no time (see note_live_check()). It is a `scan-error` finding of
	 * this scanner, but no document went unread: readers that count builder scan errors as unread items leave
	 * it out.
	 */
	const LIVE_NOTE = self::ID . ':live-check';

	/** @var ElementorAdapter */
	private $elementor;
	/** @var ElementorReferences */
	private $refs;
	/** @var ConditionMatcher */
	private $conditions;
	/** @var BuilderAdapter|null */
	private $gutenberg;
	/** @var array<string,int> Asset id cache for this request. */
	private $ids = array();
	/** @var HttpProbe|null Page fetcher for the live check; without one nothing is seen on the live site. */
	private $probe;
	/** @var float Seconds the live check may run when the runner gave no deadline (a run outside the runner). */
	protected $live_seconds = 20.0;

	/**
	 * @param ElementorAdapter    $elementor  Elementor reader.
	 * @param ElementorReferences $refs       Reference extractor.
	 * @param ConditionMatcher    $conditions Condition matcher.
	 * @param BuilderAdapter|null $gutenberg  Block editor reader.
	 * @param HttpProbe|null      $probe      Page fetcher for the live check.
	 */
	public function __construct( ElementorAdapter $elementor, ElementorReferences $refs, ConditionMatcher $conditions, ?BuilderAdapter $gutenberg = null, ?HttpProbe $probe = null ) {
		$this->elementor  = $elementor;
		$this->refs       = $refs;
		$this->conditions = $conditions;
		$this->gutenberg  = $gutenberg;
		$this->probe      = $probe;
	}

	/**
	 * Scanner id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Modules this one reads from.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return \Strata\Engine\ModuleCatalog::requires( self::ID );
	}

	/**
	 * Registers library assets, then yields one item per document.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		if ( $this->elementor->is_active() || null !== $this->elementor->kit_id() ) {
			$ctx->set_source_status( 'elementor', 'ok' );
			foreach ( $this->elementor->list_assets() as $asset ) {
				$ctx->assets()->add( $ctx->scan_id(), $asset );
			}
			if ( null !== $this->elementor->kit_id() ) {
				yield array( 'adapter' => 'elementor-kit' );
			}
			foreach ( $this->elementor->list_documents() as $post_id ) {
				yield array(
					'adapter' => 'elementor',
					'post_id' => $post_id,
				);
			}
		}
		if ( null !== $this->gutenberg && $this->gutenberg->is_active() ) {
			$ctx->set_source_status( 'gutenberg', 'ok' );
			foreach ( $this->gutenberg->list_assets() as $asset ) {
				$ctx->assets()->add( $ctx->scan_id(), $asset );
			}
			foreach ( $this->gutenberg->list_documents() as $post_id ) {
				yield array(
					'adapter' => 'gutenberg',
					'post_id' => $post_id,
				);
			}
		}
	}

	/**
	 * Processes one document.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
		$adapter = (string) ( $item->payload['adapter'] ?? '' );
		if ( 'elementor-kit' === $adapter ) {
			$this->process_kit( $ctx );
			return;
		}
		$post_id = (int) ( $item->payload['post_id'] ?? 0 );
		if ( 'gutenberg' === $adapter && null !== $this->gutenberg ) {
			$this->process_gutenberg( $post_id, $ctx );
			return;
		}
		if ( 'elementor' === $adapter ) {
			$this->process_elementor( $post_id, $ctx );
		}
	}

	/**
	 * Cross-document findings.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$scan       = $ctx->scan_id();
		$assets     = $ctx->assets();
		$conditions = $this->elementor->conditions();
		$this->outside_references( $ctx );

		// A document that was not read may use any template or global, so none of them is called unused.
		$unread = $this->has_unread( $ctx );
		if ( $unread ) {
			// Nothing is listed as unused: what was listed before is not resolved (see ScanContext::UNREAD).
			$ctx->declare_incomplete( self::ID, ScanContext::UNREAD );
		}

		foreach ( $unread ? array() : array( 'template', 'popup' ) as $kind ) {
			$counts = $assets->usage_counts( $scan, $kind );
			foreach ( $assets->by_kind( $scan, $kind ) as $asset ) {
				$tid         = (int) ( $asset->meta['post_id'] ?? 0 );
				$has_include = false;
				foreach ( $conditions[ $tid ] ?? array() as $c ) {
					if ( 0 === strpos( $c, 'include/' ) ) {
						$has_include = true;
					}
				}
				if ( 0 === ( $counts[ (int) $asset->id ] ?? 0 ) && ! $has_include ) {
					$ctx->report(
						new Finding(
							self::ID,
							'unused-template',
							'notice',
							/* translators: %s: template title. */
							sprintf( __( 'Unused %1$s: %2$s', 'strata-site-audit' ), 'popup' === $kind ? __( 'popup', 'strata-site-audit' ) : __( 'template', 'strata-site-audit' ), $asset->label ),
							array(
								'key'         => $asset->key,
								'template_id' => $tid,
								'title'       => $asset->label,
								'type'        => (string) ( $asset->meta['template_type'] ?? $kind ),
								'edit_url'    => $this->edit_url( $tid, 'elementor' ),
							),
							$asset->id,
							'trash-template'
						)
					);
				}
			}
		}

		if ( ! $unread ) {
			/* translators: %s: global color name. */
			$this->unused_globals( $ctx, 'global_color', 'unused-global-color', __( 'Unused global color: %s', 'strata-site-audit' ) );
			/* translators: %s: global font name. */
			$this->unused_globals( $ctx, 'global_font', 'unused-global-font', __( 'Unused global font: %s', 'strata-site-audit' ) );
		}
		$this->condition_overlaps( $ctx, $conditions );
		// Pages are loaded until the batch deadline; findings not checked by then stay unverified.
		$deadline = $ctx->deadline() ?? microtime( true ) + $this->live_seconds;
		$live     = null === $this->probe ? null : new LiveRender( $this->probe, $scan, self::MAX_PROBES, $deadline );
		$this->inactive_widgets( $ctx, $live );
		$this->orphans_live( $ctx, $live );
		if ( null !== $live && 0 === $live->requested() && $live->out_of_time() ) {
			$this->note_live_check( $ctx );
		}
		$this->draft_only( $ctx, $unread );
		if ( null !== $this->gutenberg && method_exists( $this->gutenberg, 'finalize' ) ) {
			$this->gutenberg->finalize( $ctx );
		}
	}

	/**
	 * Says that the live check was started with no time left: a finalize that cannot stop part way was started
	 * late in its batch, so no page was loaded and every finding that waits for the live site stays unverified.
	 * One note for the scan, however often finalize runs. The area is complete, so nothing is held back.
	 * The note explains itself (`explanation`): the general words for a scan error, that an item could not be
	 * read, are not true of it.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function note_live_check( ScanContext $ctx ): void {
		$ctx->report(
			new Finding(
				self::ID,
				'scan-error',
				'info',
				__( 'The live check ran out of time, so these findings are not verified. Scan Builder again.', 'strata-site-audit' ),
				array(
					'key'         => self::LIVE_NOTE,
					'explanation' => __( 'The scan had no time left to load your live pages, so the findings of this area are shown but were not checked on them.', 'strata-site-audit' ),
				)
			)
		);
	}

	/**
	 * Whether this scan left a document unread. The marker is the record; a builder `scan-error` finding of
	 * this scan counts too, and when the marker is missing it is written here, so the fixers and the use
	 * checklist (which read only the marker) see it. The live check note (LIVE_NOTE) is no unread document:
	 * a finalize that runs again finds its own note here.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function has_unread( ScanContext $ctx ): bool {
		if ( self::unread_documents( $ctx->assets(), $ctx->scan_id() )['count'] > 0 ) {
			return true;
		}
		$unread = self::unread_errors( $ctx );
		if ( $unread < 1 ) {
			return false;
		}
		$id = $ctx->assets()->find_or_add( $ctx->scan_id(), new Asset( self::UNREAD_KIND, self::ID, 'elementor', '', array() ) );
		$ctx->assets()->update_meta(
			$id,
			array(
				'ids'   => array(),
				'count' => $unread,
			)
		);
		return true;
	}

	/**
	 * How many `scan-error` findings of this scan say the builder inventory could not read something: all of
	 * this scanner's but the live check note, which a scan holds once at most. The note is looked up by its
	 * fingerprint, so the count is exact wherever the note sits among the rows.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public static function unread_errors( ScanContext $ctx ): int {
		$total = (int) $ctx->findings()->query(
			array(
				'scan_id' => $ctx->scan_id(),
				'scanner' => self::ID,
				'rule'    => 'scan-error',
			),
			1,
			1
		)['total'];
		if ( $total < 1 ) {
			return 0;
		}
		return $ctx->findings()->id_of( $ctx->scan_id(), sha1( 'scan-error|' . self::LIVE_NOTE ) ) > 0 ? $total - 1 : $total;
	}

	/**
	 * How many Elementor documents the builder scan of the current view could not read. The fixers and the use
	 * checklist ask this before they say a template or global is unused, so an old finding is refused too.
	 *
	 * @param ScanRepository  $scans  Scans.
	 * @param AssetRepository $assets Assets.
	 */
	public static function unread_in_view( ScanRepository $scans, AssetRepository $assets ): int {
		$view = $scans->view();
		$scan = null === $view ? null : $view->scan_for( self::ID );
		return null === $scan ? 0 : self::unread_documents( $assets, (int) $scan )['count'];
	}

	/**
	 * Records that an Elementor document could not be read (too large, or not valid JSON). Safe to repeat for
	 * the same document, as a replayed item does.
	 *
	 * @param ScanContext $ctx     Context.
	 * @param int         $post_id Document.
	 */
	private function mark_unread( ScanContext $ctx, int $post_id ): void {
		$id     = $ctx->assets()->find_or_add( $ctx->scan_id(), new Asset( self::UNREAD_KIND, self::ID, 'elementor', '', array() ) );
		$marker = $ctx->assets()->get( $id );
		if ( null === $marker ) {
			return;
		}
		$ids = array_map( 'intval', (array) ( $marker->meta['ids'] ?? array() ) );
		if ( in_array( $post_id, $ids, true ) ) {
			return;
		}
		if ( count( $ids ) < self::MAX_UNREAD_IDS ) {
			$ids[] = $post_id;
		}
		$ctx->assets()->update_meta(
			$id,
			array(
				'ids'   => $ids,
				'count' => (int) ( $marker->meta['count'] ?? 0 ) + 1,
			)
		);
	}

	/**
	 * The Elementor documents a scan could not read: how many, and the first ids. While there is one, the
	 * scan reports no template, popup or global as unused, because the document may use it.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Scan.
	 * @return array{count:int, ids:int[]}
	 */
	public static function unread_documents( AssetRepository $assets, int $scan_id ): array {
		$marker = $assets->find( $scan_id, self::UNREAD_KIND, 'elementor' );
		if ( null === $marker ) {
			return array(
				'count' => 0,
				'ids'   => array(),
			);
		}
		$ids = array_values( array_map( 'intval', (array) ( $marker->meta['ids'] ?? array() ) ) );
		return array(
			'count' => max( count( $ids ), (int) ( $marker->meta['count'] ?? 0 ) ),
			'ids'   => $ids,
		);
	}

	/**
	 * Kit settings may reference globals too.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function process_kit( ScanContext $ctx ): void {
		$kit = (int) $this->elementor->kit_id();
		foreach ( $this->refs->globals_in_settings( $this->elementor->kit_settings() ) as $ref ) {
			$this->use_asset( $ctx, $this->global_kind( $ref ), 'elementor:' . $ref, 'kit', $kit, array() );
		}
		// Additional CSS in the Customizer can use a global through its CSS variable.
		foreach ( ElementorReferences::css_variable_globals( (string) wp_get_custom_css() ) as $ref ) {
			$this->use_asset( $ctx, $this->global_kind( $ref ), 'elementor:' . $ref, 'option', 0, array( 'name' => 'custom_css' ) );
		}
	}

	/**
	 * Templates and popups used outside Elementor data: [elementor-template] shortcodes in post content and
	 * widgets, popup links in navigation menus, the Elementor Library sidebar widget and maintenance mode. Without these, such templates would be called unused.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function outside_references( ScanContext $ctx ): void {
		global $wpdb;
		$scan = $ctx->scan_id();
		if ( 0 === $ctx->assets()->count_by_kind( $scan, 'template' ) + $ctx->assets()->count_by_kind( $scan, 'popup' ) ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one read-only search per scan.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','nav_menu_item') AND post_status NOT IN ('auto-draft','trash','inherit') AND post_content LIKE %s",
				'%' . $wpdb->esc_like( '[elementor-template' ) . '%'
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			foreach ( self::shortcode_templates( (string) $row['post_content'] ) as $tid ) {
				$this->use_template( $ctx, $tid, 'post', (int) $row['ID'], array() );
			}
		}
		$options = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s",
				$wpdb->esc_like( 'widget_' ) . '%',
				'%' . $wpdb->esc_like( 'elementor-template' ) . '%'
			),
			ARRAY_A
		);
		foreach ( $options as $row ) {
			foreach ( self::shortcode_templates( (string) $row['option_value'] ) as $tid ) {
				$this->use_template( $ctx, $tid, 'option', 0, array( 'name' => (string) $row['option_name'] ) );
			}
		}
		$menu = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND m.meta_key = '_menu_item_url' AND m.meta_value LIKE %s",
				'%' . $wpdb->esc_like( 'elementor-action' ) . '%'
			),
			ARRAY_A
		);
		// phpcs:enable
		foreach ( $menu as $row ) {
			$popup = $this->refs->popup_from_action( (string) $row['meta_value'] );
			if ( null !== $popup ) {
				$this->use_template( $ctx, $popup, 'post', (int) $row['post_id'], array() );
			}
		}
		// The "Elementor Library" sidebar widget shows a template in a widget area.
		foreach ( (array) get_option( 'widget_elementor-library', array() ) as $instance ) {
			if ( is_array( $instance ) && isset( $instance['template_id'] ) && is_numeric( $instance['template_id'] ) && (int) $instance['template_id'] > 0 ) {
				$this->use_template( $ctx, (int) $instance['template_id'], 'option', 0, array( 'name' => 'widget_elementor-library' ) );
			}
		}
		// The template chosen for Elementor's maintenance mode (Elementor > Tools), whether the mode is on now or not.
		$maintenance = get_option( 'elementor_maintenance_mode_template_id', '' );
		if ( is_numeric( $maintenance ) && (int) $maintenance > 0 ) {
			$this->use_template( $ctx, (int) $maintenance, 'option', 0, array( 'name' => 'elementor_maintenance_mode_template_id' ) );
		}
	}

	/**
	 * Template ids in [elementor-template id="..."] shortcodes.
	 *
	 * @param string $text Text, raw or serialized.
	 * @return int[]
	 */
	private static function shortcode_templates( string $text ): array {
		preg_match_all( '/\[elementor-template\s+id=\\\\?["\']?(\d+)/', $text, $m );
		return array_values( array_unique( array_map( 'intval', $m[1] ) ) );
	}

	/**
	 * Records a use of a template or popup, whichever the id is.
	 *
	 * @param ScanContext         $ctx         Context.
	 * @param int                 $tid         Template id.
	 * @param string              $object_type Object type.
	 * @param int                 $object_id   Object id.
	 * @param array<string,mixed> $context     Context.
	 */
	private function use_template( ScanContext $ctx, int $tid, string $object_type, int $object_id, array $context ): void {
		if ( ! $this->use_asset( $ctx, 'template', 'elementor:template:' . $tid, $object_type, $object_id, $context ) ) {
			$this->use_asset( $ctx, 'popup', 'elementor:template:' . $tid, $object_type, $object_id, $context );
		}
	}

	/**
	 * Elementor document.
	 *
	 * @param int         $post_id Post.
	 * @param ScanContext $ctx     Context.
	 */
	private function process_elementor( int $post_id, ScanContext $ctx ): void {
		try {
			$root = $this->elementor->parse_document( $post_id );
		} catch ( \UnexpectedValueException $e ) {
			$this->mark_unread( $ctx, $post_id );
			$ctx->report(
				new Finding(
					self::ID,
					'scan-error',
					'info',
					/* translators: %s: post title. */
					sprintf( __( 'Elementor data could not be read: %s', 'strata-site-audit' ), $this->title( $post_id ) ),
					array(
						'key'      => self::ID . ':elementor:' . $post_id,
						'post_id'  => $post_id,
						'message'  => $e->getMessage(),
						'edit_url' => $this->edit_url( $post_id, 'elementor' ),
					)
				)
			);
			return;
		}
		if ( null === $root ) {
			return;
		}
		$scan  = $ctx->scan_id();
		$refs  = $this->refs->extract( $root );
		$title = $this->title( $post_id );

		foreach ( $refs['widgets'] as $w ) {
			$key = 'elementor:widget:' . $w['widget'];
			$id  = $this->ensure( $ctx, new Asset( 'widget_type', 'elementor', $key, $w['widget'], array( 'builder' => 'elementor' ) ) );
			$ctx->assets()->add_usage( $scan, new Usage( $id, 'post', $post_id, array( 'node_id' => $w['node_id'] ) ) );
		}
		$page_settings = $this->elementor->page_settings( $post_id );
		foreach ( array_unique( array_merge( $refs['globals'], $this->refs->globals_in_settings( $page_settings ) ) ) as $ref ) {
			$this->use_asset( $ctx, $this->global_kind( $ref ), 'elementor:' . $ref, 'post', $post_id, array() );
		}
		foreach ( array(
			'templates' => 'template',
			'popups'    => 'popup',
		) as $list => $kind ) {
			foreach ( $refs[ $list ] as $tid ) {
				$found = $this->use_asset( $ctx, $kind, 'elementor:template:' . $tid, 'post', $post_id, array() );
				if ( ! $found && 'popup' === $kind ) {
					$found = $this->use_asset( $ctx, 'template', 'elementor:template:' . $tid, 'post', $post_id, array() );
				}
				if ( ! $found && 'template' === $kind ) {
					$found = $this->use_asset( $ctx, 'popup', 'elementor:template:' . $tid, 'post', $post_id, array() );
				}
				if ( ! $found ) {
					$ctx->report(
						new Finding(
							self::ID,
							'orphan-template-reference',
							'warning',
							/* translators: 1: page title, 2: template id. */
							sprintf( __( '%1$s shows template #%2$d, which is deleted or in the trash', 'strata-site-audit' ), $title, $tid ),
							array(
								'key'         => $post_id . ':' . $tid,
								'post_id'     => $post_id,
								'template_id' => $tid,
								'edit_url'    => $this->edit_url( $post_id, 'elementor' ),
							)
						)
					);
				}
			}
		}
		foreach ( $refs['html'] as $h ) {
			$id = $ctx->assets()->add(
				$scan,
				new Asset(
					'custom_html',
					'elementor',
					'elementor:html:' . $post_id . ':' . $h['node_id'],
					sprintf( '%s widget on %s', 'shortcode' === $h['widget'] ? 'Shortcode' : 'HTML', $title ),
					array(
						'post_id' => $post_id,
						'node_id' => $h['node_id'],
						'widget'  => $h['widget'],
						'preview' => mb_substr( $h['code'], 0, 500 ),
						'bytes'   => strlen( $h['code'] ),
					)
				)
			);
			$ctx->assets()->add_usage( $scan, new Usage( $id, 'post', $post_id, array( 'node_id' => $h['node_id'] ) ) );
		}
		foreach ( $refs['links'] as $l ) {
			$ctx->assets()->add(
				$scan,
				new Asset(
					'link',
					'elementor',
					'link:' . $post_id . ':' . $l['node_id'] . ':' . $l['setting'],
					$l['url'],
					array(
						'url'     => $l['url'],
						'post_id' => $post_id,
						'node_id' => $l['node_id'],
						'widget'  => $l['widget'],
						'setting' => $l['setting'],
						'element' => 'elementor:' . $l['widget'],
					)
				)
			);
		}
	}

	/**
	 * Block editor document.
	 *
	 * @param int         $post_id Post.
	 * @param ScanContext $ctx     Context.
	 */
	private function process_gutenberg( int $post_id, ScanContext $ctx ): void {
		if ( null !== $this->gutenberg && method_exists( $this->gutenberg, 'process_document' ) ) {
			$this->gutenberg->process_document( $post_id, $ctx );
		}
	}

	/**
	 * Unused custom globals.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param string      $kind  global_color or global_font.
	 * @param string      $rule  Rule id.
	 * @param string      $title Title format.
	 */
	private function unused_globals( ScanContext $ctx, string $kind, string $rule, string $title ): void {
		$counts = $ctx->assets()->usage_counts( $ctx->scan_id(), $kind );
		foreach ( $ctx->assets()->by_kind( $ctx->scan_id(), $kind ) as $asset ) {
			if ( 'custom' !== ( $asset->meta['group'] ?? '' ) || 0 !== ( $counts[ (int) $asset->id ] ?? 0 ) ) {
				continue;
			}
			$ctx->report(
				new Finding(
					self::ID,
					$rule,
					'notice',
					sprintf( $title, $asset->label ),
					array(
						'key'       => $asset->key,
						'global_id' => (string) $asset->meta['global_id'],
						'title'     => $asset->label,
						'value'     => (string) ( $asset->meta['value'] ?? '' ),
					),
					$asset->id,
					'remove-global'
				)
			);
		}
	}

	/**
	 * Same-type Theme Builder templates whose conditions match the same pages.
	 *
	 * @param ScanContext         $ctx        Context.
	 * @param array<int,string[]> $conditions Conditions.
	 */
	private function condition_overlaps( ScanContext $ctx, array $conditions ): void {
		$by_type = array();
		foreach ( $this->elementor->condition_types() as $tid => $type ) {
			if ( 'publish' === get_post_status( $tid ) ) {
				$by_type[ $type ][] = $tid;
			}
		}
		foreach ( $by_type as $type => $ids ) {
			sort( $ids );
			$count = count( $ids );
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a    = $ids[ $i ];
					$b    = $ids[ $j ];
					$pair = $this->conditions->template_overlap( $conditions[ $a ] ?? array(), $conditions[ $b ] ?? array() );
					if ( null === $pair ) {
						continue;
					}
					$sa     = $this->conditions->specificity( $pair[0] );
					$sb     = $this->conditions->specificity( $pair[1] );
					$winner = $sa === $sb ? null : ( $sa > $sb ? $a : $b );
					$title  = sprintf(
						/* translators: 1: template type, 2: first template, 3: second template. */
						__( 'Two %1$s templates target the same pages: %2$s and %3$s', 'strata-site-audit' ),
						$type,
						$this->title( $a ),
						$this->title( $b )
					);
					$ctx->report(
						new Finding(
							self::ID,
							'theme-builder-condition-overlap',
							'warning',
							null === $winner ? $title . ' ' . __( '(ambiguous)', 'strata-site-audit' ) : $title,
							array(
								'key'          => 'overlap:' . $a . ':' . $b,
								'type'         => $type,
								'a'            => $a,
								'b'            => $b,
								'conditions_a' => $conditions[ $a ] ?? array(),
								'conditions_b' => $conditions[ $b ] ?? array(),
								'overlap'      => $pair,
								'winner'       => $winner,
							)
						)
					);
				}
			}
		}
	}

	/**
	 * Widget types in use that Elementor no longer has registered. Each is looked for on one published page
	 * that uses it: missing there (and the page shows its Elementor content) confirms the claim; rendered
	 * there means a plugin still provides it on the front end, so nothing is reported; any other outcome
	 * reports it one step lower and says it was not seen on the live site.
	 *
	 * @param ScanContext     $ctx  Context.
	 * @param LiveRender|null $live Live check, or null when there is none.
	 */
	private function inactive_widgets( ScanContext $ctx, ?LiveRender $live ): void {
		$registered = $this->elementor->registered_widgets();
		if ( null === $registered ) {
			return;
		}
		foreach ( $ctx->assets()->by_kind( $ctx->scan_id(), 'widget_type' ) as $asset ) {
			if ( 'elementor' !== $asset->source || in_array( $asset->label, $registered, true ) ) {
				continue;
			}
			$where  = PlaceLabels::evidence( $ctx->assets()->usages( (int) $asset->id ), self::MAX_FOUND_ON );
			$widget = (string) $asset->label;
			$seen   = self::live_check(
				$live,
				$where['posts'],
				static function ( string $html, int $post_id ) use ( $widget ): ?string {
					if ( LiveRender::has_elementor_widget( $html, $widget ) ) {
						return LiveRender::RENDERS;
					}
					return LiveRender::has_elementor_document( $html, $post_id ) ? LiveRender::CONFIRMED : null;
				}
			);
			if ( LiveRender::RENDERS === $seen[0] ) {
				continue;
			}
			$confirmed = LiveRender::CONFIRMED === $seen[0];
			$ctx->report(
				new Finding(
					self::ID,
					'widget-from-inactive-plugin',
					$confirmed ? 'warning' : Confidence::lower( 'warning' ),
					$confirmed
						/* translators: %s: widget name. */
						? sprintf( __( 'Widget "%s" is used but its plugin is not active, so it renders nothing', 'strata-site-audit' ), $widget )
						/* translators: %s: widget name. */
						: sprintf( __( 'Widget "%s" is used but its plugin is not active, so it may render nothing', 'strata-site-audit' ), $widget ),
					array(
						'key'         => $widget,
						'widget'      => $widget,
						'posts'       => $where['posts'],
						'found_on'    => $where['found_on'],
						'found_count' => $where['found_count'],
						'instances'   => $where['instances'],
					) + self::live_evidence( $seen ),
					$asset->id,
					'remove-widget',
					count( $where['posts'] )
				)
			);
		}
	}

	/**
	 * Checks the template references this scan found deleted (reported per document) on the live site, once
	 * per finding: a page that renders the template drops the finding; a page that shows its own Elementor
	 * content without the template confirms it; anything else lowers it one step and says it was not seen.
	 *
	 * @param ScanContext     $ctx  Context.
	 * @param LiveRender|null $live Live check, or null when there is none.
	 */
	private function orphans_live( ScanContext $ctx, ?LiveRender $live ): void {
		$page = $ctx->findings()->query(
			array(
				'scan_id' => $ctx->scan_id(),
				'rule'    => 'orphan-template-reference',
			),
			1,
			1000
		);
		foreach ( $page['items'] as $f ) {
			if ( isset( $f->evidence['live'] ) ) {
				continue; // Checked by an earlier run of this step.
			}
			$post = (int) ( $f->evidence['post_id'] ?? 0 );
			$tid  = (int) ( $f->evidence['template_id'] ?? 0 );
			$seen = self::live_check(
				$live,
				array( $post ),
				static function ( string $html, int $post_id ) use ( $tid ): ?string {
					if ( LiveRender::has_elementor_document( $html, $tid ) ) {
						return LiveRender::RENDERS;
					}
					return LiveRender::has_elementor_document( $html, $post_id ) ? LiveRender::CONFIRMED : null;
				}
			);
			if ( LiveRender::RENDERS === $seen[0] ) {
				$ctx->findings()->delete( (int) $f->id );
				continue;
			}
			$confirmed = LiveRender::CONFIRMED === $seen[0];
			$ctx->findings()->revise(
				(int) $f->id,
				$confirmed ? $f->severity : Confidence::lower( $f->severity ),
				$confirmed
					? $f->title
					/* translators: 1: page title, 2: template id. */
					: sprintf( __( '%1$s refers to template #%2$d, which is deleted or in the trash', 'strata-site-audit' ), $this->title( $post ), $tid ),
				array_merge( $f->evidence, self::live_evidence( $seen ) )
			);
		}
	}

	/**
	 * Runs a live check, or reports it not checked when there is no page fetcher.
	 *
	 * @param LiveRender|null $live     Live check.
	 * @param int[]           $post_ids Posts that hold the problem.
	 * @param callable        $verdict  See LiveRender::check().
	 * @return array{0:string,1:string}
	 */
	private static function live_check( ?LiveRender $live, array $post_ids, callable $verdict ): array {
		if ( null === $live ) {
			return array( 0 === LiveRender::page_of( $post_ids ) ? LiveRender::NOT_PUBLISHED : LiveRender::NOT_CHECKED, '' );
		}
		return $live->check( $post_ids, $verdict );
	}

	/**
	 * Evidence of a live check: the outcome (`live`), the page checked (`live_url`) and the confidence.
	 *
	 * @param array{0:string,1:string} $seen Outcome and address.
	 * @return array<string,string>
	 */
	private static function live_evidence( array $seen ): array {
		$level = LiveRender::CONFIRMED === $seen[0] ? Confidence::CONFIRMED : ( LiveRender::NOT_PUBLISHED === $seen[0] ? Confidence::STORED : Confidence::UNVERIFIED );
		$out   = array(
			'live'       => $seen[0],
			'confidence' => $level,
		);
		if ( '' !== $seen[1] ) {
			$out['live_url'] = $seen[1];
		}
		return $out;
	}

	/**
	 * Assets used only on drafts, private or pending posts.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function draft_only( ScanContext $ctx, bool $unread ): void {
		// "Only used on drafts" says no published use exists; a published document that was not read may be one.
		$kinds    = $unread ? array( 'reusable_block' ) : array( 'template', 'popup', 'global_color', 'global_font', 'reusable_block' );
		$statuses = $ctx->assets()->unpublished_only( $ctx->scan_id(), $kinds );
		if ( array() === $statuses ) {
			return;
		}
		$assets = $ctx->assets()->get_many( array_keys( $statuses ) );
		usort(
			$assets,
			static function ( Asset $a, Asset $b ) use ( $kinds ) {
				return array( array_search( $a->kind, $kinds, true ), $a->id ) <=> array( array_search( $b->kind, $kinds, true ), $b->id );
			}
		);
		$usages = $ctx->assets()->usages_of( array_keys( $statuses ) );
		foreach ( $assets as $asset ) {
			$where = PlaceLabels::evidence( $usages[ (int) $asset->id ] ?? array(), self::MAX_FOUND_ON );
			$ctx->report(
				new Finding(
					self::ID,
					'draft-only-usage',
					'info',
					/* translators: %s: asset label. */
					sprintf( __( '%s is only used on unpublished content', 'strata-site-audit' ), $asset->label ),
					array(
						'key'         => $asset->key,
						'statuses'    => $statuses[ (int) $asset->id ],
						'found_on'    => $where['found_on'],
						'found_count' => $where['found_count'],
					),
					$asset->id
				)
			);
		}
	}

	/**
	 * Adds a usage to an existing asset. Returns false when the asset does not exist.
	 *
	 * @param ScanContext         $ctx         Context.
	 * @param string              $kind        Kind.
	 * @param string              $key         Key.
	 * @param string              $object_type Object type.
	 * @param int                 $object_id   Object id.
	 * @param array<string,mixed> $context     Context.
	 */
	private function use_asset( ScanContext $ctx, string $kind, string $key, string $object_type, int $object_id, array $context ): bool {
		$cache = $ctx->scan_id() . '|' . $kind . '|' . $key;
		if ( ! isset( $this->ids[ $cache ] ) ) {
			$asset = $ctx->assets()->find( $ctx->scan_id(), $kind, $key );
			if ( null === $asset ) {
				return false;
			}
			$this->ids[ $cache ] = (int) $asset->id;
		}
		$ctx->assets()->add_usage( $ctx->scan_id(), new Usage( $this->ids[ $cache ], $object_type, $object_id, $context ) );
		return true;
	}

	/**
	 * Finds or creates an asset and returns its id.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset       $asset Asset.
	 */
	private function ensure( ScanContext $ctx, Asset $asset ): int {
		$cache = $ctx->scan_id() . '|' . $asset->kind . '|' . $asset->key;
		if ( ! isset( $this->ids[ $cache ] ) ) {
			if ( count( $this->ids ) > 5000 ) {
				$this->ids = array(); // Bounded memo: long CLI runs must not grow without limit.
			}
			$this->ids[ $cache ] = $ctx->assets()->find_or_add( $ctx->scan_id(), $asset );
		}
		return $this->ids[ $cache ];
	}

	/**
	 * Asset kind for a typed global ref.
	 *
	 * @param string $ref color:id or font:id.
	 */
	private function global_kind( string $ref ): string {
		return 0 === strpos( $ref, 'font:' ) ? 'global_font' : 'global_color';
	}

	/**
	 * Post title with a fallback.
	 *
	 * @param int $post_id Post.
	 */
	private function title( int $post_id ): string {
		$t = get_the_title( $post_id );
		return '' === $t ? '#' . $post_id : html_entity_decode( $t, ENT_QUOTES );
	}

	/**
	 * Builder edit link.
	 *
	 * @param int    $post_id Post.
	 * @param string $builder Builder.
	 */
	private function edit_url( int $post_id, string $builder ): string {
		if ( 'elementor' === $builder ) {
			return admin_url( 'post.php?post=' . $post_id . '&action=elementor' );
		}
		return admin_url( 'post.php?post=' . $post_id . '&action=edit' );
	}
}
