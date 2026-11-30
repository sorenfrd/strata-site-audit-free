<?php
/**
 * Shared engine of the fixers that take something out of stored content.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\PlaceLabels;
use Strata\Analysis\LinkPlaces;
use Strata\Contracts\PreviewableFixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;

/**
 * Finds the posts that hold the thing, as many as one request can keep a copy of (up to SNAPSHOT_BYTES of
 * copies, so a thing used on thousands of large pages is read in bounded steps), snapshots each place before
 * it changes, writes for up to WRITE_SECONDS and leaves the finding open when places are left, and on Undo
 * puts back only places that still hold what the fix wrote. Places are LinkPlaces places, so reads and writes go
 * through the same code as Replace link and Remove shortcode.
 */
abstract class PlaceRemovalFixer implements PreviewableFixer {
	/** Most bytes of encoded original values one fix keeps for undo. */
	const SNAPSHOT_BYTES = 4194304;

	/** Bytes of a database row kept for the rest of the action row. */
	const ROW_MARGIN = PlaceSnapshot::ROW_MARGIN;

	/** The copy grows by about this much on its way into the action row (JSON and SQL escaping). */
	const ESCAPE_FACTOR = PlaceSnapshot::ESCAPE_FACTOR;

	/** Seconds apply keeps writing places. */
	const WRITE_SECONDS = 3.0;

	/**
	 * Most bytes of places too large to copy that one run reads past (64 MiB), so the work per request stays
	 * bounded even on a site where many such places come first. Past it the run stops reading.
	 */
	const SKIP_BYTES = 67108864;

	/**
	 * Bytes of places too large to copy one run reads past, for tests to set; null uses SKIP_BYTES.
	 *
	 * @var int|null
	 */
	protected static $skip_bytes = null;

	/** Seconds a preview keeps counting the places past the ones it lists (rest_counts()). */
	const REST_SECONDS = 2.0;

	/**
	 * Seconds a preview keeps counting, for tests to set; null uses REST_SECONDS.
	 *
	 * @var float|null
	 */
	protected static $rest_budget = null;

	/**
	 * Places a preview lists (twice what the dialog shows); past this it reads only as far as one run reads, for
	 * what the instances hold, and counts the rest without reading them (rest_counts()).
	 */
	const PREVIEW_PLACES = 100;

	/**
	 * Places a preview reads, for tests to set; null uses PREVIEW_PLACES.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int|null
	 */
	public static $preview_places = null;

	/**
	 * Seconds apply keeps writing, for tests to set; null uses WRITE_SECONDS.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var float|null
	 */
	public static $write_budget = null;

	/**
	 * Largest packet the database takes, for tests to set; null reads `@@max_allowed_packet`.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int|null
	 */
	public static $packet_limit = null;

	/**
	 * Places found for the fix that is running, by finding key.
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private $memo = array();

	/**
	 * Candidate places the refusal check searched for, by finding key, kept for the preview or the fix that
	 * follows it in the same request so the search of every page runs once. See searched().
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private $searched = array();

	/**
	 * Whether places() stopped before the last candidate, by finding key: more places than one request keeps.
	 *
	 * @var array<string,bool>
	 */
	private $more = array();

	/**
	 * Labels of the places places() skipped because one copy of them alone is larger than the Undo record can
	 * hold, by finding key. They are never written; the result names them.
	 *
	 * @var array<string,string[]>
	 */
	private $too_big = array();

	/**
	 * Places the last snapshot kept.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $kept = array();

	/**
	 * Whether the last snapshot or apply left places out.
	 *
	 * @var bool
	 */
	private $left_out = false;

	/**
	 * Candidate places that may hold the thing: LinkPlaces places with kind, id (post id), mid and key for meta.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	abstract protected function candidates( Finding $f ): array;

	/**
	 * The raw value with the thing removed, and how many instances were; null when the value cannot be read.
	 * A fixer whose thing can hold other content adds `nested`: how many of the removed instances hold
	 * anything, and everything inside them counted by type, which goes with them.
	 *
	 * @param string               $raw   Raw value.
	 * @param Finding              $f     Finding.
	 * @param array<string,mixed>  $place Place.
	 * @return array{value:string,removed:int,nested?:array{holders:int,counts:array<string,int>}}|null
	 */
	abstract protected function without( string $raw, Finding $f, array $place ): ?array;

	/**
	 * Message after a fix.
	 *
	 * @param int $instances Instances removed.
	 * @param int $places    Places written.
	 */
	abstract protected function done_message( int $instances, int $places ): string;

	/**
	 * Message after an undo that restored something.
	 */
	abstract protected function restored_message(): string;

	/**
	 * Called after a place is written or restored, for caches.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	protected function after_write( array $place ): void {
	}

	/**
	 * Memo key of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	protected function key( Finding $f ): string {
		return (string) wp_json_encode( $f->evidence );
	}

	/**
	 * The candidate places: the ones refusal() just searched for when it ran for this finding, a new search
	 * otherwise. Only refusal() stores them, and the preview and the fix drop them, so a search is shared only
	 * between the steps of one request.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	private function searched( Finding $f ): array {
		$key = $this->key( $f );
		return isset( $this->searched[ $key ] ) ? $this->searched[ $key ] : $this->candidates( $f );
	}

	/**
	 * Places that hold the thing now, each with the instance count, memoized for one fix: as many as one
	 * request can keep a copy of for Undo, in candidate order. Reading stops once the copies of the places
	 * found would fill the snapshot (more() then says places are left), so the work per request stays bounded
	 * however many pages use the thing; the next run carries on.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	protected function places( Finding $f ): array {
		$key = $this->key( $f );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo    = array();
			$this->more    = array();
			$this->too_big = array();
			$found         = array();
			$big           = array();
			$bytes         = 0;
			$skipped       = 0;
			$limit         = PlaceSnapshot::byte_limit( self::SNAPSHOT_BYTES, self::$packet_limit );
			foreach ( $this->searched( $f ) as $place ) {
				if ( $bytes > $limit || $skipped > self::skip_bytes() ) {
					$this->more[ $key ] = true;
					break;
				}
				$held = $this->held( $place, $f );
				if ( null === $held ) {
					continue;
				}
				$size = self::copy_size( $held['bytes'] );
				if ( $size > $limit ) {
					// No run could ever keep a copy of this place. It is skipped, so it does not hold up the
					// places after it, and named in the result.
					$big[]    = $held['place'];
					$skipped += $held['bytes'];
					continue;
				}
				$found[] = $held['place'];
				$bytes  += $size;
			}
			$this->memo[ $key ]    = $this->labelled( $found );
			$this->too_big[ $key ] = array_map( 'strval', array_column( $this->labelled( $big ), 'label' ) );
		}
		return $this->memo[ $key ];
	}

	/**
	 * Most bytes of places too large to copy that one run reads past.
	 */
	private static function skip_bytes(): int {
		return null === self::$skip_bytes ? self::SKIP_BYTES : (int) self::$skip_bytes;
	}

	/**
	 * Bytes the snapshot needs for the copy of a value of this many bytes: PlaceSnapshot::encode() serializes the
	 * string (its length in digits and six more characters) and base64 encodes that, 4 bytes for every 3.
	 *
	 * @param int $bytes Length of the raw value.
	 */
	private static function copy_size( int $bytes ): int {
		return 4 * (int) ceil( ( $bytes + strlen( (string) $bytes ) + 6 ) / 3 );
	}

	/**
	 * Labels of the places of this finding that are too large to keep a copy of, as places() found them.
	 *
	 * @param Finding $f Finding.
	 * @return string[]
	 */
	private function too_big( Finding $f ): array {
		return $this->too_big[ $this->key( $f ) ] ?? array();
	}

	/**
	 * What the fix says about a place it cannot change because no copy of it fits the Undo record.
	 *
	 * @param string $label The place, such as "Page: About".
	 */
	private static function too_big_message( string $label ): string {
		/* translators: %s: a place, such as "Page: About". */
		return sprintf( __( '%s is too large for Strata to keep a copy for Undo, so it was left as it is. Remove it there by hand.', 'strata-site-audit' ), $label );
	}

	/**
	 * Whether places() stopped before reading every candidate.
	 *
	 * @param Finding $f Finding.
	 */
	protected function more( Finding $f ): bool {
		return ! empty( $this->more[ $this->key( $f ) ] );
	}

	/**
	 * A candidate that holds the thing now, with its instance count and what they hold, and the size of its
	 * value; null when it does not hold it or cannot be read.
	 *
	 * @param array<string,mixed> $place Candidate place.
	 * @param Finding             $f     Finding.
	 * @param int                 $read  Grows by the bytes read from the place, whether or not it holds the thing.
	 * @return array{place:array<string,mixed>,bytes:int}|null
	 */
	private function held( array $place, Finding $f, int &$read = 0 ): ?array {
		$raw   = self::read( $place );
		$read += strlen( (string) $raw );
		$out   = null === $raw ? null : $this->without( $raw, $f, $place );
		if ( null === $out || $out['removed'] <= 0 ) {
			return null;
		}
		$place['instances'] = $out['removed'];
		$place['nested']    = $out['nested'] ?? array(
			'holders' => 0,
			'counts'  => array(),
		);
		return array(
			'place' => $place,
			'bytes' => strlen( (string) $raw ),
		);
	}

	/**
	 * How many of these candidates hold the thing, and how many instances, for the preview past the places it
	 * reads. This default reads each one, for up to SKIP_BYTES of values and REST_SECONDS, so the work of one
	 * preview stays bounded however many pages mention the thing; stopped early it says so with `partial`, and
	 * the counts are then of the places it got to. A fixer whose candidate search can count instances in SQL
	 * overrides it, so a preview of a thing used on thousands of pages reads only the places it lists.
	 *
	 * @param Finding                        $f    Finding.
	 * @param array<int,array<string,mixed>> $rest Candidate places not read by the preview.
	 * @return array{places:int,instances:int,partial?:bool}
	 */
	protected function rest_counts( Finding $f, array $rest ): array {
		$out      = array(
			'places'    => 0,
			'instances' => 0,
			'partial'   => false,
		);
		$read     = 0;
		$limit    = self::skip_bytes();
		$deadline = microtime( true ) + ( null === self::$rest_budget ? self::REST_SECONDS : self::$rest_budget );
		foreach ( $rest as $place ) {
			if ( $read > $limit || microtime( true ) >= $deadline ) {
				$out['partial'] = true;
				break;
			}
			$held = $this->held( $place, $f, $read );
			if ( null !== $held ) {
				++$out['places'];
				$out['instances'] += (int) $held['place']['instances'];
			}
		}
		return $out;
	}

	/**
	 * The raw value of a place. Empty post content reads as an empty string on every database.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	public static function read( array $place ): ?string {
		$value = LinkPlaces::read( $place );
		if ( null === $value && 'post_content' === $place['kind'] && false !== get_post_status( (int) $place['id'] ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Gives each place a label such as "Page: About".
	 *
	 * @param array<int,array<string,mixed>> $places Places.
	 * @return array<int,array<string,mixed>>
	 */
	private function labelled( array $places ): array {
		$posts = PlaceLabels::describe( array_column( $places, 'id' ) );
		foreach ( $places as $i => $place ) {
			$p                     = $posts[ (int) $place['id'] ] ?? null;
			$places[ $i ]['label'] = null === $p ? '#' . (int) $place['id'] : $p['kind'] . ': ' . $p['title'];
		}
		return $places;
	}

	/**
	 * Refuses a thing found nowhere Strata can edit, such as a block whose markup has no end, so the finding stays
	 * open for the next scan to settle instead of being marked fixed.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$this->memo     = array(); // The first call of every fix: start from fresh lookups.
		$this->searched = array( $this->key( $f ) => $this->candidates( $f ) );
		if ( array() === $this->places( $f ) ) {
			$big = $this->too_big( $f );
			if ( array() !== $big ) {
				return self::too_big_message( $big[0] ); // Only places too large to copy are left: say which.
			}
			return __( 'Strata found this nowhere it can edit any more. If you already removed it, the next scan clears it.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * Why a fix that would also take out content held inside the thing stops: it runs only when the person
	 * confirmed, in the dialog that counts what goes, that everything inside goes too (`nested` in the args).
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	protected function nested_refusal( Finding $f, array $args ): ?string {
		if ( ! empty( $args['nested'] ) ) {
			return null;
		}
		foreach ( $this->places( $f ) as $place ) {
			if ( (int) ( $place['nested']['holders'] ?? 0 ) > 0 ) {
				return __( 'Some of these hold other content, and removing them removes everything inside them too. Strata does this only after you confirm it in the dialog that counts what goes.', 'strata-site-audit' );
			}
		}
		return null;
	}

	/**
	 * Only while some place still holds the thing.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return array() !== $this->places( $f );
	}

	/**
	 * Every place with its exact value before, as many as fit.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$kept           = array();
		$bytes          = 0;
		$limit          = PlaceSnapshot::byte_limit( self::SNAPSHOT_BYTES, self::$packet_limit );
		$places         = $this->places( $f );
		$this->left_out = $this->more( $f );
		foreach ( $places as $place ) {
			$before = PlaceSnapshot::encode( self::read( $place ) );
			if ( null === $before || $bytes + strlen( $before ) > $limit ) {
				$this->left_out = true;
				continue;
			}
			$bytes += strlen( $before );
			unset( $place['nested'] );
			$place['before']   = $before;
			$place['encoding'] = PlaceSnapshot::ENCODING;
			$kept[]            = $place;
		}
		$this->kept = $kept;
		return array(
			'places'     => $kept,
			'finding_id' => $f->id,
		);
	}

	/**
	 * Removes the thing from every place the snapshot kept, for up to the write budget.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$too_big        = $this->too_big( $f );
		$this->memo     = array();
		$this->searched = array();
		$this->too_big  = array();
		if ( array() === $this->kept ) {
			return new FixResult( false, array() !== $too_big ? self::too_big_message( $too_big[0] ) : __( 'Strata could not keep a copy of the current values for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		$written   = array();
		$instances = 0;
		$deadline  = microtime( true ) + ( null === self::$write_budget ? self::WRITE_SECONDS : self::$write_budget );
		foreach ( $this->kept as $i => $place ) {
			if ( array() !== $written && microtime( true ) >= $deadline ) {
				$this->left_out = true;
				continue;
			}
			$value   = null;
			$current = null;
			try {
				$current = self::read( $place );
				$out     = null === $current ? null : $this->without( $current, $f, $place );
				if ( null === $out || 0 === $out['removed'] ) {
					continue;
				}
				$value = $out['value'];
				PlaceSnapshot::note( $written, $i, $value );
				if ( ! LinkPlaces::write( $place, $value ) ) {
					return new FixResult(
						false,
						/* translators: %s: a place, such as "Page: About". */
						sprintf( __( 'WordPress did not save the change to %s.', 'strata-site-audit' ), (string) $place['label'] ),
						array() === $written ? array() : array( 'written' => $written )
					);
				}
				$now = self::read( $place );
				if ( ! PlaceSnapshot::wrote( $written, $i, $value, $now ) ) {
					$stopped = PlaceSnapshot::used_up( $place, $i, $now, $written, array( self::class, 'read' ) );
					try {
						$this->after_write( $place );
					} catch ( \Throwable $ignored ) {
						unset( $ignored ); // The place is back; a cache that could not be dropped does not undo that.
					}
					return $stopped;
				}
				$instances += $out['removed'];
				$this->after_write( $place );
			} catch ( \Throwable $e ) {
				// Places written so far stay written; the result lists them so Undo can put them back.
				if ( null !== $value ) {
					// The write may have gone through before the throw: its caches must not outlive it.
					try {
						$this->after_write( $place );
					} catch ( \Throwable $ignored ) {
						unset( $ignored );
					}
				}
				return PlaceSnapshot::stopped( $place, $i, $current, $value, null === $value ? null : self::read( $place ), $written, $e );
			}
		}
		$message = $this->done_message( $instances, count( $written ) );
		if ( $this->left_out ) {
			$message .= ' ' . __( 'Some places are left. Run it again to carry on.', 'strata-site-audit' );
		}
		if ( array() !== $too_big ) {
			$message .= ' ' . sprintf(
				/* translators: %s: the places, such as "Page: About". */
				_n( 'Too large for Strata to keep a copy for Undo, so left as it is: %s. Remove it there by hand.', 'Too large for Strata to keep a copy for Undo, so left as they are: %s. Remove it there by hand.', count( $too_big ), 'strata-site-audit' ),
				PlaceSnapshot::names( $too_big )
			);
		}
		$result = new FixResult( true, $message, array( 'written' => $written ) );
		// Places are left, or a place too large to copy still holds the thing: the finding stays open.
		$result->keep_open = ( $this->left_out || array() !== $too_big ) && array() !== $written;
		return $result;
	}

	/**
	 * Puts back every place that still holds what the fix wrote; a place edited since is left and named.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$unlisted = PlaceSnapshot::unlisted( $snapshot );
		if ( null !== $unlisted ) {
			return $unlisted;
		}
		$written  = (array) ( $snapshot['written'] ?? array() );
		$left     = array();
		$failed   = array();
		$restored = 0;
		foreach ( (array) ( $snapshot['places'] ?? array() ) as $i => $place ) {
			if ( ! isset( $written[ $i ] ) ) {
				continue; // The record does not name this place: the fix never wrote it.
			}
			$place = (array) $place;
			$did   = PlaceSnapshot::put_back( $place, self::read( $place ), (string) $written[ $i ], array( self::class, 'read' ) );
			if ( PlaceSnapshot::RESTORED === $did ) {
				++$restored;
				try {
					$this->after_write( $place );
				} catch ( \Throwable $ignored ) {
					unset( $ignored ); // The place is back; a cache that could not be dropped does not undo that.
				}
			} elseif ( PlaceSnapshot::FAILED === $did ) {
				$failed[] = (string) $place['label'];
			} elseif ( PlaceSnapshot::LEFT === $did ) {
				$left[] = (string) $place['label'];
			}
		}
		$this->memo = array();
		return PlaceSnapshot::undone( $this->restored_message(), $restored, $left, $failed, ! empty( $snapshot['pending'] ) );
	}

	/**
	 * Every place the fix would change now, with title, kind, instances and links, for the confirmation, and
	 * what the instances hold that goes with them (`nested`: per place, and over the places listed and every
	 * other place the next run removes from). It reads and lists the first PREVIEW_PLACES places, reads on
	 * past them as far as one run reads (places()) for what they hold, and counts the rest without reading them
	 * (rest_counts()). Each run checks again and refuses to remove anything holding other content unconfirmed,
	 * so the dialog asks whenever that run would, and counts everything it takes. When the count of the rest
	 * stopped at its bounds, `at_least` says the totals are of the places it got to: there may be more.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array{places:array<int,array<string,mixed>>,total_places:int,total_instances:int,capped:bool,at_least:bool,nested:array<string,mixed>}
	 */
	public function preview( Finding $f, array $args ): array {
		$this->memo = array();
		$cap        = max( 1, null === self::$preview_places ? self::PREVIEW_PLACES : self::$preview_places );
		$limit      = PlaceSnapshot::byte_limit( self::SNAPSHOT_BYTES, self::$packet_limit );
		$bytes      = 0;
		$skipped    = 0;
		$shown      = array();
		$past       = array(); // Places past the listed ones that the next run also reads, as places() does.
		$rest       = array();
		$candidates = $this->searched( $f );
		// Used once: a later preview on this object searches again.
		$this->searched = array();
		foreach ( $candidates as $place ) {
			$listing = count( $shown ) < $cap;
			if ( ( ! $listing && $bytes > $limit ) || $skipped > self::skip_bytes() ) {
				$rest[] = $place;
				continue;
			}
			$held = $this->held( $place, $f );
			if ( null === $held ) {
				continue;
			}
			$size = self::copy_size( $held['bytes'] );
			if ( $size > $limit ) {
				$skipped += $held['bytes'];
				continue; // Too large to copy: no run changes it, so the dialog does not count it.
			}
			$bytes += $size;
			if ( $listing ) {
				$shown[] = $held['place'];
			} else {
				$past[] = $held['place'];
			}
		}
		$more  = $this->rest_counts( $f, $rest );
		$posts = PlaceLabels::describe( array_column( $shown, 'id' ) );
		$out   = array();
		foreach ( $shown as $place ) {
			$p = $posts[ (int) $place['id'] ] ?? null;
			if ( null === $p ) {
				continue;
			}
			$out[] = array(
				'post_id'   => (int) $place['id'],
				'title'     => $p['title'],
				'kind'      => $p['kind'],
				'status'    => $p['status'],
				'instances' => (int) $place['instances'],
				'url'       => $p['url'],
				'edit_url'  => $p['edit_url'],
				'nested'    => self::nested_out( array( $place ) ),
			);
		}
		$read    = array_merge( $shown, $past );
		$partial = ! empty( $more['partial'] );
		return array(
			'places'          => $out,
			'total_places'    => count( $read ) + $more['places'],
			'total_instances' => (int) array_sum( array_column( $read, 'instances' ) ) + $more['instances'],
			'capped'          => $partial || count( $past ) + $more['places'] > 0,
			'at_least'        => $partial,
			'nested'          => self::nested_out( $read ),
		);
	}

	/**
	 * What the instances in these places hold: the total, how many instances and places hold anything, and
	 * each type with its count, most first.
	 *
	 * @param array<int,array<string,mixed>> $places Places from places().
	 * @return array{total:int,holders:int,places:int,types:array<int,array{type:string,label:string,count:int}>}
	 */
	private static function nested_out( array $places ): array {
		$counts  = array();
		$holders = 0;
		$with    = 0;
		foreach ( $places as $place ) {
			$n = (array) ( $place['nested'] ?? array() );
			if ( (int) ( $n['holders'] ?? 0 ) <= 0 ) {
				continue;
			}
			$holders += (int) $n['holders'];
			++$with;
			foreach ( (array) ( $n['counts'] ?? array() ) as $type => $count ) {
				$counts[ (string) $type ] = ( $counts[ (string) $type ] ?? 0 ) + (int) $count;
			}
		}
		arsort( $counts );
		$types = array();
		foreach ( $counts as $type => $count ) {
			$types[] = array(
				'type'  => (string) $type,
				'label' => self::type_label( (string) $type ),
				'count' => $count,
			);
		}
		return array(
			'total'   => (int) array_sum( $counts ),
			'holders' => $holders,
			'places'  => $with,
			'types'   => $types,
		);
	}

	/**
	 * A widget or block type as a name: "image-box" reads "Image box"; a block from a plugin keeps its full
	 * name ("acme/slide"), which is what the person can search for.
	 *
	 * @param string $type Type.
	 */
	private static function type_label( string $type ): string {
		if ( false !== strpos( $type, '/' ) ) {
			return $type;
		}
		return ucfirst( str_replace( array( '-', '_' ), ' ', $type ) );
	}
}
