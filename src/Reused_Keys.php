<?php
/**
 * Newer rows that took the key of a deleted row.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Finds, for rows the command deleted, a row that now exists under the same primary key, unique index or logical key.
 *
 * See docs/design.md "Conflicts". A deleted row put back beside such a row
 * would either collide with it or, where no index stops it, sit next to it:
 * WordPress reads the oldest meta row first and would show the old value,
 * and a deleted user would return beside a new account with the same login.
 * The keys are the primary key, every unique index of the table (from
 * Table_Details), and for some core tables a fixed logical key. An index
 * with a NULL in the deleted row, an empty `user_email`, and a column of a
 * kind that cannot be sent back as an exact literal skip that key: NULL
 * never collides, and for the rest the database's own duplicate key error
 * stays the safety net. Every read compares with `=` in SQL, so the
 * column's collation decides what is the same value. Rows whose primary key
 * the same entry recorded as updated or inserted are left out: the restore
 * puts them back first. Inside the restore's transaction the reads lock,
 * so that no row with such a key can be added before the COMMIT.
 *
 * Reads go per key and per 500 deleted rows. Only when one finds a newer
 * row are the rows of that group read one by one, to name the deleted row.
 *
 * @since 1.0.0
 */
final class Reused_Keys {

	/**
	 * Logical keys of core tables, by the table's name after the prefix.
	 */
	private const LOGICAL_KEYS = array(
		'postmeta'    => array( array( 'post_id', 'meta_key' ) ),
		'usermeta'    => array( array( 'user_id', 'meta_key' ) ),
		'termmeta'    => array( array( 'term_id', 'meta_key' ) ),
		'commentmeta' => array( array( 'comment_id', 'meta_key' ) ),
		'users'       => array( array( 'user_login' ), array( 'user_email' ) ),
		'terms'       => array( array( 'slug' ) ),
	);

	/**
	 * Logical key columns whose empty value identifies nothing, by the table's name after the prefix.
	 */
	private const EMPTY_IS_NO_KEY = array(
		'users' => array( 'user_email' ),
	);

	/**
	 * Column kinds that can be sent back as exact literals, as for a primary key.
	 */
	private const COMPARABLE_KINDS = array( 'integer', 'decimal', 'temporal', 'text', 'binary' );

	/**
	 * Newer rows one read may return; more refuses the undo instead of reading an unbounded result.
	 */
	private const NEWER_ROWS_LIMIT = 50000;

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
	 * The site's table prefix.
	 *
	 * @var string
	 */
	private $table_prefix;

	/**
	 * The server's lower_case_table_names.
	 *
	 * @var int
	 */
	private $lower_case_table_names;

	/**
	 * The session's character_set_results, in which values go back.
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
	 * Creates the check for one undo.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb           $database The database connection.
	 * @param Package_Queries $queries  Sends the package's queries.
	 * @param string          $table_prefix The site's table prefix.
	 * @param array           $session  `lower_case_table_names`, `character_set_results` and `max_allowed_packet` of the session.
	 */
	public function __construct( $database, Package_Queries $queries, string $table_prefix, array $session ) {
		$this->database               = $database;
		$this->queries                = $queries;
		$this->table_prefix           = $table_prefix;
		$this->lower_case_table_names = (int) $session['lower_case_table_names'];
		$this->results_charset        = (string) $session['character_set_results'];
		$this->read_room              = (int) $session['max_allowed_packet'] - Before_Image::READ_MARGIN_BYTES;
	}

	/**
	 * The keys a deleted row of a table is checked by, primary key first.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $details                Table details from Table_Details::of().
	 * @param string $table_prefix           The site's table prefix.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @return array[] Each with `kind` (Conflicts::KEY_REUSED or Conflicts::LOGICAL_KEY_REUSED), `columns`,
	 *                 `primary` (bool) and `empty_is_no_key` (columns whose empty value skips the key).
	 */
	public static function key_sets( array $details, string $table_prefix, int $lower_case_table_names ): array {
		$key_sets = array(
			array(
				'kind'            => Conflicts::KEY_REUSED,
				'columns'         => $details['primary_key'],
				'primary'         => true,
				'empty_is_no_key' => array(),
			),
		);
		foreach ( $details['unique_keys'] as $unique_columns ) {
			if ( self::comparable( $details, $unique_columns ) ) {
				$key_sets[] = array(
					'kind'            => Conflicts::KEY_REUSED,
					'columns'         => array_values( $unique_columns ),
					'primary'         => false,
					'empty_is_no_key' => array(),
				);
			}
		}
		$base_name = self::base_name( $details['name'], $table_prefix, $lower_case_table_names );
		if ( isset( self::LOGICAL_KEYS[ $base_name ] ) ) {
			foreach ( self::LOGICAL_KEYS[ $base_name ] as $logical_columns ) {
				if ( self::comparable( $details, $logical_columns ) ) {
					$key_sets[] = array(
						'kind'            => Conflicts::LOGICAL_KEY_REUSED,
						'columns'         => $logical_columns,
						'primary'         => false,
						'empty_is_no_key' => isset( self::EMPTY_IS_NO_KEY[ $base_name ] ) ? array_values( array_intersect( $logical_columns, self::EMPTY_IS_NO_KEY[ $base_name ] ) ) : array(),
					);
				}
			}
		}
		return $key_sets;
	}

	/**
	 * The deleted rows of one table that a newer row took a key of.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $quoted_table  The table, quoted and qualified.
	 * @param array    $details       Table details from Table_Details::of().
	 * @param array[]  $deleted_rows  Journal rows with operation `D`, each with `pk_json` and `before_data`.
	 * @param bool     $locking       Whether to lock what is read, inside the restore's transaction.
	 * @param callable $recorded_keys Receives pk_jsons and returns those the entry recorded as updated or inserted rows of this table.
	 * @throws RuntimeException When a read fails, a before-image cannot be decoded, or a read finds too many rows.
	 * @return array[] Each with `row` (the journal row), `kind`, `columns`, `primary` (bool) and `newer_key` (its pk_json).
	 */
	public function find( string $quoted_table, array $details, array $deleted_rows, bool $locking, callable $recorded_keys ): array {
		$key_sets = self::key_sets( $details, $this->table_prefix, $this->lower_case_table_names );
		$values   = $this->key_values( $key_sets, $deleted_rows );

		$conflicts = array();
		foreach ( $key_sets as $key_set ) {
			$candidates = array();
			foreach ( $values as $index => $row_values ) {
				if ( isset( $conflicts[ $index ] ) ) {
					continue;
				}
				$key = self::usable_key( $key_set, $row_values, $details );
				if ( null !== $key ) {
					$candidates[ $index ] = $key;
				}
			}
			foreach ( array_chunk( $candidates, Before_Image::READ_BATCH_ROWS, true ) as $group ) {
				$newer_keys = $this->newer_keys( $quoted_table, $details, $key_set['columns'], array_values( $group ), $locking, $recorded_keys );
				if ( array() === $newer_keys ) {
					continue;
				}
				foreach ( $group as $index => $key ) {
					$newer_for_row = 1 === count( $group ) ? $newer_keys : $this->newer_keys( $quoted_table, $details, $key_set['columns'], array( $key ), $locking, $recorded_keys );
					if ( array() !== $newer_for_row ) {
						$conflicts[ $index ] = array(
							'row'       => $deleted_rows[ $index ],
							'kind'      => $key_set['kind'],
							'columns'   => $key_set['columns'],
							'primary'   => $key_set['primary'],
							'newer_key' => (string) $newer_for_row[0],
						);
					}
				}
			}
		}//end foreach
		ksort( $conflicts );
		return array_values( $conflicts );
	}

	/**
	 * The values of every key column of every deleted row, decoded one row at a time.
	 *
	 * @param array[] $key_sets     The keys.
	 * @param array[] $deleted_rows Journal rows.
	 * @throws RuntimeException When a before-image cannot be decoded.
	 * @return array[] Column values by row index.
	 */
	private function key_values( array $key_sets, array $deleted_rows ): array {
		$columns = array();
		foreach ( $key_sets as $key_set ) {
			foreach ( $key_set['columns'] as $column_name ) {
				$columns[ $column_name ] = true;
			}
		}
		$values = array();
		foreach ( $deleted_rows as $index => $row ) {
			$before_row       = Row_Image::decode_before_data( (string) $row['before_data'] );
			$values[ $index ] = array();
			foreach ( array_keys( $columns ) as $column_name ) {
				$values[ $index ][ $column_name ] = array_key_exists( $column_name, $before_row ) ? $before_row[ $column_name ] : null;
			}
			unset( $before_row );
		}
		return $values;
	}

	/**
	 * The values of one key of a deleted row, or null when the key identifies nothing.
	 *
	 * @param array $key_set    The key.
	 * @param array $row_values Column values of the row.
	 * @param array $details    Table details.
	 * @return array|null
	 */
	private static function usable_key( array $key_set, array $row_values, array $details ) {
		$key = array();
		foreach ( $key_set['columns'] as $column_name ) {
			$value = $row_values[ $column_name ];
			if ( null === $value || ( '' === (string) $value && in_array( $column_name, $key_set['empty_is_no_key'], true ) ) ) {
				return null;
			}
			$key[ $column_name ] = $value;
		}
		return Key_Queries::key_is_exact( $key, $details ) ? $key : null;
	}

	/**
	 * The primary keys of rows that hold one of these keys now and that the entry did not record as updated or inserted.
	 *
	 * @param string   $quoted_table  The table.
	 * @param array    $details       Table details.
	 * @param string[] $columns       The key's columns.
	 * @param array[]  $keys          Values per deleted row, at least one.
	 * @param bool     $locking       Whether to lock.
	 * @param callable $recorded_keys Returns the pk_jsons the entry recorded as updated or inserted.
	 * @throws RuntimeException When a read fails or finds too many rows.
	 * @return string[]
	 */
	private function newer_keys( string $quoted_table, array $details, array $columns, array $keys, bool $locking, callable $recorded_keys ): array {
		$pk_jsons = array();
		foreach ( $this->read( $quoted_table, $details, $columns, $keys, $locking ) as $row ) {
			$pk_jsons[] = Row_Image::pk_json( $row, $details['primary_key'] );
		}
		if ( array() === $pk_jsons ) {
			return array();
		}
		return array_values( array_diff( $pk_jsons, $recorded_keys( $pk_jsons ) ) );
	}

	/**
	 * Reads the primary keys of the rows with these key values, in as many queries as max_allowed_packet needs.
	 *
	 * @param string   $quoted_table The table.
	 * @param array    $details      Table details.
	 * @param string[] $columns      The key's columns.
	 * @param array[]  $keys         Values per deleted row, at least one.
	 * @param bool     $locking      Whether to add FOR UPDATE.
	 * @throws RuntimeException When a read fails, finds too many rows, or the query for one key alone does not fit.
	 * @return array[]
	 */
	private function read( string $quoted_table, array $details, array $columns, array $keys, bool $locking ): array {
		$query = 'SELECT ' . implode( ', ', array_map( array( Statement::class, 'quote_identifier' ), $details['primary_key'] ) )
			. ' FROM ' . $quoted_table
			. ' WHERE ' . Key_Queries::match_condition( $this->database, $details, $columns, $keys, $this->results_charset )
			. ' LIMIT ' . ( self::NEWER_ROWS_LIMIT + 1 )
			. ( $locking ? ' FOR UPDATE' : '' );
		if ( strlen( $query ) + strlen( Journal::QUERY_MARKER ) > $this->read_room ) {
			if ( 1 === count( $keys ) ) {
				throw new RuntimeException( 'a read of the rows that hold a deleted row\'s key does not fit into max_allowed_packet' );
			}
			$half = intdiv( count( $keys ), 2 );
			return array_merge(
				$this->read( $quoted_table, $details, $columns, array_slice( $keys, 0, $half ), $locking ),
				$this->read( $quoted_table, $details, $columns, array_slice( $keys, $half ), $locking )
			);
		}
		$rows = $this->queries->read_rows( $query );
		if ( count( $rows ) > self::NEWER_ROWS_LIMIT ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( sprintf( 'more than %d rows hold the keys of deleted rows', self::NEWER_ROWS_LIMIT ) );
		}
		return $rows;
	}

	/**
	 * Whether every column exists and can be sent back as an exact literal.
	 *
	 * @param array    $details Table details.
	 * @param string[] $columns The columns.
	 * @return bool
	 */
	private static function comparable( array $details, array $columns ): bool {
		foreach ( $columns as $column_name ) {
			if ( ! isset( $details['columns'][ $column_name ] ) ) {
				return false;
			}
			$column = $details['columns'][ $column_name ];
			if ( ! in_array( $column['kind'], self::COMPARABLE_KINDS, true ) || ( 'text' === $column['kind'] && ( null === $column['character_set'] || null === $column['collation'] ) ) ) {
				return false;
			}
		}
		return array() !== $columns;
	}

	/**
	 * The table's name after the site's prefix, normalised as the server compares names, or '' when it does not start with the prefix.
	 *
	 * @param string $table_name             The table name as the server stores it.
	 * @param string $table_prefix           The site's table prefix.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @return string
	 */
	private static function base_name( string $table_name, string $table_prefix, int $lower_case_table_names ): string {
		$name   = Table_Details::normalised_name( $table_name, $lower_case_table_names );
		$prefix = Table_Details::normalised_name( $table_prefix, $lower_case_table_names );
		if ( '' !== $prefix && 0 !== strpos( $name, $prefix ) ) {
			return '';
		}
		return (string) substr( $name, strlen( $prefix ) );
	}
}
