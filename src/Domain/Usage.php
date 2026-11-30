<?php
/**
 * Where an asset is used.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Links an asset to the object that uses it.
 */
final class Usage {
	/** @var int */
	public $asset_id;
	/** @var string */
	public $object_type;
	/** @var int */
	public $object_id;
	/** @var array<string,mixed> */
	public $context;

	/**
	 * @param int                 $asset_id    Asset row id.
	 * @param string              $object_type post, template, css_source, kit.
	 * @param int                 $object_id   Object id.
	 * @param array<string,mixed> $context     Extra data such as node id.
	 */
	public function __construct( int $asset_id, string $object_type, int $object_id, array $context = array() ) {
		$this->asset_id    = $asset_id;
		$this->object_type = $object_type;
		$this->object_id   = $object_id;
		$this->context     = $context;
	}
}
