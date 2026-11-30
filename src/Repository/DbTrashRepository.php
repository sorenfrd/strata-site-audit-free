<?php
/**
 * What the Database screen took out of the site and can put back.
 *
 * @package Strata
 */

namespace Strata\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; values are prepared, the table name is Strata's own.

/**
 * Rows of the database trash: one option, one table, the events of one hook, or one autoload flag.
 */
class DbTrashRepository extends BaseRepository {
	/**
	 * Adds an entry and returns its id.
	 *
	 * @param string              $kind    option, table, cron or autoload.
	 * @param string              $name    What it is called.
	 * @param string              $owner   The plugin it was put down to, or ''.
	 * @param array<string,mixed> $payload What is needed to put it back.
	 * @param int                 $bytes   Its size.
	 * @param int                 $user_id Who moved it.
	 */
	public function add( string $kind, string $name, string $owner, array $payload, int $bytes, int $user_id ): int {
		// The checked insert: an id is returned only for a row that was written.
		return $this->insert(
			'db_trash',
			array(
				'kind'       => $kind,
				'name'       => $name,
				'owner'      => $owner,
				'payload'    => $this->enc( $payload ),
				'bytes'      => max( 0, $bytes ),
				'user_id'    => $user_id,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Replaces what an entry holds.
	 *
	 * @param int                 $id      Entry.
	 * @param array<string,mixed> $payload New payload.
	 */
	public function set_payload( int $id, array $payload ): void {
		$this->db()->update( $this->t( 'db_trash' ), array( 'payload' => $this->enc( $payload ) ), array( 'id' => $id ) );
	}

	/**
	 * One entry with its payload, or null.
	 *
	 * @param int $id Entry.
	 * @return array{id:int,kind:string,name:string,owner:string,payload:array<string,mixed>,bytes:int,user_id:int,created_at:string}|null
	 */
	public function get( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t( 'db_trash' )} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? self::shape( $row, $this->dec( (string) $row['payload'] ) ) : null;
	}

	/**
	 * A page of entries, newest first, without their payloads (an option's value can be megabytes).
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function page( int $page, int $per_page ): array {
		$per_page = max( 1, min( 200, $per_page ) );
		$offset   = max( 0, ( $page - 1 ) * $per_page );
		$rows     = (array) $this->db()->get_results( "SELECT id, kind, name, owner, bytes, user_id, created_at FROM {$this->t( 'db_trash' )} ORDER BY id DESC LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset, ARRAY_A );
		$items    = array();
		foreach ( $rows as $row ) {
			$items[] = self::shape( $row, array() );
		}
		return array(
			'items' => $items,
			'total' => (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t( 'db_trash' )}" ),
		);
	}

	/**
	 * Whether an entry of this kind and name is in the trash.
	 *
	 * @param string $kind Kind.
	 * @param string $name Name.
	 */
	public function holds( string $kind, string $name ): bool {
		return null !== $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t( 'db_trash' )} WHERE kind = %s AND name = %s LIMIT 1", $kind, $name ) );
	}

	/**
	 * Removes an entry.
	 *
	 * @param int $id Entry.
	 */
	public function delete( int $id ): void {
		$this->db()->delete( $this->t( 'db_trash' ), array( 'id' => $id ) );
	}

	/**
	 * A row as the callers read it.
	 *
	 * @param array<string,mixed> $row     Row.
	 * @param array<string,mixed> $payload Decoded payload.
	 * @return array{id:int,kind:string,name:string,owner:string,payload:array<string,mixed>,bytes:int,user_id:int,created_at:string}
	 */
	private static function shape( array $row, array $payload ): array {
		return array(
			'id'         => (int) $row['id'],
			'kind'       => (string) $row['kind'],
			'name'       => (string) $row['name'],
			'owner'      => (string) $row['owner'],
			'payload'    => $payload,
			'bytes'      => (int) $row['bytes'],
			'user_id'    => (int) $row['user_id'],
			'created_at' => (string) $row['created_at'],
		);
	}
}
