<?php
/**
 * One CSS declaration under one selector.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Selector plus one declaration, with the lines to delete to remove the declaration or its whole rule.
 */
final class CssRule {
	/** @var string */
	public $selector;
	/** @var string */
	public $property;
	/** @var string */
	public $value;
	/** @var bool */
	public $important;
	/** @var int[] */
	public $specificity;
	/** @var string */
	public $media;
	/** @var int */
	public $line;
	/** @var string */
	public $source;
	/** @var int First line of the whole rule to delete (the rule, or an at-rule holding only it); 0 when it shares a line. */
	public $block_start = 0;
	/** @var int Last line of the whole rule to delete; 0 when it shares a line. */
	public $block_end = 0;
	/** @var int First line of this declaration alone; 0 when it shares a line with other code. */
	public $decl_start = 0;
	/** @var int Last line of this declaration alone; 0 when it shares a line with other code. */
	public $decl_end = 0;
	/** @var int Line the rule's selector starts on: tells the rules of one unit apart. */
	public $rule_line = 0;
	/** @var int Selectors in the rule. */
	public $selectors = 1;
	/** @var int Declarations in the rule. */
	public $declarations = 1;
	/** @var bool Whether the rule holds nested rules, which the analysis leaves out. */
	public $nested = false;

	/**
	 * @param string $selector    Selector.
	 * @param string $property    Property.
	 * @param string $value       Value without !important.
	 * @param bool   $important   Has !important.
	 * @param int[]  $specificity [ids, classes, elements].
	 * @param string $media       Media query or ''.
	 * @param int    $line        Line.
	 * @param string $source      Code unit id.
	 */
	public function __construct( string $selector, string $property, string $value, bool $important, array $specificity, string $media, int $line, string $source ) {
		$this->selector    = $selector;
		$this->property    = $property;
		$this->value       = $value;
		$this->important   = $important;
		$this->specificity = $specificity;
		$this->media       = $media;
		$this->line        = $line;
		$this->source      = $source;
	}
}
