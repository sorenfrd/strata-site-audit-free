<?php
/**
 * Finds analytics and ad tracking IDs in code.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Detects tracking tags by their ID formats.
 */
class TrackingDetector {
	const PATTERNS = array(
		'ga4'        => '/(?<![\w#-])(G-[A-Z0-9]{6,12})(?![\w-])/',
		'ua'         => '/(?<![\w-])(UA-\d{4,10}-\d{1,4})(?![\w-])/',
		'gtm'        => '/(?<![\w-])(GTM-[A-Z0-9]{4,9})(?![\w-])/',
		'meta_pixel' => '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{10,20})[\'"]/',
		'hotjar'     => '/hjid\s*:\s*(\d{4,12})/',
		'clarity'    => '/(?:clarity\.ms\/tag\/|[\'"]clarity[\'"]\s*,\s*[\'"]script[\'"]\s*,\s*[\'"])([a-z0-9]{6,20})/',
		'linkedin'   => '/_linkedin_partner_id\s*=\s*[\'"]?(\d{4,12})/',
	);

	/**
	 * Tracking tags found in the code, deduplicated, in pattern order.
	 *
	 * @param string $code Code.
	 * @return array<int,array{vendor:string,id:string}>
	 */
	public function detect( string $code ): array {
		$out  = array();
		$seen = array();
		foreach ( self::PATTERNS as $vendor => $re ) {
			if ( ! preg_match_all( $re, $code, $m ) ) {
				continue;
			}
			foreach ( $m[1] as $id ) {
				$k = $vendor . ':' . $id;
				if ( isset( $seen[ $k ] ) ) {
					continue;
				}
				$seen[ $k ] = true;
				$out[]      = array(
					'vendor' => $vendor,
					'id'     => $id,
				);
			}
		}
		return $out;
	}
}
