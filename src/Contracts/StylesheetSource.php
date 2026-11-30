<?php
/**
 * Code source that can list every stylesheet it holds.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A code source whose stylesheets are files the site may serve (a theme's CSS files), whether or not each is
 * a unit. The check made before a media file is trashed or deleted reads them through get_unit(), so a file
 * named only by a url() in one of them is kept.
 */
interface StylesheetSource {
	/**
	 * Every stylesheet of the source, without reading any: one walk of its folders, sizes only, no query.
	 *
	 * get_unit() hands a file over as it is on disk, so its code is `bytes` long: a shorter one was not read.
	 * What the source will not read (a folder or a link that leaves it) is listed too, with `refused` set, so
	 * that "not listed" never stands for "names no file".
	 *
	 * @return array<int, array{id:string, label:string, bytes:int, unit:bool, refused?:bool}> The id get_unit()
	 *         takes, the name for a person, the size on disk, whether list_units() yields the file, and
	 *         whether the source refuses to read it.
	 */
	public function stylesheets(): array;
}
