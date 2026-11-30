<?php
/**
 * Free and Pro feature gate.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Answers which features and limits apply to this install.
 */
final class Features {
	const FREE_CRAWL_LIMIT = 500;

	/**
	 * Pages a Pro crawl reads when no number is set. Before 1.2.0 it had no end, so a calendar or a filter that
	 * links to itself could keep a crawl going for hours.
	 */
	const PRO_CRAWL_CAP = 20000;

	const FREE_KEEP_SCANS = 2;

	/** @var callable */
	private $is_pro;

	/**
	 * @param callable $is_pro Returns true when a valid Pro license is active.
	 */
	public function __construct( callable $is_pro ) {
		$this->is_pro = $is_pro;
	}

	/**
	 * Whether Pro features are available.
	 */
	public function is_pro(): bool {
		return (bool) ( $this->is_pro )();
	}

	/**
	 * Effective internal crawl limit for a configured value (0 or less means as many as the plan allows: PRO_CRAWL_CAP on Pro, 500 on Free). A number entered on Pro is used as it is.
	 *
	 * @param int $configured Configured limit.
	 */
	public function crawl_limit( int $configured ): int {
		if ( $this->is_pro() ) {
			return $configured <= 0 ? self::PRO_CRAWL_CAP : $configured;
		}
		return $configured <= 0 ? self::FREE_CRAWL_LIMIT : min( self::FREE_CRAWL_LIMIT, $configured );
	}

	/**
	 * How many finished scans to keep: the latest plus one previous on Free, the configured count on Pro.
	 *
	 * @param int $configured Configured keep_scans.
	 */
	public function keep_scans( int $configured ): int {
		if ( $this->is_pro() ) {
			return max( 1, $configured );
		}
		return self::FREE_KEEP_SCANS;
	}
}
