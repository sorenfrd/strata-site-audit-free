<?php
/**
 * Move a template to the trash.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\Fixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;
use Strata\Scanners\BuilderInventoryScanner;

/**
 * Trashes unused templates, popups and reusable blocks. Nothing is deleted permanently.
 */
class TrashTemplateFixer implements Fixer {
	/** Post meta that names the page template of a post. */
	const PAGE_TEMPLATE = '_wp_page_template';

	/** @var ScanRepository|null */
	private $scans;
	/** @var AssetRepository|null */
	private $assets;

	/**
	 * @param ScanRepository|null  $scans  Scans, for the current view.
	 * @param AssetRepository|null $assets Assets, for the documents the builder scan could not read.
	 */
	public function __construct( ?ScanRepository $scans = null, ?AssetRepository $assets = null ) {
		$this->scans  = $scans;
		$this->assets = $assets;
	}

	/** Type. */
	public function type(): string {
		return 'trash-template';
	}

	/**
	 * Post id from evidence.
	 *
	 * @param Finding $f Finding.
	 */
	private function post_id( Finding $f ): int {
		return (int) ( $f->evidence['template_id'] ?? 0 );
	}

	/**
	 * Days the site keeps trashed posts: EMPTY_TRASH_DAYS as WordPress reads it. The `strata_trash_days`
	 * filter is for media only (it lets a site stop Strata trashing files) and does not apply here.
	 */
	protected static function trash_days(): int {
		return defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
	}

	/**
	 * Refuses while the site's trash is off (EMPTY_TRASH_DAYS at 0), since WordPress would then delete the
	 * post for good, and while the builder scan of the current view left a page unread, since that page may
	 * use this template (whichever scan the finding came from). A synced pattern is not held back by an unread
	 * page: the unread pages are Elementor documents, and the scan reports patterns beside them too
	 * (BuilderInventoryScanner::draft_only()).
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		if ( static::trash_days() <= 0 ) {
			return __( 'This site\'s trash is turned off, so moving this to the trash would delete it for good. Strata does not delete anything permanently.', 'strata-site-audit' );
		}
		// Only for the finding that says the pattern is unused: the Assets screen lists the places of a pattern
		// that is used and asks before it trashes one on purpose.
		$placed = 'unused-reusable-block' === $f->rule ? self::pattern_place( $this->post_id( $f ) ) : null;
		if ( null !== $placed ) {
			return sprintf(
				/* translators: %s: title of the post or page that uses the pattern. */
				__( 'This pattern is used in "%s", so it was not moved to the trash. Run a new scan to update the list.', 'strata-site-audit' ),
				$placed
			);
		}
		if ( 'unused-reusable-block' !== $f->rule && $this->unread_pages() ) {
			return __( 'A page could not be read in the last scan, so Strata cannot tell whether this is used. Run a new scan, then try once more.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * The title of a post that places a synced pattern now, or null. Asked of the site as it is, in every post
	 * type and in block widgets: the scan reads the public post types, and a pattern can be placed after it.
	 *
	 * @param int $pattern Pattern post id.
	 */
	private static function pattern_place( int $pattern ): ?string {
		global $wpdb;
		if ( $pattern <= 0 ) {
			return null;
		}
		$needle = '"ref":' . $pattern;
		$used   = '/"ref"\s*:\s*' . $pattern . '(?!\d)/';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one bounded read before a trash, never cached: it asks about now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE ID <> %d AND post_type <> 'revision' AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND post_content LIKE %s LIMIT 50",
				$pattern,
				'%' . $wpdb->esc_like( $needle ) . '%'
			)
		);
		foreach ( (array) $rows as $row ) {
			if ( 1 === preg_match( $used, (string) $row->post_content ) ) {
				return '' !== (string) $row->post_title ? (string) $row->post_title : '#' . (int) $row->ID;
			}
		}
		foreach ( (array) get_option( 'widget_block', array() ) as $widget ) {
			if ( is_array( $widget ) && 1 === preg_match( $used, (string) ( $widget['content'] ?? '' ) ) ) {
				return __( 'Widgets', 'strata-site-audit' );
			}
		}
		return null;
	}

	/**
	 * Whether the last builder scan left a page unread.
	 */
	private function unread_pages(): bool {
		return null !== $this->scans && null !== $this->assets && BuilderInventoryScanner::unread_in_view( $this->scans, $this->assets ) > 0;
	}

	/**
	 * Only while the post exists outside the trash.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$status = get_post_status( $this->post_id( $f ) );
		return false !== $status && 'trash' !== $status;
	}

	/**
	 * Snapshot: the status, and the page template the post names (and whether it names one). WordPress sets
	 * that meta to `default` when it trashes a post whose page template the theme no longer has
	 * (wp_trash_post() saves through wp_insert_post(), which does it), so undo() has to write it back.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$id = $this->post_id( $f );
		return array(
			'post_id'           => $id,
			'status'            => (string) get_post_status( $id ),
			'had_page_template' => metadata_exists( 'post', $id, self::PAGE_TEMPLATE ),
			'page_template'     => (string) get_post_meta( $id, self::PAGE_TEMPLATE, true ),
		);
	}

	/**
	 * Trashes.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$id   = $this->post_id( $f );
		$post = wp_trash_post( $id );
		if ( ! $post ) {
			return new FixResult( false, self::refused( $id, 'pre_trash_post', __( 'moved to the trash', 'strata-site-audit' ) ) );
		}
		// What the trash left as the page template: undo() writes the old one back only over this value.
		return new FixResult(
			true,
			__( 'Moved to the trash.', 'strata-site-audit' ) . ' ' . TrashMediaFixer::undo_note( static::trash_days() ),
			array( 'page_template_left' => (string) get_post_meta( $id, self::PAGE_TEMPLATE, true ) )
		);
	}

	/**
	 * Restores with the original status, then the page template the post named before the trash.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$id = (int) $snapshot['post_id'];
		if ( false === get_post_status( $id ) ) {
			return new FixResult( false, __( 'The item no longer exists, so it cannot be restored.', 'strata-site-audit' ) );
		}
		// Read before the untrash: WordPress resets a template the theme does not have when it restores the post
		// too, and that reset is not a change someone made.
		$left      = (string) ( $snapshot['page_template_left'] ?? 'default' );
		$untouched = (string) get_post_meta( $id, self::PAGE_TEMPLATE, true ) === $left;
		if ( 'trash' === get_post_status( $id ) && ! wp_untrash_post( $id ) ) {
			return new FixResult( false, self::refused( $id, 'pre_untrash_post', __( 'taken out of the trash', 'strata-site-audit' ) ) );
		}
		$status = (string) $snapshot['status'];
		if ( get_post_status( $id ) !== $status && is_wp_error(
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $status,
				),
				true
			)
		) ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: a post status such as publish. */
					__( 'It is out of the trash, but WordPress did not set its status back to %s. Set it by hand in the editor.', 'strata-site-audit' ),
					$status
				)
			);
		}
		if ( ! $this->restore_page_template( $id, $snapshot, $untouched ) ) {
			return new FixResult( true, __( 'Restored from the trash. Its page template was changed after the fix, so that was left as it is.', 'strata-site-audit' ) );
		}
		return new FixResult( true, __( 'Restored from the trash.', 'strata-site-audit' ) );
	}

	/**
	 * Writes the page template the post named before the trash back, while nobody changed it since: the meta
	 * held what the trash left there when Undo began (`default`, for a template the theme did not have then), or
	 * holds it now. A value someone set since is left alone. A snapshot from before the template was recorded
	 * changes nothing. The value goes back as it was before the fix, whether or not the theme has the template
	 * today: that is the state Undo restores, and WordPress shows the default template for it as it did then.
	 *
	 * @param int                 $id        Post id.
	 * @param array<string,mixed> $snapshot  Snapshot.
	 * @param bool                $untouched Whether the meta held what the trash left when Undo began.
	 * @return bool False when the template was changed after the fix and left as it is.
	 */
	private function restore_page_template( int $id, array $snapshot, bool $untouched ): bool {
		if ( empty( $snapshot['had_page_template'] ) ) {
			return true;
		}
		$was = (string) ( $snapshot['page_template'] ?? '' );
		$now = (string) get_post_meta( $id, self::PAGE_TEMPLATE, true );
		if ( $now === $was ) {
			return true;
		}
		// An action whose fix was cut short has no record of what the trash left; core leaves `default`.
		if ( ! $untouched && (string) ( $snapshot['page_template_left'] ?? 'default' ) !== $now ) {
			return false;
		}
		update_post_meta( $id, self::PAGE_TEMPLATE, wp_slash( $was ) );
		return true;
	}

	/**
	 * Why WordPress did not move a post into or out of the trash.
	 *
	 * @param int    $id     Post id.
	 * @param string $filter The filter another plugin can stop it with.
	 * @param string $what   What was attempted, such as "moved to the trash".
	 */
	private static function refused( int $id, string $filter, string $what ): string {
		if ( false === get_post_status( $id ) ) {
			return __( 'It was deleted after the scan, so there is nothing to change.', 'strata-site-audit' );
		}
		if ( false !== has_filter( $filter ) ) {
			return sprintf(
				/* translators: 1: what was attempted, such as "moved to the trash", 2: a WordPress filter name. */
				__( 'It was not %1$s: another plugin on this site stopped it (through the %2$s filter).', 'strata-site-audit' ),
				$what,
				$filter
			);
		}
		return sprintf(
			/* translators: %s: what was attempted, such as "moved to the trash". */
			__( 'It was not %s: the database refused the change.', 'strata-site-audit' ),
			$what
		);
	}
}
