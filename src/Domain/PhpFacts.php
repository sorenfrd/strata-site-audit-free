<?php
/**
 * Facts extracted from PHP source.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What a piece of PHP does, as seen by the AST analyzer.
 */
final class PhpFacts {
	/** @var array<int,array<string,mixed>> */
	public $hooks_added = array();
	/** @var array<int,array<string,mixed>> */
	public $hooks_removed = array();
	/** @var array<int,array<string,mixed>> */
	public $functions = array();
	/** @var array<int,array<string,mixed>> */
	public $classes = array();
	/** @var array<int,array<string,mixed>> */
	public $constants = array();
	/** @var array<int,array<string,mixed>> */
	public $shortcodes = array();
	/** @var array<int,array<string,mixed>> */
	public $enqueues = array();
	/** @var array<int,array<string,mixed>> */
	public $dequeues = array();
	/** @var array<int,array<string,mixed>> */
	public $calls = array();
	/** @var array<int,array{name:string,line:int}> Classes the code refers to, by name as written, one per occurrence. */
	public $class_refs = array();
	/** @var array<int,array<string,mixed>> */
	public $risky = array();
	/** @var array<int,array{check:string,line:int,name:string,start_line?:int,end_line?:int}> */
	public $compat = array();
	/** @var array{message:string,line:int,older_php?:bool}|null */
	public $parse_error = null;

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * @param array<string,mixed> $a From to_array.
	 */
	public static function from_array( array $a ): self {
		$f = new self();
		foreach ( get_object_vars( $f ) as $k => $unused ) {
			if ( array_key_exists( $k, $a ) ) {
				$f->$k = $a[ $k ];
			}
		}
		return $f;
	}
}
