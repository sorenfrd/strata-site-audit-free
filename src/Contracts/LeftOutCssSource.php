<?php
/**
 * Code source that leaves out stylesheets it could still hand over.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A code source that does not list some of its stylesheets as units though the site may serve them (a theme's
 * minified files, and its files past the cap on the number of files). Such a file is not analysed as CSS. The
 * media scan still searches it for url() references, since a file named only there is in use; it reads the
 * file through get_unit() with the id given here.
 */
interface LeftOutCssSource {
	/**
	 * The stylesheets left out as units, without reading them.
	 *
	 * @return array<int, array{id:string, label:string, bytes:int}> The id get_unit() takes, the name for a
	 *         person, and the size on disk.
	 */
	public function left_out_css(): array;
}
