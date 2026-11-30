<?php
/**
 * One piece of code from a code source.
 *
 * @package Strata
 */

namespace Strata\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A snippet, theme file, CSS block or HTML widget.
 */
final class CodeUnit {
	const LANGUAGES = array( 'php', 'css', 'js', 'html' );

	/** @var string */
	public $id;
	/** @var string */
	public $source;
	/** @var string */
	public $language;
	/** @var string */
	public $code;
	/** @var string */
	public $location;
	/** @var bool */
	public $enabled;
	/** @var int */
	public $priority;
	/** @var string|null */
	public $edit_url;
	/** @var string|null */
	public $file;
	/** @var bool */
	public $toggleable;
	/** @var string */
	public $label;

	/**
	 * @param string      $id         "{source}:{native_id}".
	 * @param string      $source     Adapter id.
	 * @param string      $language   php, css, js or html.
	 * @param string      $code       Code.
	 * @param string      $location   Where it runs.
	 * @param bool        $enabled    Whether it runs.
	 * @param int         $priority   Priority or load order hint.
	 * @param string|null $edit_url   Admin URL to edit.
	 * @param string|null $file       Absolute file path, for theme files.
	 * @param bool        $toggleable Whether Strata can enable or disable it.
	 * @param string      $label      Human label.
	 */
	public function __construct( string $id, string $source, string $language, string $code, string $location, bool $enabled, int $priority, ?string $edit_url, ?string $file, bool $toggleable, string $label = '' ) {
		$this->id         = $id;
		$this->source     = $source;
		$this->language   = in_array( $language, self::LANGUAGES, true ) ? $language : 'html';
		$this->code       = $code;
		$this->location   = $location;
		$this->enabled    = $enabled;
		$this->priority   = $priority;
		$this->edit_url   = $edit_url;
		$this->file       = $file;
		$this->toggleable = $toggleable;
		$this->label      = '' === $label ? $id : $label;
	}

	/**
	 * The part after "{source}:".
	 */
	public function native_id(): string {
		$pos = strpos( $this->id, ':' );
		return false === $pos ? $this->id : substr( $this->id, $pos + 1 );
	}
}
