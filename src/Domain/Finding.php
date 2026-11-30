<?php
/**
 * A problem or suggestion produced by a scanner.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable by convention: treat public properties as read-only.
 */
final class Finding {
	/** @var string */
	public $scanner;
	/** @var string */
	public $rule;
	/** @var string */
	public $severity;
	/** @var string */
	public $title;
	/** @var array<string,mixed> */
	public $evidence;
	/** @var int|null */
	public $asset_id;
	/** @var string|null */
	public $fix_type;
	/** @var int */
	public $reach;
	/** @var string */
	public $status;
	/** @var int|null */
	public $id;

	/**
	 * @param string              $scanner  Scanner id.
	 * @param string              $rule     Rule id.
	 * @param string              $severity One of Severity constants.
	 * @param string              $title    Human title.
	 * @param array<string,mixed> $evidence Evidence; must contain a stable 'key'.
	 * @param int|null            $asset_id Related asset.
	 * @param string|null         $fix_type Suggested fix type.
	 * @param int                 $reach    Pages or items affected.
	 * @param string              $status   open, fixed or ignored.
	 * @param int|null            $id       Row id.
	 * @throws \InvalidArgumentException On missing key or bad severity.
	 */
	public function __construct( string $scanner, string $rule, string $severity, string $title, array $evidence, ?int $asset_id = null, ?string $fix_type = null, int $reach = 1, string $status = 'open', ?int $id = null ) {
		if ( ! isset( $evidence['key'] ) || '' === (string) $evidence['key'] ) {
			throw new \InvalidArgumentException( 'Finding evidence needs a key.' );
		}
		if ( ! Severity::is_valid( $severity ) ) {
			throw new \InvalidArgumentException( 'Invalid severity.' );
		}
		$this->scanner  = $scanner;
		$this->rule     = $rule;
		$this->severity = $severity;
		$this->title    = $title;
		$this->evidence = $evidence;
		$this->asset_id = $asset_id;
		$this->fix_type = $fix_type;
		$this->reach    = max( 1, $reach );
		$this->status   = $status;
		$this->id       = $id;
	}

	/**
	 * Stable identity across scans.
	 */
	public function fingerprint(): string {
		return sha1( $this->rule . '|' . (string) $this->evidence['key'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'scanner'     => $this->scanner,
			'rule'        => $this->rule,
			'severity'    => $this->severity,
			'title'       => $this->title,
			'evidence'    => $this->evidence,
			'asset_id'    => $this->asset_id,
			'fix_type'    => $this->fix_type,
			'reach'       => $this->reach,
			'status'      => $this->status,
			'fingerprint' => $this->fingerprint(),
		);
	}

	/**
	 * @param array<string,mixed> $a Array from to_array or a DB row with decoded evidence.
	 */
	public static function from_array( array $a ): self {
		return new self(
			(string) $a['scanner'],
			(string) $a['rule'],
			(string) $a['severity'],
			(string) $a['title'],
			(array) $a['evidence'],
			isset( $a['asset_id'] ) ? (int) $a['asset_id'] : null,
			isset( $a['fix_type'] ) && '' !== $a['fix_type'] ? (string) $a['fix_type'] : null,
			(int) ( $a['reach'] ?? 1 ),
			(string) ( $a['status'] ?? 'open' ),
			isset( $a['id'] ) ? (int) $a['id'] : null
		);
	}
}
