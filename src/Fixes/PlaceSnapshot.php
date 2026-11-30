<?php
/**
 * How a fix stores the value of a place before it changes it.
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LinkPlaces;
use Strata\Domain\FixResult;

/**
 * Encodes, decodes and fingerprints the raw values a fix snapshots, so Undo can put them back exactly.
 */
final class PlaceSnapshot {
	/** Labels named in an undo message before "and N more". */
	const NAMED = 5;

	/**
	 * How snapshot values are stored: serialized, then base64, so bytes that are not UTF-8 survive the JSON
	 * action log exactly.
	 */
	const ENCODING = 'base64-serialize';

	/** Bytes of a database row kept for the rest of the action row: label, JSON and SQL around the copy. */
	const ROW_MARGIN = 65536;

	/** The copy grows by about this much on its way into the action row (JSON and SQL escaping). */
	const ESCAPE_FACTOR = 1.1;

	/** What put_back() did with a place: wrote the copy back. */
	const RESTORED = 'restored';

	/** What put_back() did with a place: nothing, it already holds its value from before the fix. */
	const BACK = 'back';

	/** What put_back() did with a place: nothing, it was edited after the fix. */
	const LEFT = 'left';

	/** What put_back() did with a place: tried, and the write did not go through. */
	const FAILED = 'failed';

	/**
	 * A raw value as the snapshot stores it, or null when it cannot be stored.
	 *
	 * @param string|null $value Raw value.
	 */
	public static function encode( ?string $value ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- exact bytes for the JSON action log.
		$out = base64_encode( serialize( $value ) );
		return '' === $out ? null : $out;
	}

	/**
	 * A snapshot value back as the raw value. Snapshots logged before the encoding hold the raw value itself.
	 *
	 * @param array<string,mixed> $place Snapshot place.
	 */
	public static function decode( array $place ): ?string {
		if ( ! isset( $place['before'] ) ) {
			return null; // No copy was kept for this place.
		}
		if ( self::ENCODING !== ( $place['encoding'] ?? null ) ) {
			return (string) $place['before'];
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the value encode() stored.
		$bytes = base64_decode( (string) $place['before'], true );
		if ( false === $bytes ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a serialized string, classes never instantiated.
		$value = unserialize( $bytes, array( 'allowed_classes' => false ) );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Most bytes of encoded values one Undo record keeps: the fixer's own cap, or less when the database could
	 * not store the action row that holds them (its largest packet, less ROW_MARGIN for the rest of the row,
	 * less the growth of the copy on its way in). A packet size that cannot be read leaves the cap.
	 *
	 * @param int      $cap    The fixer's cap, such as its SNAPSHOT_BYTES.
	 * @param int|null $packet Largest packet the database takes, when a test pinned it; null reads
	 *                         `@@max_allowed_packet`.
	 */
	public static function byte_limit( int $cap, ?int $packet = null ): int {
		global $wpdb;
		if ( null === $packet ) {
			$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
		}
		if ( $packet <= 0 ) {
			return $cap;
		}
		return max( 0, min( $cap, (int) floor( ( $packet - self::ROW_MARGIN ) / self::ESCAPE_FACTOR ) ) );
	}

	/**
	 * Fingerprint of a stored value, used to tell whether a place changed after the fix.
	 *
	 * @param string|null $value Raw value.
	 */
	public static function fingerprint( ?string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a hash input, never stored as data.
		return sha1( serialize( $value ) );
	}

	/**
	 * A short list of place labels.
	 *
	 * @param string[] $labels Labels.
	 */
	public static function names( array $labels ): string {
		$shown = implode( '; ', array_slice( $labels, 0, self::NAMED ) );
		$more  = count( $labels ) - self::NAMED;
		if ( $more > 0 ) {
			/* translators: 1: list of places, 2: number of places not listed. */
			$shown = sprintf( __( '%1$s and %2$d more', 'strata-site-audit' ), $shown, $more );
		}
		return $shown;
	}

	/**
	 * The result of a fix that a throw stopped at one place. It carries every place written so far, and this place
	 * too when the write went through before the throw (a save hook can throw after WordPress saved), judged by
	 * the rule of LinkPlaces::took(), so FixService keeps a partial Undo record that puts back exactly those places.
	 *
	 * @param array<string,mixed>      $place   Place the fix stopped at.
	 * @param int|string               $index   Its index in the snapshot places.
	 * @param string|null              $before  Value the place held before the fix reached it; null when unread.
	 * @param string|null              $value   Value the fix meant to write there; null when it had not got that far.
	 * @param string|null              $now     Value the place holds now; null when unread.
	 * @param array<int|string,string> $written Fingerprints of the places written so far, by index.
	 * @param \Throwable               $error   What stopped the fix.
	 * @param array<string,mixed>      $extra   Other snapshot keys the fixer's Undo needs.
	 */
	public static function stopped( array $place, $index, ?string $before, ?string $value, ?string $now, array $written, \Throwable $error, array $extra = array() ): FixResult {
		if ( null !== $value && LinkPlaces::took( $before, $value, $now ) ) {
			$written[ $index ] = self::fingerprint( $now );
		}
		return new FixResult(
			false,
			sprintf(
				/* translators: 1: a place, such as "Page: About", 2: the error. */
				__( 'Strata stopped at %1$s: %2$s', 'strata-site-audit' ),
				(string) ( $place['label'] ?? '' ),
				$error->getMessage()
			),
			array() === $written ? array() : $extra + array( 'written' => $written )
		);
	}

	/**
	 * Saves the list of places the running fix has written into its Undo record; FixService sets it for the time
	 * a fixer runs. Null while no fix runs. Called with null instead of a list it saves nothing and answers
	 * whether the record is still open (not undone, not gone).
	 *
	 * @var callable|null callable(array<int|string,string>|null):bool
	 */
	private static $recorder = null;

	/**
	 * Sets what saves the written places of the fix that is about to run, and hands back what was set before, so
	 * the caller can put it back once its fix has run: a fix that runs inside another one (a fixer that applies
	 * a second fix) records to its own action, and the outer fix keeps its recorder.
	 *
	 * @param callable|null $recorder Takes the fingerprints by place index and returns whether they were saved;
	 *                                takes null and returns whether the record is still open.
	 * @return callable|null The recorder this one replaced; null when no fix was running.
	 */
	public static function record_to( ?callable $recorder ): ?callable {
		$replaced       = self::$recorder;
		self::$recorder = $recorder;
		return $replaced;
	}

	/**
	 * Names a place in the Undo record before the fix writes it, so a request that dies during or right after
	 * the write (a time limit, a memory limit) still leaves a record that names every place it changed. A place
	 * that cannot be noted is not written: this throws, and the fixer stops there.
	 *
	 * @param array<int|string,string> $written Fingerprints of the places written so far, by index.
	 * @param int|string               $index   Index of the place about to be written.
	 * @param string|null              $value   Value about to be written there.
	 * @throws \RuntimeException When the record could not be saved.
	 */
	public static function note( array $written, $index, ?string $value ): void {
		$written[ $index ] = self::fingerprint( $value );
		self::save( $written );
	}

	/**
	 * Adds a place the fix just wrote to its list, by the fingerprint of what the place holds now, and tells the
	 * record: WordPress may have stored the value its own way (a save filter), and the record may have been used
	 * up since the place was noted (an Undo of it ran while the fix was between note() and its write).
	 *
	 * @param array<int|string,string> $written Fingerprints of the places written so far, by index.
	 * @param int|string               $index   Index of the place.
	 * @param string|null              $value   Value the fix wrote.
	 * @param string|null              $now     Value the place holds now.
	 * @return bool False when the record did not take the place: it is undone or gone, so no Undo could put this
	 *              place back from it, or it could not be updated. The fixer then puts the place back itself and
	 *              stops (see used_up()).
	 */
	public static function wrote( array &$written, $index, ?string $value, ?string $now ): bool {
		$written[ $index ] = self::fingerprint( $now );
		return null === self::$recorder || (bool) call_user_func( self::$recorder, $written );
	}

	/**
	 * The result of a fix whose Undo record did not take a place it had just written (wrote() said no): the
	 * record was used up meanwhile (an Undo of it ran), or it could not be updated. The place is written back to
	 * its copy from before the fix at once, since the record cannot be trusted to do that later, and the fix
	 * stops. The place is read again first and written only while it still holds what the fix left there: an
	 * edit made in between is never overwritten. A place that went back is not counted as changed; one that
	 * could not be put back is named, to be checked by hand. The write is judged by what the place holds
	 * afterwards, by the rule of LinkPlaces::took(). The message says which of the two happened: the record is
	 * asked whether it is still open, and one that is was not undone, so Undo is still there for the places
	 * written before this one.
	 *
	 * @param array<string,mixed>      $place   The place, with its copy from before the fix.
	 * @param int|string               $index   Its index in the snapshot places.
	 * @param string|null              $now     Value the place holds now, as the fix left it.
	 * @param array<int|string,string> $written Fingerprints of the places written so far, by index.
	 * @param callable                 $read    Reads a place: callable(array<string,mixed>):?string.
	 * @param array<string,mixed>      $extra   Other snapshot keys the fixer's Undo needs.
	 */
	public static function used_up( array $place, $index, ?string $now, array $written, callable $read, array $extra = array() ): FixResult {
		$undone = null !== self::$recorder && ! call_user_func( self::$recorder, null );
		$before = self::decode( $place );
		$held   = $read( $place );
		$back   = null !== $before && $held === $before;
		if ( ! $back && null !== $before && null !== $held && $held === $now ) {
			try {
				$back = LinkPlaces::write( $place, $before );
			} catch ( \Throwable $e ) {
				$back = false;
			}
			$back = $back || LinkPlaces::took( $held, $before, $read( $place ) );
		}
		$label = (string) ( $place['label'] ?? '' );
		if ( $back ) {
			unset( $written[ $index ] );
			$message = $undone
				? __( 'This change was undone while the fix was still running, so Strata stopped and put the place it had just changed back.', 'strata-site-audit' )
				: __( 'Strata could not update its Undo record, so it stopped and put the place it had just changed back.', 'strata-site-audit' );
		} elseif ( $undone ) {
			/* translators: %s: a place, such as "Page: About". */
			$message = sprintf( __( 'This change was undone while the fix was still running, and Strata could not put %s back. Check it by hand.', 'strata-site-audit' ), $label );
		} else {
			/* translators: %s: a place, such as "Page: About". */
			$message = sprintf( __( 'Strata could not update its Undo record, so it stopped, and it could not put %s back. Check it by hand.', 'strata-site-audit' ), $label );
		}
		// The record is still open and lists the places written before this one: say that Undo covers them, or
		// the message reads as if the whole fix were lost. Not said of a record that was undone (nothing is
		// left to undo), and not when this was the first place.
		if ( ! $undone && array() !== array_diff_key( $written, array( $index => true ) ) ) {
			$message .= ' ' . __( 'Undo in Activity still puts back the places changed before it.', 'strata-site-audit' );
		}
		// The record stays in Activity (an undone one as the undone change it is), with what this run still
		// knows about it.
		return new FixResult( false, $message, $extra + array( 'written' => $written ) );
	}

	/**
	 * Hands the written places to the recorder of the running fix.
	 *
	 * @param array<int|string,string> $written Fingerprints by place index.
	 * @throws \RuntimeException When the record could not be saved.
	 */
	private static function save( array $written ): void {
		if ( null !== self::$recorder && ! call_user_func( self::$recorder, $written ) ) {
			throw new \RuntimeException( __( 'Strata could not note this place in its Undo record, so it left it as it is.', 'strata-site-audit' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text: the admin shows it as text.
		}
	}

	/**
	 * What an Undo says after it put back the places of a fix that never finished (a `pending` record).
	 *
	 * @param int $restored Places put back.
	 */
	public static function interrupted( int $restored ): string {
		if ( 0 === $restored ) {
			return __( 'The fix was interrupted before it changed anything, so there was nothing to put back.', 'strata-site-audit' );
		}
		/* translators: %d: number of places. */
		return sprintf( _n( 'The fix was interrupted. The %d place it had changed was put back.', 'The fix was interrupted. The %d places it had changed were put back.', $restored, 'strata-site-audit' ), $restored );
	}

	/**
	 * Puts one place of an Undo record back and says what happened: RESTORED when the copy was written, BACK
	 * when the place already holds its value from before the fix (an earlier Undo got that far, or the fix never
	 * wrote it), LEFT when it no longer holds what the fix wrote (edited since, so it is not overwritten), FAILED
	 * when the write did not go through. A write that throws is judged by what the place holds afterwards, by the
	 * rule of LinkPlaces::took(), so one bad place never stops the Undo of the others.
	 *
	 * @param array<string,mixed> $place   Snapshot place.
	 * @param string|null         $current Value the place holds now.
	 * @param string              $written Fingerprint of what the fix wrote there.
	 * @param callable            $read    Reads a place: callable(array<string,mixed>):?string.
	 */
	public static function put_back( array $place, ?string $current, string $written, callable $read ): string {
		$before = self::decode( $place );
		if ( null === $current || null === $before ) {
			return self::LEFT;
		}
		if ( $current === $before ) {
			return self::BACK;
		}
		if ( self::fingerprint( $current ) !== $written ) {
			return self::LEFT;
		}
		try {
			$ok = LinkPlaces::write( $place, $before );
		} catch ( \Throwable $e ) {
			$ok = LinkPlaces::took( $current, $before, $read( $place ) );
		}
		return $ok ? self::RESTORED : self::FAILED;
	}

	/**
	 * The sentence that names the places an Undo could not write, or '' when there are none.
	 *
	 * @param string[] $failed   Labels of the places.
	 * @param int      $restored Places the same Undo did put back.
	 */
	public static function not_back( array $failed, int $restored ): string {
		if ( array() === $failed ) {
			return '';
		}
		$out = ' ' . sprintf(
			/* translators: 1: number of places, 2: where they are, such as "Post: About (content)". */
			_n( '%1$d place could not be put back: %2$s.', '%1$d places could not be put back: %2$s.', count( $failed ), 'strata-site-audit' ),
			count( $failed ),
			self::names( $failed )
		);
		if ( $restored > 0 ) {
			$out .= ' ' . __( 'Undo is still there for what is left: run it again.', 'strata-site-audit' );
		}
		return $out;
	}

	/**
	 * The result of an Undo that went place by place. It is done when every place it could write went back; a
	 * place whose write failed keeps the action open, so Undo can be run again for it, and so does an Undo that
	 * put nothing back while places are left.
	 *
	 * @param string   $done     Message when the places went back, such as "Original shortcode restored.".
	 * @param int      $restored Places put back.
	 * @param string[] $left     Labels of places edited since the fix, left as they are.
	 * @param string[] $failed   Labels of places whose write failed.
	 * @param bool     $pending  Whether the record is of a fix that never finished: the message then says how many
	 *                           places went back, and never "restored" for none.
	 */
	public static function undone( string $done, int $restored, array $left, array $failed, bool $pending = false ): FixResult {
		if ( 0 === $restored && ( array() !== $left || array() !== $failed ) ) {
			$message = __( 'Nothing was restored.', 'strata-site-audit' );
		} elseif ( $pending && array() === $failed ) {
			$message = self::interrupted( $restored );
		} elseif ( array() !== $failed ) {
			/* translators: %d: number of places. */
			$message = sprintf( _n( '%d place was put back.', '%d places were put back.', $restored, 'strata-site-audit' ), $restored );
		} else {
			$message = $done;
		}
		$message .= self::not_back( $failed, $restored );
		if ( array() !== $left ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of places, 2: where they are, such as "Setting: promo_bar". */
				_n( '%1$d place was edited after the fix and was left as it is: %2$s.', '%1$d places were edited after the fix and were left as they are: %2$s.', count( $left ), 'strata-site-audit' ),
				count( $left ),
				self::names( $left )
			);
		}
		$result          = new FixResult( array() === $failed && ( $restored > 0 || array() === $left ), $message );
		$result->details = array(
			'left'     => $left,
			'failed'   => $failed,
			'restored' => $restored,
		);
		return $result;
	}

	/**
	 * The failed Undo of a fix that stopped half way before it could note which places it changed: a `partial`
	 * record with no `written` list, or a record from before places were noted as they are written that a dead
	 * request left without one (neither `written` nor `pending`). Undo cannot tell which places to put back, so
	 * it puts back none and says so. Null for any other record; a `pending` record lists what its fix noted, and
	 * with nothing noted nothing was written.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public static function unlisted( array $snapshot ): ?FixResult {
		$never_listed = ! array_key_exists( 'written', $snapshot ) && empty( $snapshot['pending'] );
		if ( ! empty( $snapshot['written'] ) || ( empty( $snapshot['partial'] ) && ! $never_listed ) ) {
			return null;
		}
		$out          = new FixResult( false, __( 'Nothing was restored. The fix stopped before Strata could note which places it changed, so it cannot tell which ones to put back. Check the places under Where and edit them by hand.', 'strata-site-audit' ) );
		$out->details = array(
			'left'   => array(),
			'failed' => array(),
		);
		return $out;
	}
}
