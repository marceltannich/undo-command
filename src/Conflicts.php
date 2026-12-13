<?php
/**
 * Conflict detection before an undo.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Compares the current state of recorded rows with the state the command left.
 *
 * See docs/design.md "Conflicts". Each updated or inserted row is read by
 * primary key with the column list of the after-image and hashed with the
 * same function, so any change to any column counts. A deleted row
 * conflicts when a newer row holds its primary key, a unique index or a
 * logical key (Reused_Keys). The reads are bounded as the after-image
 * reads are: per 500 keys, one read of the keys that exist and their size,
 * then the rows in groups of at most 8 MB and 50,000 values, under the
 * memory guard. Inside the restore's transaction the reads lock the rows
 * (`FOR UPDATE`), so that nothing can change them between the check and
 * the write. A key that does not exist is locked as well under
 * REPEATABLE-READ and SERIALIZABLE, so that no row with it can be inserted
 * before the COMMIT; under other isolation levels it is not, which is why
 * Restore_Session refuses them before anything is written.
 *
 * @since 1.0.0
 */
final class Conflicts {

	/**
	 * A row the command updated or inserted has changed since.
	 *
	 * @since 1.0.0
	 */
	const CHANGED = 'changed';

	/**
	 * A row the command updated or inserted is gone.
	 *
	 * @since 1.0.0
	 */
	const DELETED = 'deleted';

	/**
	 * A row the command deleted has a row with its primary key or a unique index again.
	 *
	 * @since 1.0.0
	 */
	const KEY_REUSED = 'key_reused';

	/**
	 * A row the command deleted has a row with its logical key again, in a core table without a unique index on it.
	 *
	 * @since 1.0.0
	 */
	const LOGICAL_KEY_REUSED = 'logical_key_reused';

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * Sends the package's queries.
	 *
	 * @var Package_Queries
	 */
	private $queries;

	/**
	 * The memory guard.
	 *
	 * @var Recording_Limits
	 */
	private $limits;

	/**
	 * The session's character_set_results, in which keys go back.
	 *
	 * @var string
	 */
	private $results_charset;

	/**
	 * The longest read the package sends: max_allowed_packet less a margin.
	 *
	 * @var int
	 */
	private $read_room;

	/**
	 * Finds newer rows under the keys of deleted rows.
	 *
	 * @var Reused_Keys
	 */
	private $reused_keys;

	/**
	 * Creates the conflict check for a connection.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb            $database           The database connection.
	 * @param Package_Queries  $queries            Sends the package's queries.
	 * @param Recording_Limits $limits             The memory guard.
	 * @param string           $results_charset    The session's character_set_results.
	 * @param int              $max_allowed_packet The session's max_allowed_packet.
	 * @param Reused_Keys      $reused_keys        Finds newer rows under the keys of deleted rows.
	 */
	public function __construct( $database, Package_Queries $queries, Recording_Limits $limits, string $results_charset, int $max_allowed_packet, Reused_Keys $reused_keys ) {
		$this->database        = $database;
		$this->queries         = $queries;
		$this->limits          = $limits;
		$this->results_charset = $results_charset;
		$this->read_room       = $max_allowed_packet - Before_Image::READ_MARGIN_BYTES;
		$this->reused_keys     = $reused_keys;
	}

	/**
	 * The conflict of one row, or '' when it can be restored.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $operation    The recorded operation: `U`, `D` or `I`.
	 * @param string|null $after_hash   The recorded after-hash, null for a deleted row.
	 * @param string|null $current_hash The hash of the row now, null when it does not exist.
	 * @return string CHANGED, DELETED, KEY_REUSED or ''.
	 */
	public static function classify( string $operation, $after_hash, $current_hash ): string {
		if ( 'D' === $operation ) {
			return null === $current_hash ? '' : self::KEY_REUSED;
		}
		if ( null === $current_hash ) {
			return self::DELETED;
		}
		return null !== $after_hash && hash_equals( (string) $after_hash, (string) $current_hash ) ? '' : self::CHANGED;
	}

	/**
	 * What a conflict means, for the line that names the row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $kind CHANGED, DELETED, KEY_REUSED or LOGICAL_KEY_REUSED.
	 * @return string
	 */
	public static function describe( string $kind ): string {
		switch ( $kind ) {
			case self::DELETED:
				return 'deleted after the command';
			case self::KEY_REUSED:
				return 'a row with this key was added after the command';
			case self::LOGICAL_KEY_REUSED:
				return 'logical key reused: a row with the same logical key was added after the command';
			default:
				return 'changed after the command';
		}
	}

	/**
	 * What a conflict found by find() means, naming the newer row for a reused unique index or logical key.
	 *
	 * @since 1.0.0
	 *
	 * @param array $conflict A conflict from find().
	 * @return string
	 */
	public static function describe_conflict( array $conflict ): string {
		if ( in_array( $conflict['kind'], array( self::KEY_REUSED, self::LOGICAL_KEY_REUSED ), true ) && empty( $conflict['primary'] ) && isset( $conflict['newer_key'], $conflict['columns'] ) ) {
			return sprintf(
				'%s: row %s, added after the command, has the same %s',
				self::LOGICAL_KEY_REUSED === $conflict['kind'] ? 'logical key reused' : 'key reused',
				$conflict['newer_key'],
				implode( ', ', array_map( 'strval', $conflict['columns'] ) )
			);
		}
		return self::describe( (string) $conflict['kind'] );
	}

	/**
	 * The conflicts among rows of one table.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $quoted_table  The table, quoted and qualified.
	 * @param array    $details       Table details from Table_Details::of().
	 * @param array[]  $rows          Journal rows of this table, each with `operation`, `pk_json`, `after_hash` and `before_data`.
	 * @param bool     $locking       Whether to lock the rows read, inside the restore's transaction.
	 * @param callable $recorded_keys Receives pk_jsons and returns those the entry recorded as updated or inserted rows of this table.
	 * @throws RuntimeException When a read fails or the memory guard stops it.
	 * @return array[] Each with `row` (the journal row) and `kind`; a reused key also with `columns`, `primary` and `newer_key`.
	 */
	public function find( string $quoted_table, array $details, array $rows, bool $locking, callable $recorded_keys ): array {
		$kept_rows    = array();
		$deleted_rows = array();
		foreach ( $rows as $row ) {
			if ( 'D' === (string) $row['operation'] ) {
				$deleted_rows[] = $row;
			} else {
				$kept_rows[] = $row;
			}
		}

		$conflicts = array();
		if ( array() !== $kept_rows ) {
			$current = $this->current_hashes( $quoted_table, $details, array_column( $kept_rows, 'pk_json' ), $locking );
			foreach ( $kept_rows as $row ) {
				$kind = self::classify( (string) $row['operation'], $row['after_hash'], isset( $current[ $row['pk_json'] ] ) ? $current[ $row['pk_json'] ] : null );
				if ( '' !== $kind ) {
					$conflicts[] = array(
						'row'  => $row,
						'kind' => $kind,
					);
				}
			}
		}
		if ( array() !== $deleted_rows ) {
			$conflicts = array_merge( $conflicts, $this->reused_keys->find( $quoted_table, $details, $deleted_rows, $locking, $recorded_keys ) );
		}
		return $conflicts;
	}

	/**
	 * The after-hash function applied to the rows that exist now, by pk_json; a missing key has no entry.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $quoted_table The table, quoted and qualified.
	 * @param array    $details      Table details from Table_Details::of().
	 * @param string[] $pk_jsons     The keys.
	 * @param bool     $locking      Whether to lock the rows and keys read.
	 * @throws RuntimeException When a read fails or the memory guard stops it.
	 * @return string[]
	 */
	public function current_hashes( string $quoted_table, array $details, array $pk_jsons, bool $locking ): array {
		$size_alias = Key_Queries::row_bytes_alias( $details );
		$hashes     = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $pk_jsons ) ) ), Before_Image::READ_BATCH_ROWS ) as $batch ) {
			$keys = array();
			foreach ( $batch as $pk_json ) {
				$keys[ $pk_json ] = Row_Image::pk_values( $pk_json );
			}
			$sizes = array();
			foreach ( $this->read( $quoted_table, $details, array_values( $keys ), 'bytes', $locking ) as $key_row ) {
				$sizes[ Row_Image::pk_json( Key_Queries::key_values( $key_row, $details ), $details['primary_key'] ) ] = (int) $key_row[ $size_alias ];
			}

			$group       = array();
			$group_bytes = 0;
			foreach ( $sizes as $pk_json => $row_bytes ) {
				if ( ! isset( $keys[ $pk_json ] ) ) {
					continue;
				}
				if ( Before_Image::group_is_full( $group, $group_bytes, $row_bytes, $details ) ) {
					$this->hash_group( $quoted_table, $details, $group, $group_bytes, $locking, $hashes );
					$group       = array();
					$group_bytes = 0;
				}
				$group[ $pk_json ] = $keys[ $pk_json ];
				$group_bytes      += $row_bytes;
			}
			if ( array() !== $group ) {
				$this->hash_group( $quoted_table, $details, $group, $group_bytes, $locking, $hashes );
			}
		}//end foreach
		return $hashes;
	}

	/**
	 * Reads one group of rows and hashes each.
	 *
	 * @param string  $quoted_table The table.
	 * @param array   $details      Table details.
	 * @param array[] $group        Key values by pk_json.
	 * @param int     $group_bytes  The estimated size of the group.
	 * @param bool    $locking      Whether to lock the rows.
	 * @param array   $hashes       Hashes by pk_json, filled here.
	 * @throws RuntimeException When the memory guard stops the read or the read fails.
	 */
	private function hash_group( string $quoted_table, array $details, array $group, int $group_bytes, bool $locking, array &$hashes ) {
		if ( $this->limits->memory_would_be_close( Before_Image::fetch_memory( $details, count( $group ), $group_bytes ) ) ) {
			throw new RuntimeException( "PHP's memory limit is too close to read the current rows" );
		}
		foreach ( $this->read( $quoted_table, $details, array_values( $group ), 'row', $locking ) as $row ) {
			$hashes[ Row_Image::pk_json( $row, $details['primary_key'] ) ] = Row_Image::after_hash( $row );
		}
	}

	/**
	 * Reads rows by key, in as many queries as max_allowed_packet needs.
	 *
	 * Every read inside the transaction locks: a plain read there would see
	 * the transaction's snapshot, which can be older than the locked rows.
	 *
	 * @param string  $quoted_table The table.
	 * @param array   $details      Table details.
	 * @param array[] $keys         Key values per row, at least one.
	 * @param string  $select       `bytes` or `row`, see Key_Queries::by_key_query().
	 * @param bool    $locking      Whether to add FOR UPDATE.
	 * @throws RuntimeException When a read fails, or the query for one key alone does not fit.
	 * @return array[]
	 */
	private function read( string $quoted_table, array $details, array $keys, string $select, bool $locking ): array {
		$query = Key_Queries::by_key_query( $this->database, $quoted_table, $details, $keys, $select, $this->results_charset ) . ( $locking ? ' FOR UPDATE' : '' );
		if ( strlen( $query ) + strlen( Journal::QUERY_MARKER ) <= $this->read_room ) {
			return $this->queries->read_rows( $query );
		}
		if ( 1 === count( $keys ) ) {
			throw new RuntimeException( 'a row read by key does not fit into max_allowed_packet' );
		}
		$half = intdiv( count( $keys ), 2 );
		return array_merge(
			$this->read( $quoted_table, $details, array_slice( $keys, 0, $half ), $select, $locking ),
			$this->read( $quoted_table, $details, array_slice( $keys, $half ), $select, $locking )
		);
	}
}
