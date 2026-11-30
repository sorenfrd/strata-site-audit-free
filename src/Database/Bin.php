<?php
/**
 * Moves database leftovers to Strata's trash, puts them back, and deletes them for good.
 *
 * @package Strata
 */

namespace Strata\Database;

use Strata\Repository\ActionRepository;
use Strata\Repository\DbTrashRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the site's own tables; values are prepared, a table name is written only after safe_name() and a look at the live table list.

/**
 * The trash of the Database screen. Moving something here takes it out of the site in a way that can be taken
 * back: an option is kept with its value, the events of a hook with their times, a table is renamed and never
 * dropped, and an autoload flag is remembered. Only "delete for good" destroys anything.
 *
 * Every write looks at the site again first: what is moved must still be a leftover now.
 * Every action writes one Activity entry, which has no Undo: putting back is done from the trash.
 */
class Bin {
	/** Activity type of everything the Database screen does. */
	const TYPE = 'database';

	/** Kinds of entries. */
	const KINDS = array( 'option', 'table', 'cron', 'autoload' );

	/** What a renamed table is called: this, then the id of its trash entry, after the site prefix. */
	const TABLE_LEAD = 'strata_bin_';

	/** @var DbTrashRepository */
	private $trash;
	/** @var ActionRepository */
	private $actions;
	/** @var Leftovers */
	private $leftovers;

	/**
	 * @param DbTrashRepository $trash     Trash rows.
	 * @param ActionRepository  $actions   Activity log.
	 * @param Leftovers|null    $leftovers Reader; the site's own when null.
	 */
	public function __construct( DbTrashRepository $trash, ActionRepository $actions, ?Leftovers $leftovers = null ) {
		$this->trash     = $trash;
		$this->actions   = $actions;
		$this->leftovers = $leftovers ?? new Leftovers();
	}

	/**
	 * Moves one leftover to the trash.
	 *
	 * @param string $kind option, table or cron.
	 * @param string $name Option name, full table name or hook.
	 * @return array{ok:bool,message:string,id?:int}
	 */
	public function move( string $kind, string $name ): array {
		switch ( $kind ) {
			case 'option':
				return $this->move_option( $name );
			case 'table':
				return $this->move_table( $name );
			case 'cron':
				return $this->move_events( $name );
		}
		return self::no( __( 'Strata does not know what this is, so nothing was changed.', 'strata-site-audit' ) );
	}

	/**
	 * Takes an option out of the site and keeps its name, value and autoload flag.
	 *
	 * @param string $name Option name.
	 * @return array{ok:bool,message:string,id?:int}
	 */
	private function move_option( string $name ): array {
		global $wpdb;
		$listed = $this->leftovers->option( $name );
		if ( null === $listed ) {
			return self::no( __( 'This option is not a leftover any more: its plugin is installed, or the option is gone. Nothing was changed.', 'strata-site-audit' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return self::no( __( 'This option is gone already.', 'strata-site-audit' ) );
		}
		$id = $this->trash->add(
			'option',
			$name,
			$listed['owner'],
			array(
				// Kept as the database holds it, base64 so no byte of a serialized value is changed on the way.
				'value'    => base64_encode( (string) $row['option_value'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage of raw bytes.
				'autoload' => (string) $row['autoload'],
			),
			strlen( (string) $row['option_value'] ),
			get_current_user_id()
		);
		if ( $id <= 0 ) {
			return self::no( __( 'The trash could not be written, so the option was left where it is.', 'strata-site-audit' ) );
		}
		if ( ! $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ) ) {
			$this->trash->delete( $id );
			return self::no( __( 'The database did not remove the option, so it was left where it is.', 'strata-site-audit' ) );
		}
		self::forget_option( $name );
		/* translators: %s: option name. */
		return $this->done( $id, sprintf( __( 'Moved the option %s to the trash.', 'strata-site-audit' ), $name ), 'trashed', 'option', $name, $listed['bytes'] );
	}

	/**
	 * Renames a table out of the way. It is not dropped.
	 *
	 * @param string $name Full table name.
	 * @return array{ok:bool,message:string,id?:int}
	 */
	private function move_table( string $name ): array {
		global $wpdb;
		if ( self::network_blocked() ) {
			return self::no( self::network_message() );
		}
		$listed = null;
		foreach ( $this->leftovers->tables() as $table ) {
			if ( $table['name'] === $name ) {
				$listed = $table;
				break;
			}
		}
		if ( null === $listed || ! Leftovers::safe_name( $name ) ) {
			return self::no( __( 'This table is not a leftover any more: its plugin is installed, or the table is gone. Nothing was changed.', 'strata-site-audit' ) );
		}
		if ( ! $listed['known'] ) {
			$refusal = self::in_use( $listed['bare'], true ) ?? self::written_lately( $name );
			if ( null !== $refusal ) {
				return self::no( $refusal );
			}
		}
		$id = $this->trash->add( 'table', $name, $listed['owner'], array( 'from' => $name ), (int) ( $listed['bytes'] ?? 0 ), get_current_user_id() );
		if ( $id <= 0 ) {
			return self::no( __( 'The trash could not be written, so the table was left where it is.', 'strata-site-audit' ) );
		}
		$to = $wpdb->prefix . self::TABLE_LEAD . $id;
		if ( ! self::rename( $name, $to ) ) {
			$this->trash->delete( $id );
			return self::no( __( 'The database did not rename the table, so it was left where it is.', 'strata-site-audit' ) );
		}
		$this->trash->set_payload(
			$id,
			array(
				'from' => $name,
				'to'   => $to,
			)
		);
		/* translators: %s: table name. */
		return $this->done( $id, sprintf( __( 'Moved the table %s to the trash.', 'strata-site-audit' ), $name ), 'trashed', 'table', $name, (int) ( $listed['bytes'] ?? 0 ) );
	}

	/**
	 * Takes every event of a hook off the schedule and keeps when each was due.
	 *
	 * @param string $hook Hook.
	 * @return array{ok:bool,message:string,id?:int}
	 */
	private function move_events( string $hook ): array {
		$listed = null;
		foreach ( $this->leftovers->events() as $event ) {
			if ( $event['hook'] === $hook ) {
				$listed = $event;
				break;
			}
		}
		if ( null === $listed ) {
			return self::no( __( 'This scheduled event is not a leftover any more: something listens to it now, or it is gone. Nothing was changed.', 'strata-site-audit' ) );
		}
		if ( ! $listed['known'] ) {
			$refusal = self::in_use( $hook, false );
			if ( null !== $refusal ) {
				return self::no( $refusal );
			}
		}
		list( , $kept ) = self::without( $hook );
		if ( array() === $kept ) {
			return self::no( __( 'This scheduled event is gone already.', 'strata-site-audit' ) );
		}
		// Serialized and base64, as an option is: an argument that is an object comes back as that object.
		$raw = base64_encode( serialize( $kept ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- storage of the schedule as WordPress holds it.
		$id  = $this->trash->add( 'cron', $hook, $listed['owner'], array( 'events_raw' => $raw ), strlen( $raw ), get_current_user_id() );
		if ( $id <= 0 ) {
			return self::no( __( 'The trash could not be written, so the event was left on the schedule.', 'strata-site-audit' ) );
		}
		// The schedule is read again just before it is written, so an event another request added meanwhile stays.
		list( $cron ) = self::without( $hook );
		if ( true !== _set_cron_array( $cron ) ) {
			$this->trash->delete( $id );
			return self::no( __( 'WordPress did not save the schedule, so the event was left on it.', 'strata-site-audit' ) );
		}
		$bytes = strlen( $raw );
		/* translators: %s: hook name. */
		return $this->done( $id, sprintf( __( 'Moved the scheduled event %s to the trash.', 'strata-site-audit' ), $hook ), 'trashed', 'cron', $hook, $bytes );
	}

	/**
	 * Stops an option from loading on every request and remembers the flag it had. The option stays.
	 *
	 * @param string $name Option name.
	 * @return array{ok:bool,message:string,id?:int}
	 */
	public function stop_autoload( string $name ): array {
		global $wpdb;
		$owner = Leftovers::ours( $name ) ? null : $this->leftovers->owners()->of_option( $name );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
		if ( null === $owner || ! is_array( $row ) || ! Leftovers::autoloads( (string) $row['autoload'] ) ) {
			return self::no( __( 'This option does not autoload now, or Strata cannot tell whose it is. Nothing was changed.', 'strata-site-audit' ) );
		}
		$id = $this->trash->add( 'autoload', $name, $owner['name'], array( 'was' => (string) $row['autoload'] ), (int) $row['bytes'], get_current_user_id() );
		if ( $id <= 0 || ! wp_set_option_autoload( $name, false ) ) {
			if ( $id > 0 ) {
				$this->trash->delete( $id );
			}
			return self::no( __( 'WordPress did not change the option, so it still autoloads.', 'strata-site-audit' ) );
		}
		/* translators: %s: option name. */
		return $this->done( $id, sprintf( __( 'The option %s no longer loads on every page.', 'strata-site-audit' ), $name ), 'autoload-off', 'autoload', $name, (int) $row['bytes'] );
	}

	/**
	 * Puts an entry back where it was.
	 *
	 * @param int $id Trash entry.
	 * @return array{ok:bool,message:string}
	 */
	public function restore( int $id ): array {
		global $wpdb;
		$entry = $this->trash->get( $id );
		if ( null === $entry ) {
			return self::no( __( 'This is not in the trash any more.', 'strata-site-audit' ) );
		}
		$name = $entry['name'];
		$data = $entry['payload'];
		if ( 'table' === $entry['kind'] && self::network_blocked() ) {
			return self::no( self::network_message() );
		}
		switch ( $entry['kind'] ) {
			case 'option':
				if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) {
					return self::no( __( 'An option of this name exists again, so the one in the trash was not put back over it.', 'strata-site-audit' ) );
				}
				$value = base64_decode( (string) ( $data['value'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage of raw bytes.
				$put   = false === $value ? false : $wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => $name,
						'option_value' => $value,
						'autoload'     => (string) ( $data['autoload'] ?? 'no' ),
					)
				);
				if ( ! $put ) {
					return self::no( __( 'The database did not take the option back, so it is still in the trash.', 'strata-site-audit' ) );
				}
				self::forget_option( $name );
				break;
			case 'table':
				$from = (string) ( $data['from'] ?? '' );
				// The name the trash gave it follows from the entry, also when the note of it was not saved.
				$to = $wpdb->prefix . self::TABLE_LEAD . $id;
				if ( ! Leftovers::safe_name( $from ) || ! Leftovers::safe_name( $to ) || ! self::exists( $to ) ) {
					return self::no( __( 'The table is not where the trash left it, so it could not be put back.', 'strata-site-audit' ) );
				}
				if ( self::exists( $from ) ) {
					return self::no( __( 'A table of this name exists again, so the one in the trash was not put back over it.', 'strata-site-audit' ) );
				}
				if ( ! self::rename( $to, $from ) ) {
					return self::no( __( 'The database did not rename the table back, so it is still in the trash.', 'strata-site-audit' ) );
				}
				break;
			case 'cron':
				$events = isset( $data['events_raw'] ) ? @unserialize( (string) base64_decode( (string) $data['events_raw'], true ) ) : ( $data['events'] ?? array() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions -- the schedule as Strata stored it.
				if ( ! is_array( $events ) ) {
					return self::no( __( 'Strata could not read what it kept of this event, so nothing was changed.', 'strata-site-audit' ) );
				}
				list( $cron, $now ) = self::without( $name );
				if ( array() !== $now ) {
					// Its plugin is back and scheduled it again: adding the old times would run the job twice.
					return self::no( __( 'This event is on the schedule again, so the one in the trash was not added to it.', 'strata-site-audit' ) );
				}
				foreach ( $events as $time => $at ) {
					foreach ( (array) $at as $key => $event ) {
						$cron[ (int) $time ][ $name ][ $key ] = $event;
					}
				}
				ksort( $cron );
				if ( true !== _set_cron_array( $cron ) ) {
					return self::no( __( 'WordPress did not save the schedule, so the event is still in the trash.', 'strata-site-audit' ) );
				}
				break;
			case 'autoload':
				if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) {
					// The option is gone: there is nothing to load, and the entry has nothing left to say.
					break;
				}
				// The value it had, when WordPress still knows it as one that loads; "on" otherwise.
				$was = (string) ( $data['was'] ?? '' );
				if ( Leftovers::autoloads( $was ) ) {
					$wpdb->update( $wpdb->options, array( 'autoload' => $was ), array( 'option_name' => $name ) );
					self::forget_option( $name );
				} else {
					wp_set_option_autoload( $name, true );
				}
				break;
			default:
				return self::no( __( 'Strata does not know what this is, so nothing was changed.', 'strata-site-audit' ) );
		}
		$this->trash->delete( $id );
		/* translators: %s: option, table or hook name. */
		$message = 'autoload' === $entry['kind'] ? __( 'The option %s loads on every page again.', 'strata-site-audit' ) : __( 'Put %s back.', 'strata-site-audit' );
		$this->log( 'restored', $entry['kind'], $name, $entry['bytes'], sprintf( $message, $name ) );
		return array(
			'ok'      => true,
			'message' => sprintf( $message, $name ),
		);
	}

	/**
	 * Deletes an entry for good. This is the only step that destroys anything: the option's value and the
	 * events are gone with the entry, and a table is dropped.
	 *
	 * @param int $id Trash entry.
	 * @return array{ok:bool,message:string}
	 */
	public function delete( int $id ): array {
		global $wpdb;
		$entry = $this->trash->get( $id );
		if ( null === $entry ) {
			return self::no( __( 'This is not in the trash any more.', 'strata-site-audit' ) );
		}
		if ( 'table' === $entry['kind'] ) {
			if ( self::network_blocked() ) {
				return self::no( self::network_message() );
			}
			// Only a table Strata renamed itself is ever dropped: the name this entry's own id makes.
			$to = $wpdb->prefix . self::TABLE_LEAD . $id;
			if ( ! Leftovers::safe_name( $to ) ) {
				return self::no( __( 'The table is not where the trash left it, so nothing was deleted.', 'strata-site-audit' ) );
			}
			if ( self::exists( $to ) ) {
				$wpdb->query( "DROP TABLE `{$to}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the person asked for this table to be deleted for good.
				if ( self::exists( $to ) ) {
					return self::no( __( 'The database did not delete the table, so it is still in the trash.', 'strata-site-audit' ) );
				}
			}
		}
		$this->trash->delete( $id );
		/* translators: %s: option, table or hook name. */
		$message = sprintf( 'autoload' === $entry['kind'] ? __( 'Forgot the earlier setting of %s.', 'strata-site-audit' ) : __( 'Deleted %s for good.', 'strata-site-audit' ), $entry['name'] );
		$this->log( 'deleted', $entry['kind'], $entry['name'], $entry['bytes'], $message );
		return array(
			'ok'      => true,
			'message' => $message,
		);
	}

	/**
	 * Drops every table the trash renamed, for uninstall: with Strata gone nothing could put them back.
	 */
	public static function drop_renamed(): void {
		global $wpdb;
		$lead = $wpdb->prefix . self::TABLE_LEAD;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $lead ) . '%' ) ) as $table ) {
			$table = (string) $table;
			if ( 0 === strpos( $table, $lead ) && ctype_digit( substr( $table, strlen( $lead ) ) ) && Leftovers::safe_name( $table ) ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall.
			}
		}
	}

	/**
	 * Whether this person may not touch tables: on a network a table can belong to more than one site.
	 */
	private static function network_blocked(): bool {
		return is_multisite() && ! current_user_can( 'manage_network' );
	}

	/**
	 * Why a table was left alone on a network.
	 */
	private static function network_message(): string {
		return __( 'On a network a table can belong to more than one site, so only someone who manages the network can move it, put it back or delete it.', 'strata-site-audit' );
	}

	/**
	 * The schedule without a hook, and the events of that hook by time, read now.
	 *
	 * @param string $hook Hook name.
	 * @return array{0: array<int|string, mixed>, 1: array<int|string, mixed>}
	 */
	private static function without( string $hook ): array {
		$cron = (array) _get_cron_array();
		$kept = array();
		foreach ( $cron as $time => $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
				$kept[ $time ] = $hooks[ $hook ];
				unset( $cron[ $time ][ $hook ] );
				if ( array() === $cron[ $time ] ) {
					unset( $cron[ $time ] );
				}
			}
		}
		return array( $cron, $kept );
	}

	/**
	 * Why something of an unknown owner is left alone: the code that runs on the site names it, or could not
	 * all be read. Null when no active code names it.
	 *
	 * @param string $name  Table name without the prefix, or hook name.
	 * @param bool   $table Whether it is a table.
	 */
	private static function in_use( string $name, bool $table ): ?string {
		$where = InUse::where( $name );
		if ( null === $where ) {
			return __( 'Strata could not read all the code that runs on this site to see whether something uses this, so it was left where it is.', 'strata-site-audit' );
		}
		if ( '' === $where ) {
			return null;
		}
		return $table
			/* translators: %s: plugin or theme folder name. */
			? sprintf( __( 'The code of %s, which is active, names this table, so it is in use. Nothing was changed.', 'strata-site-audit' ), $where )
			/* translators: %s: plugin or theme folder name. */
			: sprintf( __( 'The code of %s, which is active, names this event, so it is in use. Nothing was changed.', 'strata-site-audit' ), $where );
	}

	/**
	 * Why a table of an unknown owner is left alone: the database says rows of it changed in the last 30 days.
	 * Null when it does not say so (not every database keeps the time).
	 *
	 * @param string $table Table name.
	 */
	private static function written_lately( string $table ): ?string {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$at    = $wpdb->get_var( $wpdb->prepare( 'SELECT UPDATE_TIME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		$wpdb->suppress_errors( $quiet );
		$wpdb->last_error = '';
		$time             = is_string( $at ) && '' !== $at ? strtotime( $at ) : false;
		if ( false === $time || $time < time() - 30 * DAY_IN_SECONDS ) {
			return null;
		}
		return __( 'Rows of this table changed in the last 30 days, so something still writes to it. Nothing was changed.', 'strata-site-audit' );
	}

	/**
	 * Whether a table exists now.
	 *
	 * @param string $table Table name.
	 * @phpstan-impure
	 */
	private static function exists( string $table ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * Renames a table. Both names are plain (safe_name()) before they are written.
	 *
	 * @param string $from Name now.
	 * @param string $to   New name.
	 */
	private static function rename( string $from, string $to ): bool {
		global $wpdb;
		if ( ! Leftovers::safe_name( $from ) || ! Leftovers::safe_name( $to ) || ! self::exists( $from ) || self::exists( $to ) ) {
			return false;
		}
		$wpdb->query( "ALTER TABLE `{$from}` RENAME TO `{$to}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- a rename, which can be taken back.
		return self::exists( $to ) && ! self::exists( $from );
	}

	/**
	 * Has WordPress read the option from the database the next time it is asked for.
	 *
	 * @param string $name Option name.
	 */
	private static function forget_option( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * A refusal.
	 *
	 * @param string $message Why.
	 * @return array{ok:bool,message:string}
	 */
	private static function no( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	/**
	 * The answer of a move that went through, with its Activity entry.
	 *
	 * @param int    $id      Trash entry.
	 * @param string $message Message.
	 * @param string $event   What happened.
	 * @param string $kind    Kind.
	 * @param string $name    Name.
	 * @param int    $bytes   Size.
	 * @return array{ok:bool,message:string,id:int}
	 */
	private function done( int $id, string $message, string $event, string $kind, string $name, int $bytes ): array {
		$this->log( $event, $kind, $name, $bytes, $message );
		return array(
			'ok'      => true,
			'message' => $message,
			'id'      => $id,
		);
	}

	/**
	 * Writes the Activity entry of one action: who, what, and how much.
	 *
	 * @param string $event   trashed, restored, deleted or autoload-off.
	 * @param string $kind    Kind.
	 * @param string $name    Name.
	 * @param int    $bytes   Size.
	 * @param string $message Message.
	 */
	private function log( string $event, string $kind, string $name, int $bytes, string $message ): void {
		$this->actions->log(
			get_current_user_id(),
			self::TYPE,
			$name,
			array(
				'event' => $event,
				'kind'  => $kind,
				'name'  => $name,
				'bytes' => $bytes,
			),
			$message,
			null
		);
	}
}
