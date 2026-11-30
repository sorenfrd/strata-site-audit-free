<?php
/**
 * Shapes media assets for the Assets screen: scan data plus live attachment fields.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\Confidence;
use Strata\Analysis\MediaIndex;
use Strata\Domain\Asset;
use Strata\Fixes\Fixers\TrashMediaFixer;
use Strata\Repository\AssetRepository;
use Strata\Repository\FindingRepository;

/**
 * Lists a scan's media with a filter, a search and a page, and builds each row.
 */
final class MediaRows {
	const FILTERS = array( 'all', 'unused', 'duplicates', 'oversized', 'no_alt' );

	/** Finding rules whose ids a row carries. */
	const RULES = array( 'unused-media', 'oversized-image', 'missing-alt' );

	/** @var AssetRepository */
	private $assets;
	/** @var FindingRepository */
	private $findings;

	/**
	 * @param AssetRepository   $assets   Assets.
	 * @param FindingRepository $findings Findings.
	 */
	public function __construct( AssetRepository $assets, FindingRepository $findings ) {
		$this->assets   = $assets;
		$this->findings = $findings;
	}

	/**
	 * One page of media rows, or of duplicate groups when the filter is "duplicates".
	 *
	 * @param int    $scan   Media scan.
	 * @param string $filter One of FILTERS.
	 * @param string $search File name or title text.
	 * @param int    $page   Page.
	 * @param int    $per    Per page.
	 * @return array{items: array<int,mixed>, total: int, groups: bool}
	 */
	public function page( int $scan, string $filter, string $search, int $page, int $per ): array {
		$index   = MediaIndex::for_scan( $this->assets, $scan );
		$entries = $this->matching( $index, $filter, $search );
		$offset  = max( 0, ( $page - 1 ) * $per );
		if ( 'duplicates' === $filter ) {
			return $this->group_page( $scan, $index, $entries, $offset, $per );
		}
		$slice = array_slice( array_keys( $entries ), $offset, $per );
		return array(
			'items'  => $this->rows( $scan, $index, $slice ),
			'total'  => count( $entries ),
			'groups' => false,
		);
	}

	/**
	 * Every file of the Unused filter the list lets a person pick, in the list's order, up to a limit: not in
	 * the trash, not missing, with an open unused-media finding. Only "unused" is served; any other filter
	 * answers nothing. While the trash is not available nothing can be picked, so `ids` is empty and `total`
	 * still counts the files, for the admin to say why.
	 *
	 * @param int    $scan   Media scan.
	 * @param string $filter Filter; only "unused" answers.
	 * @param string $search File name or title text.
	 * @param int    $limit  Most ids.
	 * @return array{ids: array<int, array{id:int, finding_id:int, confidence:string, attachment_id:int}>, total:int}
	 */
	public function ids( int $scan, string $filter, string $search, int $limit ): array {
		if ( 'unused' !== $filter ) {
			return array(
				'ids'   => array(),
				'total' => 0,
			);
		}
		// The index's own filter, then one live read of the posts table for the trash and the missing alike.
		$entries = $this->in_library_outside_trash( $this->scan_matching( MediaIndex::for_scan( $this->assets, $scan ), $filter, $search ) );
		$picked  = array();
		foreach ( array_chunk( array_keys( $entries ), 1000 ) as $chunk ) {
			$picked += $this->findings->open_ids_for_assets( $scan, $chunk, 'unused-media' );
		}
		// Every match is counted; only the rows returned are read further, so the cost stays with the cap.
		$ids = array();
		if ( TrashMediaFixer::available() ) {
			foreach ( $entries as $id => $e ) {
				if ( count( $ids ) >= $limit ) {
					break;
				}
				if ( isset( $picked[ $id ] ) ) {
					$ids[] = array(
						'id'            => (int) $id,
						'finding_id'    => $picked[ $id ],
						'confidence'    => '',
						'attachment_id' => (int) $e['att'],
					);
				}
			}
			$levels = $this->findings->confidence_of( array_column( $ids, 'finding_id' ) );
			foreach ( $ids as $i => $row ) {
				$ids[ $i ]['confidence'] = $levels[ $row['finding_id'] ] ?? Confidence::from( 'unused-media', array() );
			}
		}
		return array(
			'ids'   => $ids,
			'total' => count( array_intersect_key( $entries, $picked ) ),
		);
	}

	/**
	 * How many files each filter lists, read with the same rules as the lists (live alt text, files in the
	 * trash left out of Unused); duplicates count groups, as their list does.
	 *
	 * @param int $scan Media scan.
	 * @return array<string,int> By filter.
	 */
	public function counts( int $scan ): array {
		// The summary, not the whole index: totals fixed by the scan, plus the two filters the site can change,
		// checked live in SQL exactly as their lists are.
		$sum  = MediaIndex::summary_for_scan( $this->assets, $scan );
		$wrap = static function ( array $atts ): array {
			$out = array();
			foreach ( $atts as $id => $att ) {
				$out[ $id ] = array( 'att' => $att );
			}
			return $out;
		};
		return array(
			'all'        => (int) $sum['all'],
			'unused'     => count( $this->outside_trash( $wrap( $sum['unused'] ) ) ),
			'duplicates' => (int) $sum['duplicates'],
			'oversized'  => (int) $sum['oversized'],
			'no_alt'     => count( $this->still_without_alt( $wrap( $sum['no_alt'] ) ) ),
		);
	}

	/**
	 * Entries that pass the filter and the search, in label order.
	 *
	 * @param MediaIndex $index  Index.
	 * @param string     $filter Filter.
	 * @param string     $search Search text.
	 * @return array<int, array<string,mixed>> By asset id.
	 */
	private function matching( MediaIndex $index, string $filter, string $search ): array {
		$out = $this->scan_matching( $index, $filter, $search );
		if ( 'no_alt' === $filter ) {
			$out = $this->still_without_alt( $out );
		}
		if ( 'unused' === $filter ) {
			$out = $this->outside_trash( $out );
		}
		return $out;
	}

	/**
	 * Entries that pass the filter and the search as the scan saw them, in label order: nothing is read live.
	 *
	 * @param MediaIndex $index  Index.
	 * @param string     $filter Filter.
	 * @param string     $search Search text.
	 * @return array<int, array<string,mixed>> By asset id.
	 */
	private function scan_matching( MediaIndex $index, string $filter, string $search ): array {
		$out = array();
		foreach ( $index->entries() as $id => $e ) {
			if ( '' !== $search && false === stripos( $e['label'], $search ) && false === stripos( $e['file'], $search ) ) {
				continue;
			}
			if ( 'unused' === $filter && ! MediaIndex::is_unused( $e ) ) {
				continue;
			}
			if ( 'oversized' === $filter && ! $e['oversized'] ) {
				continue;
			}
			if ( 'duplicates' === $filter && '' === $e['group'] ) {
				continue;
			}
			if ( 'no_alt' === $filter && ! $e['needs_alt'] ) {
				continue;
			}
			$out[ $id ] = $e;
		}
		return $out;
	}

	/**
	 * Drops files that are in the trash now: moving one there fixed its unused-media finding, so the Unused
	 * filter and its count agree with the findings.
	 *
	 * @param array<int, array<string,mixed>> $entries Entries by asset id.
	 * @return array<int, array<string,mixed>>
	 */
	private function outside_trash( array $entries ): array {
		global $wpdb;
		$trashed = array();
		foreach ( array_chunk( array_map( 'intval', array_column( $entries, 'att' ) ), 1000 ) as $atts ) {
			$in = implode( ',', array_fill( 0, count( $atts ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'trash' AND ID IN ($in)", ...$atts ) ) as $id ) {
				$trashed[ (int) $id ] = true;
			}
		}
		return array_filter(
			$entries,
			static function ( $e ) use ( $trashed ) {
				return ! isset( $trashed[ (int) $e['att'] ] );
			}
		);
	}

	/**
	 * Drops files whose attachment is gone (a row reads `missing`) or in the trash now, in one read of each
	 * attachment's status per thousand files.
	 *
	 * @param array<int, array<string,mixed>> $entries Entries by asset id.
	 * @return array<int, array<string,mixed>>
	 */
	private function in_library_outside_trash( array $entries ): array {
		global $wpdb;
		$keep = array();
		foreach ( array_chunk( array_map( 'intval', array_column( $entries, 'att' ) ), 1000 ) as $atts ) {
			$in = implode( ',', array_fill( 0, count( $atts ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ($in)", ...$atts ), ARRAY_A ) as $row ) {
				if ( 'trash' !== $row['post_status'] ) {
					$keep[ (int) $row['ID'] ] = true;
				}
			}
		}
		return array_filter(
			$entries,
			static function ( $e ) use ( $keep ) {
				return isset( $keep[ (int) $e['att'] ] );
			}
		);
	}

	/**
	 * Drops files that have alt text now or are gone, since alt text is edited after the scan.
	 *
	 * @param array<int, array<string,mixed>> $entries Entries by asset id.
	 * @return array<int, array<string,mixed>>
	 */
	private function still_without_alt( array $entries ): array {
		global $wpdb;
		$keep = array();
		foreach ( array_chunk( $entries, 1000, true ) as $chunk ) {
			$atts = array_map( 'intval', array_column( $chunk, 'att' ) );
			$in   = implode( ',', array_fill( 0, count( $atts ), '%d' ) );
			// One read for existence and alt text together, leaving WordPress's post caches alone.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, m.meta_value AS alt FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.ID IN ($in)", ...$atts ), ARRAY_A );
			$blank = array();
			foreach ( $rows as $row ) {
				if ( '' === trim( (string) $row['alt'] ) ) {
					$blank[ (int) $row['id'] ] = true;
				}
			}
			foreach ( $chunk as $id => $e ) {
				if ( isset( $blank[ (int) $e['att'] ] ) ) {
					$keep[ $id ] = $e;
				}
			}
		}
		return $keep;
	}

	/**
	 * Groups of identical files that have a matching member, each with its copies.
	 *
	 * @param int                             $scan    Scan.
	 * @param MediaIndex                      $index   Index.
	 * @param array<int, array<string,mixed>> $matching Matching entries by asset id.
	 * @param int                             $offset  Offset.
	 * @param int                             $per     Per page.
	 * @return array{items: array<int,mixed>, total: int, groups: bool}
	 */
	private function group_page( int $scan, MediaIndex $index, array $matching, int $offset, int $per ): array {
		$keys = array();
		foreach ( $matching as $e ) {
			$keys[ $e['group'] ] = true;
		}
		$groups = array();
		foreach ( $index->groups() as $key => $g ) {
			if ( isset( $keys[ $key ] ) ) {
				$groups[ $key ] = $g;
			}
		}
		$entries = $index->entries();
		uasort(
			$groups,
			static function ( $a, $b ) use ( $entries ) {
				$by_label = strcasecmp( $entries[ $a['asset_ids'][0] ]['label'], $entries[ $b['asset_ids'][0] ]['label'] );
				return 0 !== $by_label ? $by_label : $a['keep'] <=> $b['keep'];
			}
		);
		$total = count( $groups );
		$slice = array_slice( $groups, $offset, $per, true );
		$ids   = array();
		foreach ( $slice as $g ) {
			$ids = array_merge( $ids, $g['asset_ids'] );
		}
		$rows = array();
		foreach ( $this->rows( $scan, $index, $ids ) as $r ) {
			$rows[ (int) $r['id'] ] = $r;
		}
		$keeps = array();
		foreach ( $slice as $g ) {
			$keeps[] = $g['asset_ids'][0];
		}
		$fids = array();
		foreach ( $this->findings->open_for_assets( $scan, $keeps, array( 'duplicate-media' ) ) as $f ) {
			$fids[ (int) $f->asset_id ] = (int) $f->id;
		}
		$out = array();
		foreach ( $slice as $key => $g ) {
			$items = array();
			foreach ( $g['asset_ids'] as $asset_id ) {
				$row            = $rows[ $asset_id ];
				$row['is_keep'] = (int) $row['meta']['attachment_id'] === $g['keep'];
				$items[]        = $row;
			}
			$out[] = array(
				'hash'       => $g['hash'],
				'keep_id'    => $g['keep'],
				'finding_id' => $fids[ $g['asset_ids'][0] ] ?? 0,
				'items'      => $items,
			);
		}
		return array(
			'items'  => $out,
			'total'  => $total,
			'groups' => true,
		);
	}

	/**
	 * Rows for some assets, in the order given.
	 *
	 * @param int        $scan  Scan.
	 * @param MediaIndex $index Index.
	 * @param int[]      $ids   Asset ids.
	 * @return array<int, array<string,mixed>>
	 */
	private function rows( int $scan, MediaIndex $index, array $ids ): array {
		$assets  = $this->assets->get_many( $ids );
		$entries = $index->entries();
		_prime_post_caches( array_map( 'intval', array_column( array_column( $assets, 'meta' ), 'attachment_id' ) ), false, true );
		$finding_ids = $this->finding_ids( $scan, $ids );
		$days        = TrashMediaFixer::trash_days();
		$available   = TrashMediaFixer::available();
		$out         = array();
		foreach ( $assets as $asset ) {
			$e    = $entries[ (int) $asset->id ];
			$item = $asset->to_array() + array( 'usage_count' => $e['uses'] );
			$live = self::live( $asset );
			$flag = array();
			if ( MediaIndex::is_unused( $e ) ) {
				$flag[] = 'unused';
			}
			if ( '' !== $e['group'] ) {
				$flag[] = 'duplicate';
			}
			if ( $e['oversized'] ) {
				$flag[] = 'oversized';
			}
			if ( $e['needs_alt'] && ! $live['missing'] && '' === trim( $live['alt'] ) ) {
				$flag[] = 'no_alt';
			}
			$item['flags']           = $flag;
			$item['finding_ids']     = $finding_ids[ (int) $asset->id ] ?? array();
			$item['trash_available'] = $available;
			$item['trash_days']      = $days;
			if ( ! $available ) {
				$item['trash_off_message'] = TrashMediaFixer::unavailable_message();
			}
			$out[] = $item + $live;
		}
		return $out;
	}

	/**
	 * Open finding ids for some assets of the scan, by asset id and rule.
	 *
	 * @param int   $scan Scan.
	 * @param int[] $ids  Asset ids.
	 * @return array<int, array<string,int>>
	 */
	private function finding_ids( int $scan, array $ids ): array {
		$out = array();
		foreach ( $this->findings->open_for_assets( $scan, $ids, self::RULES ) as $f ) {
			$out[ (int) $f->asset_id ][ $f->rule ] = (int) $f->id;
		}
		return $out;
	}

	/**
	 * Whether the attachment is still in the library.
	 *
	 * @param int $id Attachment id.
	 */
	private static function exists( int $id ): bool {
		$post = get_post( $id );
		return $post instanceof \WP_Post && 'attachment' === $post->post_type;
	}

	/**
	 * Fields read from the attachment now, so a renamed or edited file shows correctly.
	 * A deleted attachment answers `missing` and empty values.
	 *
	 * @param Asset $asset Media asset from the scan.
	 * @return array{thumb_url:string, full_url:string, mime:string, filesize:int, uploaded:string, alt:string, missing:bool, trashed:bool}
	 */
	public static function live( Asset $asset ): array {
		$id = (int) ( $asset->meta['attachment_id'] ?? 0 );
		if ( ! self::exists( $id ) ) {
			return array(
				'thumb_url' => '',
				'full_url'  => '',
				'mime'      => (string) ( $asset->meta['mime'] ?? '' ),
				'filesize'  => 0,
				'uploaded'  => '',
				'alt'       => '',
				'missing'   => true,
				'trashed'   => false,
			);
		}
		$post  = get_post( $id );
		$meta  = wp_get_attachment_metadata( $id );
		$meta  = is_array( $meta ) ? $meta : array();
		$path  = (string) get_attached_file( $id );
		$size  = '' !== $path && is_file( $path ) ? (int) filesize( $path ) : (int) ( $meta['filesize'] ?? 0 );
		$thumb = '';
		if ( wp_attachment_is_image( $id ) || ! empty( $meta['sizes'] ) ) {
			$thumb = (string) wp_get_attachment_image_url( $id, 'medium' );
		}
		return array(
			'thumb_url' => $thumb,
			'full_url'  => (string) wp_get_attachment_url( $id ),
			'mime'      => $post instanceof \WP_Post ? (string) $post->post_mime_type : '',
			'filesize'  => $size,
			'uploaded'  => (string) get_post_time( 'c', true, $post ),
			'alt'       => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'missing'   => false,
			'trashed'   => $post instanceof \WP_Post && 'trash' === $post->post_status,
		);
	}
}
