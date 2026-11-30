<?php
/**
 * Everything a scanner needs during a scan.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Features;
use Strata\Core\Settings;
use Strata\Repository\AssetRepository;
use Strata\Repository\FindingRepository;
use Strata\Repository\LinkRepository;
use Strata\Repository\QueueRepository;

/**
 * Scan-scoped service bag passed to scanners.
 */
final class ScanContext {
	/** @var int */
	private $scan_id;
	/** @var Settings */
	private $settings;
	/** @var Features */
	private $features;
	/** @var QueueRepository */
	private $queue;
	/** @var AssetRepository */
	private $assets;
	/** @var FindingRepository */
	private $findings;
	/** @var LinkRepository */
	private $links;
	/** @var array<string,int> */
	private $inherited = array();
	/** @var array<string,string> */
	private $source_status = array();
	/** @var float|null */
	private $deadline = null;
	/** @var bool */
	private $must_progress = true;
	/** @var array<string,string> */
	private $incomplete = array();
	/** @var array<string,array{0:string,1:string}> */
	private $declared = array();

	/**
	 * A module's own word that its results are incomplete: it finished, but part of what it reads could not
	 * be read, so it left out what it would report as unused and keeps its own record of that part. Its
	 * results still become the current ones (that record must be the one readers see), but nothing it no
	 * longer reports counts as resolved.
	 */
	const UNREAD = 'unread';

	/**
	 * A module's own word that it did not run its check in this scan. Its earlier results stay current.
	 */
	const SKIPPED = 'skipped';

	/**
	 * @param int               $scan_id  Scan.
	 * @param Settings          $settings Settings.
	 * @param Features          $features Features.
	 * @param QueueRepository   $queue    Queue.
	 * @param AssetRepository   $assets   Assets.
	 * @param FindingRepository $findings Findings.
	 * @param LinkRepository    $links    Links.
	 */
	public function __construct( int $scan_id, Settings $settings, Features $features, QueueRepository $queue, AssetRepository $assets, FindingRepository $findings, LinkRepository $links ) {
		$this->scan_id  = $scan_id;
		$this->settings = $settings;
		$this->features = $features;
		$this->queue    = $queue;
		$this->assets   = $assets;
		$this->findings = $findings;
		$this->links    = $links;
	}

	/** Scan id. */
	public function scan_id(): int {
		return $this->scan_id;
	}

	/**
	 * Sets the scans that hold results of modules this scan does not run, for modules that read them.
	 *
	 * @param array<string,int> $inherited Module id to scan id.
	 */
	public function inherit( array $inherited ): void {
		$this->inherited = $inherited;
	}

	/**
	 * The scan to read a module's results from: this scan when it runs the module (or nothing is
	 * inherited for it), otherwise the scan that holds that module's latest results.
	 *
	 * @param string $module Module id.
	 */
	public function scan_for( string $module ): int {
		return $this->inherited[ $module ] ?? $this->scan_id;
	}

	/** Settings. */
	public function settings(): Settings {
		return $this->settings;
	}

	/** Features. */
	public function features(): Features {
		return $this->features;
	}

	/** Queue. */
	public function queue(): QueueRepository {
		return $this->queue;
	}

	/** Assets. */
	public function assets(): AssetRepository {
		return $this->assets;
	}

	/** Findings. */
	public function findings(): FindingRepository {
		return $this->findings;
	}

	/** Links. */
	public function links(): LinkRepository {
		return $this->links;
	}

	/**
	 * Sets when the current batch should stop, as a microtime(true) value. Null means no limit.
	 *
	 * @param float|null $deadline Deadline.
	 */
	public function set_deadline( ?float $deadline ): void {
		$this->deadline = $deadline;
	}

	/**
	 * When the current batch should stop, as a microtime(true) value, or null when there is no limit.
	 */
	public function deadline(): ?float {
		return $this->deadline;
	}

	/**
	 * Sets whether the current batch must finish something even past its deadline: true until the runner has
	 * counted a finished item in this request, so a request never ends with nothing done.
	 *
	 * @param bool $must Whether progress is required.
	 */
	public function set_must_progress( bool $must ): void {
		$this->must_progress = $must;
	}

	/**
	 * Whether the current batch must finish at least one item, even past its deadline.
	 */
	public function must_progress(): bool {
		return $this->must_progress;
	}

	/**
	 * Sets the modules of this scan that did not read everything they should have. The runner keeps this
	 * current while the scan runs.
	 *
	 * @param array<string,string> $incomplete Module id to a short reason.
	 */
	public function set_incomplete( array $incomplete ): void {
		$this->incomplete = $incomplete;
	}

	/**
	 * Why a module's results in this scan are incomplete, or null when they are complete as far as the scan
	 * knows: one of its items was dropped, one of its steps failed, or a module it reads from is incomplete.
	 * A module asks this before it reports that something is unused or not found.
	 *
	 * @param string $module Module id.
	 */
	public function incomplete( string $module ): ?string {
		return $this->incomplete[ $module ] ?? null;
	}

	/**
	 * Lets a module say that its own results in this scan are incomplete. The runner records it with the
	 * scan (the same record a dropped item or a failed step gets); the first word for a module stays.
	 *
	 * @param string $module Module id.
	 * @param string $reason self::UNREAD or self::SKIPPED.
	 * @param string $why    For self::SKIPPED: why, translated, as a short phrase with no full stop.
	 */
	public function declare_incomplete( string $module, string $reason, string $why = '' ): void {
		if ( ! isset( $this->declared[ $module ] ) ) {
			$this->declared[ $module ] = array( self::UNREAD === $reason ? self::UNREAD : self::SKIPPED, $why );
		}
	}

	/**
	 * What modules said through declare_incomplete(): module id to reason and why.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function declared_incomplete(): array {
		return $this->declared;
	}

	/**
	 * Records a source's readability, e.g. 'ok' or 'unreadable: reason'. The runner persists these into scan progress.
	 *
	 * @param string $source Source id.
	 * @param string $status Status text.
	 */
	public function set_source_status( string $source, string $status ): void {
		$this->source_status[ $source ] = $status;
	}

	/**
	 * Recorded source statuses.
	 *
	 * @return array<string,string>
	 */
	public function source_statuses(): array {
		return $this->source_status;
	}

	/**
	 * Adds a finding to this scan.
	 *
	 * @param Finding $f Finding.
	 */
	public function report( Finding $f ): int {
		return $this->findings->add( $this->scan_id, $f );
	}
}
