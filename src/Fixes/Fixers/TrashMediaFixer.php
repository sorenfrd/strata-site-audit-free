<?php
/**
 * Move one unused media file to the trash.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LiveMediaUse;
use Strata\Analysis\UnreadBuilders;
use Strata\Contracts\OfferableFixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;

/**
 * Trashes one attachment that the latest media scan found no use for. The file stays on disk and
 * WordPress keeps the attachment in its trash for EMPTY_TRASH_DAYS days; undo restores it until then.
 * Nothing is deleted permanently.
 */
class TrashMediaFixer implements OfferableFixer {
	/** Recorded uses looked up to name where a file is used; the uses after them are only counted. */
	const NAMED = 5;

	/** @var ScanRepository */
	private $scans;
	/** @var AssetRepository */
	private $assets;

	/**
	 * @param ScanRepository  $scans  Scans, for the current view.
	 * @param AssetRepository $assets Assets and their usages.
	 */
	public function __construct( ScanRepository $scans, AssetRepository $assets ) {
		$this->scans  = $scans;
		$this->assets = $assets;
	}

	/** Type. */
	public function type(): string {
		return 'trash-media';
	}

	/**
	 * Refuses when the trash is off, the file is not in the latest media scan, or the scan recorded a use.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		if ( self::trash_days() <= 0 ) {
			return self::trash_off_message();
		}
		$builders = UnreadBuilders::active();
		if ( array() !== $builders ) {
			return UnreadBuilders::message( $builders );
		}
		$id    = self::attachment( $f );
		$view  = $this->scans->view();
		$scan  = null === $view ? null : $view->scan_for( 'media' );
		$asset = null === $scan ? null : $this->assets->find( $scan, 'media', 'attachment:' . $id );
		if ( null === $asset ) {
			return __( 'This file is not in the latest media scan. Scan Media again, then try once more.', 'strata-site-audit' );
		}
		$usages = $this->assets->usages( (int) $asset->id );
		if ( array() !== $usages ) {
			return self::in_use_message( self::recorded_use( $usages ) );
		}
		$unread = \Strata\Scanners\MediaScanner::unread( $this->assets, (int) $scan );
		if ( array() !== $unread ) {
			return self::unread_message( $unread );
		}
		// The scan can be old: ask the site again, the theme's stylesheets included. What the check reads of them
		// and of the scan it keeps for the request, so naming the place below does not read either again.
		if ( ! LiveMediaUse::any( $id ) ) {
			return null;
		}
		$places = LiveMediaUse::places( $id );
		if ( array() === $places ) {
			// In use only because it cannot be judged: say that, not that a use was found.
			$held = LiveMediaUse::held( array( $id ) );
			if ( isset( $held[ $id ] ) ) {
				return $held[ $id ];
			}
		}
		return self::in_use_message( LiveMediaUse::describe( $places ) ) . ' ' . __( 'That use was added after the last scan.', 'strata-site-audit' );
	}

	/**
	 * Whether Strata moves files to the trash on this site at all: the WordPress trash is on and no page
	 * builder Strata cannot read is active. The admin offers the trash only then.
	 */
	public static function available(): bool {
		return self::trash_days() > 0 && array() === UnreadBuilders::active();
	}

	/**
	 * Why the trash is not offered when available() is false, for the admin to show in its place.
	 */
	public static function unavailable_message(): string {
		$builders = UnreadBuilders::active();
		return self::trash_days() > 0 && array() !== $builders ? UnreadBuilders::message( $builders ) : self::trash_off_message();
	}

	/**
	 * Why a file in use stays, naming where it is used so the person can go there.
	 *
	 * @param string $where Where it is used, as LiveMediaUse::describe() or recorded_use() puts it; '' when unknown.
	 */
	public static function in_use_message( string $where ): string {
		if ( '' === $where ) {
			return __( 'This file is in use, so it was not moved to the trash.', 'strata-site-audit' );
		}
		/* translators: %s: where the file is used, such as "About us (Elementor data)". */
		return sprintf( __( 'This file is in use on %s, so it was not moved to the trash.', 'strata-site-audit' ), $where );
	}

	/**
	 * Why a file stays while the last media scan left something unread. Delete permanently says the same.
	 *
	 * Posts, settings or styles that could not be read at all are no one thing to read "all of", so they get
	 * a sentence of their own, also when a stylesheet was left unread beside them: either is reason enough.
	 * Everything else has a name (a stylesheet, the code of a page) and is named.
	 *
	 * @param array<int|string,string> $unread What the scan could not read to the end, by what identifies it
	 *                                         (MediaScanner::unread()), not empty.
	 */
	public static function unread_message( array $unread ): string {
		if ( isset( $unread[ \Strata\Scanners\MediaScanner::CONTENT_KEY ] ) ) {
			return self::content_unread_message() . ' ' . __( 'Scan Media again, then try once more.', 'strata-site-audit' );
		}
		/* translators: %s: what could not be read: the name of a stylesheet, or the code of a page as in "the code in Home". */
		return sprintf( __( 'The last media scan could not read all of %s, so Strata cannot tell whether this file is in use. Scan Media again, then try once more.', 'strata-site-audit' ), implode( ', ', array_slice( array_values( $unread ), 0, 2 ) ) );
	}

	/**
	 * What to say about a file when the last media scan could not read part of the site content. The list of
	 * places checked (UseChecks) says the same.
	 */
	public static function content_unread_message(): string {
		return __( 'Strata could not read part of the site content in the last media scan, so it cannot tell whether this file is in use.', 'strata-site-audit' );
	}

	/**
	 * Where the scan recorded uses, as a phrase for a message: "About us (content), Home (content) and 198
	 * more places". Only the first NAMED uses are looked up (a post title is one read of that post); the rest
	 * are counted from the rows, so a file on thousands of posts costs no more than one on five. Delete
	 * permanently (MediaTrash) names recorded uses with it too.
	 *
	 * @param \Strata\Domain\Usage[] $usages Every usage the scan recorded for the file.
	 */
	public static function recorded_use( array $usages ): string {
		$named = array_slice( $usages, 0, self::NAMED );
		return LiveMediaUse::describe( self::recorded_places( $named ), 2, count( $usages ) - count( $named ) );
	}

	/**
	 * Where the scan recorded uses, as places for a message.
	 *
	 * @param \Strata\Domain\Usage[] $usages Usages, at most NAMED: each post usage reads its post.
	 * @return array<int, array{title:string, place:string}>
	 */
	private static function recorded_places( array $usages ): array {
		$out = array();
		foreach ( $usages as $u ) {
			$via = (array) ( $u->context['via'] ?? array() );
			if ( 'post' === $u->object_type ) {
				$out[] = array(
					'title' => LiveMediaUse::post_title( (int) $u->object_id ),
					'place' => implode( ', ', array_map( array( LiveMediaUse::class, 'place_label' ), $via ) ),
				);
			} elseif ( 'option' === $u->object_type ) {
				// Menus, widgets and term images carry their own title and place; the three settings only a name.
				$out[] = array(
					'title' => (string) ( $u->context['title'] ?? __( 'Site settings', 'strata-site-audit' ) ),
					'place' => (string) ( $u->context['place'] ?? LiveMediaUse::setting_label( (string) ( $u->context['name'] ?? '' ) ) ),
				);
			} else {
				$out[] = array(
					'title' => (string) ( $u->context['label'] ?? __( 'Custom CSS', 'strata-site-audit' ) ),
					'place' => LiveMediaUse::place_label( 'css' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Offered only while the trash is on, no page builder Strata cannot read is active (the finding says so
	 * then) and the file is in the media library, outside the trash. The checks
	 * that read content (is it in use) run when the fix is applied.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		return self::trash_days() > 0 && array() === UnreadBuilders::active() && $this->can_apply( $f, array() );
	}

	/**
	 * Only while the attachment exists outside the trash.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$id = self::attachment( $f );
		return 'attachment' === get_post_type( $id ) && 'trash' !== get_post_status( $id );
	}

	/**
	 * Snapshot.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$id = self::attachment( $f );
		return array(
			'attachment_id' => $id,
			'status'        => (string) get_post_status( $id ),
		);
	}

	/**
	 * Trashes.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$id = self::attachment( $f );
		if ( ! self::trash( $id ) ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				return new FixResult( false, __( 'The file no longer exists, so nothing was moved to the trash.', 'strata-site-audit' ) );
			}
			return new FixResult( false, __( 'WordPress did not move the file to the trash, so it was left where it is. Another plugin can stop files being trashed: try Trash in the Media Library to see its message.', 'strata-site-audit' ) );
		}
		return new FixResult( true, __( 'Moved to the trash.', 'strata-site-audit' ) . ' ' . self::undo_note() );
	}

	/**
	 * Restores the attachment. A file someone else already restored or deleted for good is not an error.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$state = self::restore( (int) ( $snapshot['attachment_id'] ?? 0 ), (string) ( $snapshot['status'] ?? 'inherit' ) );
		if ( 'restored' === $state ) {
			return new FixResult( true, __( 'Restored from the trash.', 'strata-site-audit' ) );
		}
		if ( 'present' === $state ) {
			return new FixResult( true, __( 'This file is already back in the media library, so there was nothing to restore.', 'strata-site-audit' ) );
		}
		if ( 'gone' === $state ) {
			return new FixResult( true, __( 'This file was deleted from the trash for good, so it cannot be restored.', 'strata-site-audit' ) );
		}
		return new FixResult( false, __( 'WordPress did not take the file out of the trash. Another plugin can stop this: restore it from the trash in the Media Library to see its message.', 'strata-site-audit' ) );
	}

	/**
	 * Days WordPress keeps trashed items. 0 means the trash is off and a delete is permanent.
	 */
	public static function trash_days(): int {
		$days = defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
		/**
		 * Filters how many days the site keeps trashed media. Return 0 to stop Strata trashing media,
		 * for example when a cleanup job deletes the trash sooner than WordPress does. The filter can only
		 * lower the days: it can never turn a site whose trash is off into one that trashes.
		 *
		 * @param int $days Days from EMPTY_TRASH_DAYS.
		 */
		return self::cap_days( $days, (int) apply_filters( 'strata_trash_days', $days ) );
	}

	/**
	 * The days to use: what the site really keeps, or less when a filter asks for less.
	 *
	 * @param int $constant Days from EMPTY_TRASH_DAYS.
	 * @param int $filtered Days after the filter.
	 */
	public static function cap_days( int $constant, int $filtered ): int {
		return max( 0, min( $constant, $filtered ) );
	}

	/**
	 * Why the trash actions are not available.
	 */
	public static function trash_off_message(): string {
		return __( 'This site\'s trash is turned off, so a file moved there would be deleted for good. Strata does not delete files permanently.', 'strata-site-audit' );
	}

	/**
	 * Says until when Undo works.
	 *
	 * @param int|null $days Days the trash keeps items; null for the media trash days.
	 */
	public static function undo_note( ?int $days = null ): string {
		$days = $days ?? self::trash_days();
		return sprintf(
			/* translators: %s: date. */
			__( 'Undo works until %s, when WordPress empties the trash.', 'strata-site-audit' ),
			date_i18n( (string) get_option( 'date_format' ), time() + $days * DAY_IN_SECONDS )
		);
	}

	/**
	 * Moves one attachment to the trash. The file stays on disk.
	 *
	 * @param int $id Attachment id.
	 */
	public static function trash( int $id ): bool {
		if ( 'attachment' !== get_post_type( $id ) || self::trash_days() <= 0 ) {
			return false;
		}
		wp_trash_post( $id );
		// Only the post's own status says it happened: a filter can answer true without trashing,
		// and a site whose trash is off would delete the file for good.
		return 'trash' === get_post_status( $id );
	}

	/**
	 * Brings one attachment back from the trash.
	 *
	 * @param int    $id     Attachment id.
	 * @param string $status Status it had before.
	 * @return string restored, present (not in the trash any more), gone (deleted) or failed.
	 */
	public static function restore( int $id, string $status ): string {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return 'gone';
		}
		if ( 'trash' !== get_post_status( $id ) ) {
			return 'present';
		}
		if ( ! wp_untrash_post( $id ) ) {
			return 'failed';
		}
		if ( get_post_status( $id ) !== $status ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => '' === $status ? 'inherit' : $status,
				)
			);
		}
		return 'restored';
	}

	/**
	 * Attachment id from evidence.
	 *
	 * @param Finding $f Finding.
	 */
	private static function attachment( Finding $f ): int {
		return (int) ( $f->evidence['attachment_id'] ?? 0 );
	}
}
