<?php
/**
 * Code source that leaves out files over a size cap.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A code source that does not list files over a size cap as units. Such a file is never read, so a scan that
 * reports something as unused from what the units name must know it exists: the media scan holds back
 * "unused" while a stylesheet was left out.
 */
interface OversizedCodeSource {
	/**
	 * Labels of the files of one language that are too large to be units, without reading them.
	 *
	 * @param string $language php, css or js.
	 * @return string[]
	 */
	public function oversized( string $language ): array;
}
