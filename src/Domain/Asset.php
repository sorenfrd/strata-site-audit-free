<?php
/**
 * Anything Strata inventories.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * An inventoried item: widget type, template, global, code unit, CSS rule, block and so on.
 */
final class Asset {
	const KINDS = array( 'widget_type', 'template', 'popup', 'global_color', 'global_font', 'custom_html', 'code_unit', 'code_source', 'css_rules', 'block', 'reusable_block', 'redirect', 'link', 'media', 'sitemap', 'page', 'page_issue' );

	/** @var string */
	public $kind;
	/** @var string */
	public $source;
	/** @var string */
	public $key;
	/** @var string */
	public $label;
	/** @var array<string,mixed> */
	public $meta;
	/** @var int|null */
	public $id;

	/**
	 * @param string              $kind   One of KINDS.
	 * @param string              $source Source id.
	 * @param string              $key    Stable key.
	 * @param string              $label  Human label.
	 * @param array<string,mixed> $meta   Extra data.
	 * @param int|null            $id     Row id.
	 */
	public function __construct( string $kind, string $source, string $key, string $label, array $meta = array(), ?int $id = null ) {
		$this->kind   = $kind;
		$this->source = $source;
		$this->key    = $key;
		$this->label  = $label;
		$this->meta   = $meta;
		$this->id     = $id;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'id'     => $this->id,
			'kind'   => $this->kind,
			'source' => $this->source,
			'key'    => $this->key,
			'label'  => $this->label,
			'meta'   => $this->meta,
		);
	}
}
