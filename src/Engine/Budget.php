<?php
/**
 * Time and memory budget for one batch.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Settings;

/**
 * Tells a batch when to stop.
 */
class Budget {
	/**
	 * Bytes a batch may always grow by, however close to the ceiling the request started: enough for a unit of
	 * work on a site whose plugins already fill most of memory_limit before the batch begins.
	 */
	const MIN_GROWTH = 16 * 1024 * 1024;

	/** @var Clock */
	private $clock;
	/** @var float */
	private $deadline;
	/** @var int */
	private $memory_bytes;
	/** @var int */
	private $memory_start;
	/** @var float */
	private $seconds;

	/**
	 * @param Clock $clock        Clock.
	 * @param float $seconds      Wall time allowed.
	 * @param int   $memory_bytes Bytes the batch may grow by, counted from now; PHP_INT_MAX for no memory ceiling.
	 */
	public function __construct( Clock $clock, float $seconds, int $memory_bytes ) {
		$this->clock        = $clock;
		$this->seconds      = $seconds;
		$this->deadline     = $clock->now() + $seconds;
		$this->memory_bytes = $memory_bytes;
		$this->memory_start = $this->memory_used();
	}

	/**
	 * Budget from settings: batch_seconds, and the memory growth memory_ratio of memory_limit leaves.
	 *
	 * @param Settings $s Settings.
	 * @param Clock    $c Clock.
	 */
	public static function from_settings( Settings $s, Clock $c ): self {
		$limit = self::memory_limit_bytes( (string) ini_get( 'memory_limit' ) );
		return new self( $c, (float) $s->get( 'batch_seconds' ), self::allowance( $limit, (float) $s->get( 'memory_ratio' ), memory_get_usage( true ) ) );
	}

	/**
	 * Bytes a batch that starts at $start may grow by: the room left under $ratio of $limit, and at least
	 * MIN_GROWTH, so a site that boots above that ceiling still does work in every batch. The floor is at
	 * most half of what is left under $limit itself. No limit means no memory ceiling; time still ends the batch.
	 *
	 * @param int   $limit memory_limit in bytes; 0 for none.
	 * @param float $ratio Share of the limit a batch may fill.
	 * @param int   $start Bytes in use when the batch starts.
	 */
	public static function allowance( int $limit, float $ratio, int $start ): int {
		if ( $limit <= 0 ) {
			return PHP_INT_MAX;
		}
		$floor = min( self::MIN_GROWTH, intdiv( $limit - $start, 2 ) );
		return max( 1, $floor, (int) ( $limit * $ratio ) - $start );
	}

	/**
	 * Parses a php.ini memory value; unlimited is 0.
	 *
	 * @param string $value Value like 128M.
	 */
	public static function memory_limit_bytes( string $value ): int {
		$value = trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}
		$num  = (int) $value;
		$unit = strtolower( substr( $value, -1 ) );
		$mult = array(
			'g' => 1024 * 1024 * 1024,
			'm' => 1024 * 1024,
			'k' => 1024,
		);
		return $num * ( $mult[ $unit ] ?? 1 );
	}

	/**
	 * Seconds of wall time left, never below 0.
	 */
	public function remaining(): float {
		return max( 0.0, $this->deadline - $this->clock->now() );
	}

	/**
	 * Whether at least half of the wall time is still left: the bar for starting a step that cannot stop
	 * part way (a discover or finalize that is not resumable).
	 *
	 * @phpstan-impure
	 */
	public function half_left(): bool {
		return $this->remaining() >= $this->seconds / 2;
	}

	/**
	 * Whether the batch should stop: out of time, or grown by more than its memory allowance since it started.
	 * Memory is counted from the batch's start, not from zero, so a fresh batch is never spent before it works.
	 * Depends on the clock, so its answer changes between calls.
	 *
	 * @phpstan-impure
	 */
	public function spent(): bool {
		return $this->clock->now() >= $this->deadline || $this->memory_used() - $this->memory_start >= $this->memory_bytes;
	}

	/**
	 * Bytes of memory this request holds.
	 */
	protected function memory_used(): int {
		return memory_get_usage( true );
	}
}
