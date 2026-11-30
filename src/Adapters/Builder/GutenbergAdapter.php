<?php
/**
 * Block editor reader.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\BuilderAdapter;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\Node;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only scans of core tables.

/**
 * Inventories block types and reusable blocks.
 */
class GutenbergAdapter implements BuilderAdapter {
	const SCANNER = 'builder-inventory';

	/** Places a finding lists in its evidence. */
	const MAX_FOUND_ON = 50;

	/** Files and folders read while looking for block.json files; past this Strata is unsure and reports no missing block. */
	const MAX_ENTRIES = 20000;

	/** Folder depth searched for block.json under each plugin and theme. */
	const MAX_DEPTH = 6;

	/**
	 * More folders to search for block.json, for tests.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var string[]
	 */
	public static $extra_block_dirs = array();

	/**
	 * Entries read before the search for block.json gives up; null means MAX_ENTRIES. For tests.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int|null
	 */
	public static $entry_limit = null;

	/** @var array<string,int> */
	private $ids = array();

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'gutenberg';
	}

	/**
	 * Whether any block content exists.
	 */
	public function is_active(): bool {
		foreach ( $this->list_documents() as $unused ) {
			return true;
		}
		return false;
	}

	/**
	 * Non-Elementor posts containing blocks, plus reusable blocks and block templates.
	 *
	 * @return iterable<int>
	 */
	public function list_documents(): iterable {
		global $wpdb;
		$types = array_merge( array_values( get_post_types( array( 'public' => true ) ) ), array( 'wp_block', 'wp_template', 'wp_template_part' ) );
		$types = array_diff( $types, array( 'attachment', 'elementor_library' ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %s placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder'
				WHERE m.post_id IS NULL AND p.post_type IN ($in) AND p.post_status IN ('publish','draft','private','future','pending')
				AND p.post_content LIKE %s ORDER BY p.ID ASC",
				array_merge( array_values( $types ), array( '%' . $wpdb->esc_like( '<!-- wp:' ) . '%' ) )
			)
		);
		// phpcs:enable
		foreach ( $ids as $id ) {
			yield (int) $id;
		}
	}

	/**
	 * Block tree.
	 *
	 * @param int $post_id Post id.
	 */
	public function parse_document( int $post_id ): ?Node {
		$post = get_post( $post_id );
		if ( ! $post || '' === trim( $post->post_content ) ) {
			return null;
		}
		return new Node( 'root', 'document', null, array( 'post_id' => $post_id ), $this->nodes( parse_blocks( $post->post_content ), 'b' ) );
	}

	/**
	 * Reusable blocks.
	 *
	 * @return Asset[]
	 */
	public function list_assets(): array {
		$posts  = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$assets = array();
		foreach ( $posts as $p ) {
			$assets[] = new Asset(
				'reusable_block',
				'gutenberg',
				'gutenberg:reusable:' . $p->ID,
				'' === $p->post_title ? '#' . $p->ID : $p->post_title,
				array(
					'post_id' => (int) $p->ID,
					'status'  => $p->post_status,
				)
			);
		}
		return $assets;
	}

	/**
	 * Block editor has no display conditions.
	 *
	 * @return array<int,string[]>
	 */
	public function conditions(): array {
		return array();
	}

	/**
	 * Records block types and reusable block usages for one document.
	 *
	 * @param int         $post_id Post id.
	 * @param ScanContext $ctx     Context.
	 */
	public function process_document( int $post_id, ScanContext $ctx ): void {
		$root = $this->parse_document( $post_id );
		if ( null === $root ) {
			return;
		}
		$scan     = $ctx->scan_id();
		$usages   = array();
		$patterns = array();
		$root->walk(
			function ( Node $n ) use ( $ctx, $scan, $post_id, &$usages, &$patterns ) {
				if ( 'block' !== $n->el_type || null === $n->widget ) {
					return;
				}
				$id       = $this->ensure( $ctx, new Asset( 'block', 'gutenberg', 'gutenberg:block:' . $n->widget, $n->widget, array( 'builder' => 'gutenberg' ) ) );
				$usages[] = new Usage( $id, 'post', $post_id, array( 'node_id' => $n->id ) );
				if ( 'core/block' === $n->widget && ! empty( $n->settings['ref'] ) ) {
					$ref = (int) $n->settings['ref'];
					if ( ! array_key_exists( $ref, $patterns ) ) {
						$patterns[ $ref ] = $ctx->assets()->find_id( $scan, 'reusable_block', 'gutenberg:reusable:' . $ref );
					}
					if ( $patterns[ $ref ] > 0 && $ref !== $post_id ) {
						$usages[] = new Usage( $patterns[ $ref ], 'post', $post_id, array() );
					}
				}
			}
		);
		$ctx->assets()->add_usages( $scan, $usages );
	}

	/**
	 * Unused reusable blocks and unregistered block types.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$scan = $ctx->scan_id();
		$this->widget_patterns( $ctx );
		$counts = $ctx->assets()->usage_counts( $scan, 'reusable_block' );
		foreach ( $ctx->assets()->by_kind( $scan, 'reusable_block' ) as $asset ) {
			if ( 0 !== ( $counts[ (int) $asset->id ] ?? 0 ) ) {
				continue;
			}
			$ctx->report(
				new Finding(
					self::SCANNER,
					'unused-reusable-block',
					'notice',
					/* translators: %s: block title. */
					sprintf( __( 'Unused synced pattern: %s', 'strata-site-audit' ), $asset->label ),
					array(
						'key'         => $asset->key,
						'template_id' => (int) $asset->meta['post_id'],
						'title'       => $asset->label,
						'edit_url'    => admin_url( 'post.php?post=' . (int) $asset->meta['post_id'] . '&action=edit' ),
					),
					$asset->id,
					'trash-template'
				)
			);
		}
		$known    = null;
		$searched = false; // The search can end as null ("unsure"), so null alone cannot say it has run.
		foreach ( $ctx->assets()->by_kind( $scan, 'block' ) as $asset ) {
			if ( ! $searched ) {
				$known    = $this->known_blocks();
				$searched = true;
			}
			if ( self::may_be_provided( $asset->label, $known ) ) {
				continue;
			}
			$where = PlaceLabels::evidence( $ctx->assets()->usages( (int) $asset->id ), self::MAX_FOUND_ON );
			$ctx->report(
				new Finding(
					self::SCANNER,
					'missing-block-type',
					'warning',
					/* translators: %s: block name. */
					sprintf( __( 'Block "%s" is used but no active plugin provides it', 'strata-site-audit' ), $asset->label ),
					array(
						'key'         => $asset->label,
						'name'        => $asset->label,
						'posts'       => $where['posts'],
						'found_on'    => $where['found_on'],
						'found_count' => $where['found_count'],
						'instances'   => $where['instances'],
					),
					$asset->id,
					'remove-block',
					count( $where['posts'] )
				)
			);
		}
	}

	/**
	 * Synced patterns placed in block widgets count as used.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function widget_patterns( ScanContext $ctx ): void {
		$widgets = get_option( 'widget_block', array() );
		foreach ( is_array( $widgets ) ? $widgets : array() as $widget ) {
			$content = is_array( $widget ) ? (string) ( $widget['content'] ?? '' ) : '';
			if ( false === strpos( $content, 'wp:block' ) || ! preg_match_all( '/<!--\s+wp:(?:core\/)?block\s+(\{[^}]*\})/', $content, $m ) ) {
				continue;
			}
			foreach ( $m[1] as $json ) {
				$attrs = json_decode( $json, true );
				$ref   = is_array( $attrs ) ? (int) ( $attrs['ref'] ?? 0 ) : 0;
				$asset = $ref > 0 ? $ctx->assets()->find( $ctx->scan_id(), 'reusable_block', 'gutenberg:reusable:' . $ref ) : null;
				if ( null !== $asset ) {
					$ctx->assets()->add_usage( $ctx->scan_id(), new Usage( (int) $asset->id, 'option', 0, array( 'name' => 'widget_block' ) ) );
				}
			}
		}
	}

	/**
	 * Block names and namespaces this site may provide: every block registered in PHP, and every block.json
	 * in an active plugin, a must-use plugin or the theme. Null when the search could not finish, so Strata
	 * is not sure of anything. Protected so a test can count how often the folders are searched.
	 *
	 * @return array{names:array<string,bool>,namespaces:array<string,bool>}|null
	 */
	protected function known_blocks(): ?array {
		$names = array();
		foreach ( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			$names[ (string) $name ] = true;
		}
		$dirs = array_merge( array( get_stylesheet_directory(), get_template_directory() ), self::$extra_block_dirs );
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$dirs[] = WPMU_PLUGIN_DIR;
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$slugs = array();
		foreach ( $active as $basename ) {
			$dir = dirname( (string) $basename );
			if ( '.' !== $dir ) {
				$dirs[]        = WP_PLUGIN_DIR . '/' . $dir;
				$slugs[ $dir ] = true;
			}
		}
		$seen  = 0;
		$limit = null === self::$entry_limit ? self::MAX_ENTRIES : self::$entry_limit;
		foreach ( array_unique( $dirs ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			try {
				$files = new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
					static function ( $file ) {
						return ! ( $file->isDir() && in_array( $file->getFilename(), array( 'node_modules', 'vendor', '.git' ), true ) );
					}
				);
				$it    = new \RecursiveIteratorIterator( $files, \RecursiveIteratorIterator::SELF_FIRST );
				$it->setMaxDepth( self::MAX_DEPTH );
				foreach ( $it as $file ) {
					if ( ++$seen > $limit ) {
						return null;
					}
					if ( 'block.json' !== $file->getFilename() || ! $file->isFile() || $file->getSize() > 262144 ) {
						continue;
					}
					$json = json_decode( (string) file_get_contents( $file->getPathname() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local read-only file.
					if ( is_array( $json ) && ! empty( $json['name'] ) && is_string( $json['name'] ) ) {
						$names[ $json['name'] ] = true;
					}
				}
			} catch ( \Exception $e ) {
				return null;
			}
		}
		$namespaces = $slugs;
		foreach ( array_keys( $names ) as $name ) {
			$namespaces[ strtok( $name, '/' ) ] = true;
		}
		return array(
			'names'      => $names,
			'namespaces' => $namespaces,
		);
	}

	/**
	 * Whether a block may be provided, in PHP or only in the editor's JavaScript. Core blocks, and blocks whose
	 * namespace a registered block, a block.json or an active plugin folder shares, may be: Strata only
	 * reports a block nothing on the site could provide.
	 *
	 * @param string                                                                   $name  Block name.
	 * @param array{names:array<string,bool>,namespaces:array<string,bool>}|null $known Known blocks.
	 */
	private static function may_be_provided( string $name, ?array $known ): bool {
		if ( null === $known || isset( $known['names'][ $name ] ) || false === strpos( $name, '/' ) ) {
			return true;
		}
		$ns = (string) strtok( $name, '/' );
		return 'core' === $ns || isset( $known['namespaces'][ $ns ] );
	}

	/**
	 * Parsed blocks to Nodes; freeform chunks without a name are skipped.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks.
	 * @param string                         $path   Id prefix.
	 * @return Node[]
	 */
	private function nodes( array $blocks, string $path ): array {
		$out = array();
		foreach ( $blocks as $i => $b ) {
			if ( empty( $b['blockName'] ) ) {
				continue;
			}
			$id    = $path . '.' . $i;
			$out[] = new Node( $id, 'block', (string) $b['blockName'], is_array( $b['attrs'] ?? null ) ? $b['attrs'] : array(), $this->nodes( (array) ( $b['innerBlocks'] ?? array() ), $id ) );
		}
		return $out;
	}

	/**
	 * Finds or creates an asset.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset       $asset Asset.
	 */
	private function ensure( ScanContext $ctx, Asset $asset ): int {
		$k = $ctx->scan_id() . '|' . $asset->kind . '|' . $asset->key;
		if ( ! isset( $this->ids[ $k ] ) ) {
			if ( count( $this->ids ) > 5000 ) {
				$this->ids = array(); // Bounded memo: long CLI runs must not grow without limit.
			}
			$this->ids[ $k ] = $ctx->assets()->find_or_add( $ctx->scan_id(), $asset );
		}
		return $this->ids[ $k ];
	}
}
