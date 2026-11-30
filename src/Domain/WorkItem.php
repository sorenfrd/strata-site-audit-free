<?php
/**
 * A unit of queued scanner work.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Queue row.
 */
final class WorkItem {
	/** @var int */
	public $id;
	/** @var int */
	public $scan_id;
	/** @var string */
	public $scanner;
	/** @var array<string,mixed> */
	public $payload;
	/** @var int */
	public $attempts;

	/**
	 * @param int                 $id       Row id.
	 * @param int                 $scan_id  Scan id.
	 * @param string              $scanner  Scanner id.
	 * @param array<string,mixed> $payload  Payload.
	 * @param int                 $attempts Attempts so far.
	 */
	public function __construct( int $id, int $scan_id, string $scanner, array $payload, int $attempts ) {
		$this->id       = $id;
		$this->scan_id  = $scan_id;
		$this->scanner  = $scanner;
		$this->payload  = $payload;
		$this->attempts = $attempts;
	}
}
