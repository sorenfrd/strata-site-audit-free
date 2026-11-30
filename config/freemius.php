<?php
/**
 * Freemius product credentials. Fill these in from the Freemius dashboard
 * (Settings > Keys) to turn on licensing, checkout and Pro updates.
 * While they are empty, Strata runs as the free edition and never contacts Freemius. They are filled in now; the free
 * edition's SDK build (produced by Freemius) carries the same keys with is_premium set to false.
 *
 * @package Strata
 */

defined( 'ABSPATH' ) || exit;

return array(
	'id'         => '40562',
	'public_key' => 'pk_ca1f2b3d1b76759b305d7023ab65b',
	'slug'       => 'strata-site-audit',
);
