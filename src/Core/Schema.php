<?php
/**
 * Custom table definitions.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Table names and CREATE statements for dbDelta.
 */
final class Schema {
	const VERSION = '11';
	const TABLES  = array( 'scans', 'queue', 'assets', 'usages', 'links', 'findings', 'actions', 'redirects', 'hits_404', 'samples', 'db_trash' );

	/**
	 * Full prefixed table name.
	 *
	 * @param string $short Short name from TABLES.
	 */
	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'strata_' . $short;
	}

	/**
	 * CREATE TABLE statements in dbDelta format.
	 *
	 * @return string[]
	 */
	public static function sql(): array {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$t = array();
		foreach ( self::TABLES as $short ) {
			$t[ $short ] = self::table( $short );
		}
		return array(
			"CREATE TABLE {$t['scans']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(32) NOT NULL DEFAULT 'full',
  modules text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  progress longtext NOT NULL,
  sources longtext NOT NULL,
  error text NULL,
  created_at datetime NOT NULL,
  started_at datetime NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;",
			"CREATE TABLE {$t['queue']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  scanner varchar(64) NOT NULL,
  payload longtext NOT NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY scan_scanner (scan_id,scanner),
  KEY next_item (scan_id,scanner,attempts,id)
) $c;",
			"CREATE TABLE {$t['assets']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  kind varchar(32) NOT NULL,
  source varchar(64) NOT NULL,
  asset_key varchar(191) NOT NULL,
  label varchar(255) NOT NULL DEFAULT '',
  meta longtext NOT NULL,
  hash char(40) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY scan_kind_key (scan_id,kind,asset_key),
  UNIQUE KEY scan_hash (scan_id,hash)
) $c;",
			"CREATE TABLE {$t['usages']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  asset_id bigint(20) unsigned NOT NULL,
  object_type varchar(32) NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  context longtext NOT NULL,
  ctx_hash char(32) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY asset_id (asset_id),
  KEY scan_id (scan_id),
  UNIQUE KEY scan_usage (scan_id,asset_id,object_type,object_id,ctx_hash)
) $c;",
			"CREATE TABLE {$t['links']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  url text NOT NULL,
  url_hash char(40) NOT NULL,
  internal tinyint(1) NOT NULL DEFAULT 1,
  status int(11) NULL,
  final_url text NULL,
  hops longtext NOT NULL,
  content_type varchar(100) NULL,
  error text NULL,
  found_on longtext NOT NULL,
  found_count int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY scan_url (scan_id,url_hash),
  KEY scan_status (scan_id,status),
  KEY scan_internal (scan_id,internal)
) $c;",
			"CREATE TABLE {$t['findings']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  scanner varchar(64) NOT NULL,
  rule varchar(64) NOT NULL,
  severity varchar(10) NOT NULL,
  title text NOT NULL,
  evidence longtext NOT NULL,
  asset_id bigint(20) unsigned NULL,
  fix_type varchar(32) NULL,
  status varchar(10) NOT NULL DEFAULT 'open',
  reach int(11) NOT NULL DEFAULT 1,
  fingerprint char(40) NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY scan_fingerprint (scan_id,fingerprint),
  KEY scan_scanner (scan_id,scanner),
  KEY fingerprint (fingerprint),
  KEY scan_status (scan_id,status)
) $c;",
			// batch_undone (schema 11): each batch and its changes not undone are counted from this key alone, without
			// reading the rows, where the Undo copies are.
			"CREATE TABLE {$t['actions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  fix_type varchar(32) NOT NULL,
  target varchar(255) NOT NULL DEFAULT '',
  snapshot longtext NOT NULL,
  result text NOT NULL,
  finding_id bigint(20) unsigned NULL,
  undone_at datetime NULL,
  batch_id varchar(36) NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY batch_id (batch_id),
  KEY batch_undone (batch_id,undone_at)
) $c;",
			"CREATE TABLE {$t['redirects']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_path varchar(255) NOT NULL,
  target text NOT NULL,
  code smallint(5) unsigned NOT NULL DEFAULT 301,
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY source_path (source_path(191))
) $c;",
			"CREATE TABLE {$t['hits_404']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path varchar(255) NOT NULL,
  path_hash char(40) NOT NULL,
  referrer varchar(255) NOT NULL DEFAULT '',
  count bigint(20) unsigned NOT NULL DEFAULT 1,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY last_seen (last_seen)
) $c;",
			"CREATE TABLE {$t['samples']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  url text NOT NULL,
  sample_key char(40) NOT NULL,
  page_index longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY scan_key (scan_id,sample_key)
) $c;",
			// What the Database screen took out of the site and can put back (schema 10): an option with its
			// value, the events of a scheduled hook, a table under the name it was given, or the autoload flag
			// an option had.
			"CREATE TABLE {$t['db_trash']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(12) NOT NULL,
  name varchar(191) NOT NULL,
  owner varchar(191) NOT NULL DEFAULT '',
  payload longtext NOT NULL,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY kind_name (kind,name)
) $c;",
		);
	}
}
