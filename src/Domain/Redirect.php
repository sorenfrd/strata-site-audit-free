<?php
/**
 * A redirect rule from any redirect source.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Normalized redirect rule.
 */
final class Redirect {
	/** @var string */
	public $from;
	/** @var string */
	public $to;
	/** @var int */
	public $code;
	/** @var bool */
	public $regex;
	/** @var string */
	public $source;
	/** @var string */
	public $native_id;
	/** @var bool */
	public $enabled;
	/** @var string|null */
	public $edit_url;

	/**
	 * @param string      $from      Source path or pattern.
	 * @param string      $to        Target URL.
	 * @param int         $code      HTTP code.
	 * @param bool        $regex     Whether from is a regex.
	 * @param string      $source    Adapter id.
	 * @param string      $native_id Id inside its source.
	 * @param bool        $enabled   Whether active.
	 * @param string|null $edit_url  Admin URL.
	 */
	public function __construct( string $from, string $to, int $code, bool $regex, string $source, string $native_id, bool $enabled, ?string $edit_url ) {
		$this->from      = $from;
		$this->to        = $to;
		$this->code      = $code;
		$this->regex     = $regex;
		$this->source    = $source;
		$this->native_id = $native_id;
		$this->enabled   = $enabled;
		$this->edit_url  = $edit_url;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
