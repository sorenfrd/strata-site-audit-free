<?php
/**
 * A node in a page builder document tree.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Builder-agnostic document node.
 */
final class Node {
	/** @var string */
	public $id;
	/** @var string */
	public $el_type;
	/** @var string|null */
	public $widget;
	/** @var array<string,mixed> */
	public $settings;
	/** @var Node[] */
	public $children;

	/**
	 * @param string              $id       Node id.
	 * @param string              $el_type  document, section, column, container, widget or block.
	 * @param string|null         $widget   Widget or block name.
	 * @param array<string,mixed> $settings Settings or block attributes.
	 * @param Node[]              $children Children.
	 */
	public function __construct( string $id, string $el_type, ?string $widget, array $settings, array $children ) {
		$this->id       = $id;
		$this->el_type  = $el_type;
		$this->widget   = $widget;
		$this->settings = $settings;
		$this->children = $children;
	}

	/**
	 * Visits this node and all descendants depth-first.
	 *
	 * @param callable $fn Receives each Node.
	 */
	public function walk( callable $fn ): void {
		$fn( $this );
		foreach ( $this->children as $child ) {
			$child->walk( $fn );
		}
	}
}
