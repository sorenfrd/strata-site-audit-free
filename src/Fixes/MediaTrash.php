<?php
/**
 * The media in the WordPress trash, and deleting it for good.
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LiveMediaUse;
use Strata\Fixes\Fixers\TrashMediaFixer;
use Strata\Repository\ActionRepository;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;
use Strata\Scanners\MediaScanner;

/**
 * Assets > Trash. WordPress hides the media trash by default (MEDIA_TRASH is off), so files moved there by
 * Strata or anything else wait out EMPTY_TRASH_DAYS with no way to empty it. This lists them and deletes the
 * ones a person picks, which is the one permanent delete in Strata: only attachments already in the trash,
 * only after a fresh use check, never with undo, and each request logged to Activity.
 */
class MediaTrash {
	/** Activity type of a permanent delete. It has no undo. */
	const TYPE = 'empty-trash';

	/** Files per delete request, as for bulk fixes: each delete removes every size from disk. */
	const PER_REQUEST = 10;

	/** @var ActionRepository */
	private $actions;
	/** @var ScanRepository */
	private $scans;
	/** @var AssetRepository */
	private $assets;

	/**
	 * @param ActionRepository $actions Action log.
	 * @param ScanRepository   $scans   Scans, for the current view.
	 * @param AssetRepository  $assets  Assets and their usages.
	 */
	public function __construct( ActionRepository $actions, ScanRepository $scans, AssetRepository $assets ) {
		$this->actions = $actions;
		$this->scans   = $scans;
		$this->assets  = $assets;
	}

	/**
	 * One page of trashed attachments, the most recently trashed first.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Per page.
	 * @return array{items: array<int,array<string,mixed>>, total: int}
	 */
	public function page( int $page, int $per_page ): array {
		$q     = new \WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'trash',
				'posts_per_page'         => $per_page,
				'paged'                  => max( 1, $page ),
				// When WordPress trashed it; a file trashed some other way has no time and comes last.
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only trashed attachments are joined.
					'relation' => 'OR',
					'trashed'  => array(
						'key'  => '_wp_trash_meta_time',
						'type' => 'NUMERIC',
					),
					array(
						'key'     => '_wp_trash_meta_time',
						'compare' => 'NOT EXISTS',
					),
				),
				'orderby'                => array(
					'trashed' => 'DESC',
					'ID'      => 'DESC',
				),
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
			)
		);
		$items = array();
		foreach ( $q->posts as $p ) {
			if ( $p instanceof \WP_Post ) {
				$items[] = self::row( $p );
			}
		}
		return array(
			'items' => $items,
			'total' => (int) $q->found_posts,
		);
	}

	/**
	 * Every trashed attachment id, for Empty trash: the confirm step counts them, and only they are deleted,
	 * never a file trashed after the question was asked.
	 *
	 * @return int[]
	 */
	public function ids(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed read (type_status_date); no cache fits a list that changes on every delete.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s ORDER BY ID", 'attachment', 'trash' ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Deletes trashed attachments for good, files and every size included. Anything not an attachment in the
	 * trash is skipped, anything the last media scan recorded a use of or could not rule out is kept (see
	 * kept_by_scan()), anything in use right now (the trash can hold a file a page or a theme stylesheet still
	 * shows) is kept, a file the scan never saw is kept while not every theme stylesheet could be read
	 * (LiveMediaUse::held()), and nothing is deleted the current user may not delete. One Activity row for the
	 * files deleted.
	 *
	 * @param int[] $ids Attachment ids, at most PER_REQUEST.
	 * @return array{deleted: int[], in_use: int[], skipped: int[], failed: int[], action_id: int|null, message: string, reasons: array<int, array{id:int, name:string, message:string}>}
	 *         Reasons name each file kept or not deleted, and why.
	 */
	public function delete( array $ids ): array {
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out     = array(
			'deleted'   => array(),
			'in_use'    => array(),
			'skipped'   => array(),
			'failed'    => array(),
			'action_id' => null,
			'message'   => '',
			'reasons'   => array(),
		);
		$trashed = array();
		foreach ( $ids as $id ) {
			if ( 'attachment' === get_post_type( $id ) && 'trash' === get_post_status( $id ) && current_user_can( 'delete_post', $id ) ) {
				$trashed[] = $id;
			} else {
				$out['skipped'][] = $id;
			}
		}
		// Nothing read earlier in this process counts: the stylesheets and the scan's marker are read again.
		LiveMediaUse::forget();
		// What the last media scan says first: it read more than the live check below does (every code source's
		// CSS, and the theme's stylesheets with larger bounds).
		$why = $this->kept_by_scan( $trashed );
		// One live check for every file left: where each is used, so a kept file says where without a second search.
		$rest = array_values( array_diff( $trashed, array_keys( $why ) ) );
		foreach ( LiveMediaUse::places_many( $rest ) as $id => $places ) {
			if ( array() !== $places ) {
				$why[ $id ] = self::kept_message( LiveMediaUse::describe( $places ) );
			}
		}
		// A file nothing is known to use, which the scan never saw, while not every theme stylesheet could be read.
		$why += LiveMediaUse::held( array_values( array_diff( $rest, array_keys( $why ) ) ) );
		$used = array();
		foreach ( $trashed as $id ) {
			if ( isset( $why[ $id ] ) ) {
				$used[]           = $id;
				$out['reasons'][] = array(
					'id'      => $id,
					'name'    => self::name( $id ),
					'message' => $why[ $id ],
				);
			}
		}
		$out['in_use'] = $used;
		$names         = array();
		foreach ( array_diff( $trashed, $used ) as $id ) {
			$name = self::name( $id );
			wp_delete_attachment( $id, true );
			// Only a missing post says it happened: a filter can stop the delete and still answer the post.
			if ( null === get_post( $id ) ) {
				$out['deleted'][] = $id;
				$names[]          = $name;
			} else {
				$out['failed'][]  = $id;
				$out['reasons'][] = array(
					'id'      => $id,
					'name'    => $name,
					'message' => __( 'WordPress did not delete it. Another plugin can stop deletes: try Delete permanently in the Media Library to see its message.', 'strata-site-audit' ),
				);
			}
		}
		$out['message'] = self::message( $out );
		if ( array() !== $out['deleted'] ) {
			$out['action_id'] = $this->actions->log(
				get_current_user_id(),
				self::TYPE,
				self::target( $names ),
				array(
					'ids'   => $out['deleted'],
					'files' => $names,
				),
				$out['message'],
				null
			);
		}
		return $out;
	}

	/**
	 * The files the media scan the current view reads says to keep, with why: a file the scan recorded a use
	 * of (CSS in a snippet or a builder is known only this way), and, when the scan could not read
	 * everything, every other file, because Strata cannot tell. The same checks as Move to trash
	 * (TrashMediaFixer::refusal()). A file the scan never saw is not judged here, and with no media scan none
	 * is: the live check decides, and LiveMediaUse::held() when it could not read every theme stylesheet. Two
	 * reads for every file together, and one more for what was not read.
	 *
	 * @param int[] $ids Trashed attachment ids.
	 * @return array<int,string> Why each kept file is kept, by attachment id.
	 */
	private function kept_by_scan( array $ids ): array {
		$view = $this->scans->view();
		$scan = null === $view ? null : $view->scan_for( 'media' );
		if ( null === $scan || array() === $ids ) {
			return array();
		}
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ 'attachment:' . $id ] = $id;
		}
		$found  = $this->assets->find_ids( $scan, 'media', array_keys( $keys ) );
		$usages = $this->assets->usages_of( array_values( $found ) );
		$why    = array();
		foreach ( $found as $key => $asset ) {
			if ( isset( $usages[ $asset ] ) ) {
				// The use is as old as the scan: say so, and what clears it.
				$why[ $keys[ $key ] ] = self::kept_message( TrashMediaFixer::recorded_use( $usages[ $asset ] ) ) . ' ' . __( 'The last media scan found it there. Scan Media again if that has changed.', 'strata-site-audit' );
			}
		}
		if ( count( $why ) < count( $ids ) ) {
			$unread = MediaScanner::unread( $this->assets, $scan );
			if ( array() !== $unread ) {
				$why += array_fill_keys( $ids, TrashMediaFixer::unread_message( $unread ) );
			}
		}
		return $why;
	}

	/**
	 * Why a file in use is kept, naming where it is used.
	 *
	 * @param string $where Where it is used, as LiveMediaUse::describe() or TrashMediaFixer::recorded_use() puts it.
	 */
	private static function kept_message( string $where ): string {
		/* translators: %s: where the file is used, such as "About us (Elementor data)". */
		return sprintf( __( 'Kept: it is in use on %s.', 'strata-site-audit' ), $where );
	}

	/**
	 * The Activity target: the file names, cut at a whole name to fit the 255 characters the log keeps.
	 *
	 * @param string[] $names File names.
	 */
	public static function target( array $names ): string {
		$all = implode( ', ', $names );
		if ( mb_strlen( $all ) <= 255 ) {
			return $all;
		}
		$shown = array();
		$total = count( $names );
		foreach ( $names as $name ) {
			$left = $total - count( $shown ) - 1;
			if ( mb_strlen( implode( ', ', array_merge( $shown, array( $name ) ) ) . ', ' . self::more( $left ) ) > 255 ) {
				break;
			}
			$shown[] = $name;
		}
		return implode( ', ', array_merge( $shown, array( self::more( $total - count( $shown ) ) ) ) );
	}

	/**
	 * "and 3 more".
	 *
	 * @param int $n Files not named.
	 */
	private static function more( int $n ): string {
		/* translators: %d: number of files not named. */
		return sprintf( _n( 'and %d more', 'and %d more', $n, 'strata-site-audit' ), $n );
	}

	/**
	 * What undo answers for a permanent delete.
	 */
	public static function no_undo_message(): string {
		return __( 'These files were deleted permanently, so they cannot be restored.', 'strata-site-audit' );
	}

	/**
	 * The result in a sentence or two.
	 *
	 * @param array{deleted: int[], in_use: int[], skipped: int[], failed: int[]} $r Result.
	 */
	private static function message( array $r ): string {
		$parts = array();
		$n     = count( $r['deleted'] );
		/* translators: %d: number of files. */
		$parts[] = sprintf( _n( '%d file deleted permanently.', '%d files deleted permanently.', $n, 'strata-site-audit' ), $n );
		$n       = count( $r['in_use'] );
		if ( $n ) {
			/* translators: %d: number of files. */
			$parts[] = sprintf( _n( '%d kept because something uses it.', '%d kept because something uses them.', $n, 'strata-site-audit' ), $n );
		}
		$n = count( $r['skipped'] );
		if ( $n ) {
			/* translators: %d: number of files. */
			$parts[] = sprintf( _n( '%d was no longer in the trash.', '%d were no longer in the trash.', $n, 'strata-site-audit' ), $n );
		}
		$n = count( $r['failed'] );
		if ( $n ) {
			/* translators: %d: number of files. */
			$parts[] = sprintf( _n( '%d could not be deleted.', '%d could not be deleted.', $n, 'strata-site-audit' ), $n );
		}
		return implode( ' ', $parts );
	}

	/**
	 * A trashed file as the media grid shows it.
	 *
	 * @param \WP_Post $p Attachment.
	 * @return array<string,mixed>
	 */
	private static function row( \WP_Post $p ): array {
		$id    = (int) $p->ID;
		$meta  = wp_get_attachment_metadata( $id );
		$meta  = is_array( $meta ) ? $meta : array();
		$file  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path  = (string) get_attached_file( $id );
		$size  = (int) ( $meta['filesize'] ?? 0 );
		$thumb = wp_get_attachment_image_url( $id, 'thumbnail' );
		$when  = (int) get_post_meta( $id, '_wp_trash_meta_time', true );
		if ( 0 === $size && '' !== $path && file_exists( $path ) ) {
			$size = (int) filesize( $path );
		}
		return array(
			'id'         => $id,
			'label'      => $p->post_title,
			'mime'       => $p->post_mime_type,
			'thumb_url'  => $thumb ? $thumb : '',
			'full_url'   => (string) wp_get_attachment_url( $id ),
			'filesize'   => $size,
			'missing'    => '' === $path || ! file_exists( $path ),
			'trashed_at' => $when > 0 ? gmdate( 'Y-m-d H:i:s', $when ) : (string) $p->post_modified_gmt,
			'meta'       => array(
				'file'   => $file,
				'width'  => (int) ( $meta['width'] ?? 0 ),
				'height' => (int) ( $meta['height'] ?? 0 ),
			),
		);
	}

	/**
	 * The file name, for the Activity entry.
	 *
	 * @param int $id Attachment id.
	 */
	private static function name( int $id ): string {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		return '' !== $file ? wp_basename( $file ) : get_the_title( $id );
	}
}
