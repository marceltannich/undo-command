<?php
/**
 * What the recorder needs to know about a table before it reads rows of it.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Reads the details of docs/design.md "Table details" once per table per command.
 *
 * The primary key and unique keys with SHOW KEYS, and which index a column
 * prefix; the columns with their type, length, character set, whether
 * `SELECT *` returns them and whether they are AUTO_INCREMENT; triggers per
 * event; and
 * foreign keys of other tables that cascade from this one, per event, from
 * information_schema. Tables are keyed by their name as the server compares
 * it (`lower_case_table_names`). The database user may not see every trigger
 * and foreign key; those are not detected.
 *
 * @since 0.1.0
 */
final class Table_Details {

	/**
	 * Foreign key actions that make the server write rows of another table.
	 */
	private const WRITING_ACTIONS = array( 'CASCADE', 'SET NULL', 'SET DEFAULT' );

	/**
	 * How many rows a lookup may return; every package SELECT names its limit, so that `sql_select_limit` cannot cut it.
	 */
	private const LOOKUP_ROWS = 100000;

	/**
	 * Column kinds by DATA_TYPE. A primary key column must be of one of these
	 * kinds except `float`, `timestamp` and `other`: the package compares and
	 * orders keys on the server, and only these types compare as printed.
	 */
	private const KINDS = array(
		'tinyint'    => 'integer',
		'smallint'   => 'integer',
		'mediumint'  => 'integer',
		'int'        => 'integer',
		'integer'    => 'integer',
		'bigint'     => 'integer',
		'decimal'    => 'decimal',
		'numeric'    => 'decimal',
		'date'       => 'temporal',
		'datetime'   => 'temporal',
		'char'       => 'text',
		'varchar'    => 'text',
		'tinytext'   => 'text',
		'text'       => 'text',
		'mediumtext' => 'text',
		'longtext'   => 'text',
		'binary'     => 'binary',
		'varbinary'  => 'binary',
		'tinyblob'   => 'binary',
		'blob'       => 'binary',
		'mediumblob' => 'binary',
		'longblob'   => 'binary',
		'float'      => 'float',
		'double'     => 'float',
		'real'       => 'float',
		'timestamp'  => 'timestamp',
	);

	/**
	 * Column kinds a primary key may use.
	 */
	private const KEY_KINDS = array( 'integer', 'decimal', 'temporal', 'text', 'binary' );

	/** @var \wpdb */
	private $database;

	/** @var Package_Queries */
	private $queries;

	/**
	 * Details read so far, keyed by normalised table name.
	 *
	 * @var array[]
	 */
	private $details = array();

	/**
	 * Creates the reader for a connection.
	 *
	 * @since 0.1.0
	 *
	 * @param \wpdb           $database The database connection.
	 * @param Package_Queries $queries  Sends the package's queries.
	 */
	public function __construct( $database, Package_Queries $queries ) {
		$this->database = $database;
		$this->queries  = $queries;
	}

	/**
	 * A table name as the server compares it: as written with lower_case_table_names 0, lower case with 1 or 2.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table_name             The table name.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @return string
	 */
	public static function normalised_name( string $table_name, int $lower_case_table_names ): string {
		return 0 === $lower_case_table_names ? $table_name : strtolower( $table_name );
	}

	/**
	 * Picks the table names that the server treats as $table_name.
	 *
	 * With lower_case_table_names 0 the server compares names exactly; with
	 * 1 or 2 it ignores case.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $table_name             The name to look for.
	 * @param string[] $candidate_names        Names of existing tables.
	 * @param int      $lower_case_table_names The server's lower_case_table_names.
	 * @return string[] The matching names, in the order given.
	 */
	public static function matching_names( string $table_name, array $candidate_names, int $lower_case_table_names ): array {
		$matching_names = array();
		foreach ( $candidate_names as $candidate_name ) {
			$matches = 0 === $lower_case_table_names
				? $candidate_name === $table_name
				: strtolower( $candidate_name ) === strtolower( $table_name );
			if ( $matches ) {
				$matching_names[] = $candidate_name;
			}
		}

		return $matching_names;
	}

	/**
	 * The details of a table, read once per command.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table_name             The table name as the statement writes it.
	 * @param string $database_name          The entry's database.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When a lookup fails or the table cannot be found exactly once.
	 * @throws \InvalidArgumentException When Statement::quote_identifier() refuses a name.
	 * @return array `name` (as the server stores it), `key` (normalised name), `temporary` (a temporary
	 *               table shadows it), `primary_key` (column names in key order), `primary_key_prefixed`,
	 *               `unique_keys` (lists of column names), `unique_key_prefixes` (whether each indexes a
	 *               column prefix), `columns` (name => `kind`, `type` (DATA_TYPE), `unsigned`, `zerofill`, `max_length`
	 *               (characters, or null), `character_set` and `collation` (string or null), `invisible`,
	 *               `generated`, `on_update`, `auto_increment` (bool)) in server order, `triggers` and
	 *               `cascades` (events `UPDATE`, `DELETE`, `INSERT` that fire one, as keys).
	 */
	public function of( string $table_name, string $database_name, int $lower_case_table_names ): array {
		$key = self::normalised_name( $table_name, $lower_case_table_names );
		if ( ! isset( $this->details[ $key ] ) ) {
			$this->details[ $key ] = $this->read( $table_name, $database_name, $lower_case_table_names );
		}

		return $this->details[ $key ];
	}

	/**
	 * The reason a write of these events gets from the table's details, or ''.
	 *
	 * An update has the event `UPDATE`, a delete `DELETE`, an insert
	 * `INSERT`, and an upsert both `INSERT` and `UPDATE`, because it may do
	 * either. No foreign key action fires on `INSERT`.
	 *
	 * @since 0.1.0
	 *
	 * @param array           $details What of() returned.
	 * @param string|string[] $events  `UPDATE`, `DELETE`, `INSERT`, or a list of them.
	 * @return string `no_primary_key`, `unsupported_statement`, `trigger`, `foreign_key` or ''.
	 */
	public static function reason_for( array $details, $events ): string {
		if ( array() === $details['primary_key'] ) {
			return 'no_primary_key';
		}
		if ( '' !== self::unsupported_because( $details ) ) {
			return Statement::REASON_UNSUPPORTED_STATEMENT;
		}
		foreach ( (array) $events as $event ) {
			if ( isset( $details['triggers'][ $event ] ) ) {
				return 'trigger';
			}
		}
		foreach ( (array) $events as $event ) {
			if ( isset( $details['cascades'][ $event ] ) ) {
				return 'foreign_key';
			}
		}

		return '';
	}

	/**
	 * Why the package cannot record rows of a table exactly, or ''. Names no value.
	 *
	 * A temporary table shadows the real one; a primary key column of a type
	 * that does not compare as printed, or one the server changes by itself;
	 * an invisible column, which `SELECT *` leaves out and WordPress never uses.
	 *
	 * @since 0.1.0
	 *
	 * @param array $details What of() returned.
	 * @return string
	 */
	public static function unsupported_because( array $details ): string {
		if ( $details['temporary'] ) {
			return 'a temporary table has its name';
		}
		foreach ( $details['primary_key'] as $column_name ) {
			$column = isset( $details['columns'][ $column_name ] ) ? $details['columns'][ $column_name ] : null;
			if ( null === $column || ! in_array( $column['kind'], self::KEY_KINDS, true ) ) {
				return 'a primary key column has a type the package cannot compare exactly';
			}
			if ( $column['generated'] || $column['on_update'] || $column['invisible'] ) {
				return 'the server can change a primary key column by itself';
			}
		}
		foreach ( $details['columns'] as $column ) {
			if ( $column['invisible'] ) {
				return 'the table has an invisible column';
			}
		}
		return '';
	}

	/**
	 * Whether a table has an ENUM or SET column, whose text can read the same for two stored values.
	 *
	 * An ENUM's error value (index 0) reads as '' like an empty-string
	 * member; a SET's empty-string member reads as '' like the empty set.
	 *
	 * @since 0.1.0
	 *
	 * @param array $details What of() returned.
	 * @return bool
	 */
	public static function has_enum_or_set_column( array $details ): bool {
		foreach ( $details['columns'] as $column ) {
			if ( 'enum' === $column['type'] || 'set' === $column['type'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a table has a TIMESTAMP column, whose printed value depends on the session time zone.
	 *
	 * @since 0.1.0
	 *
	 * @param array $details What of() returned.
	 * @return bool
	 */
	public static function has_timestamp_column( array $details ): bool {
		foreach ( $details['columns'] as $column ) {
			if ( 'timestamp' === $column['kind'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads the details of one table.
	 *
	 * @param string $table_name             The table name as written.
	 * @param string $database_name          The entry's database.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When a lookup fails or the table cannot be found exactly once.
	 */
	private function read( string $table_name, string $database_name, int $lower_case_table_names ): array {
		$column_rows  = $this->rows(
			$this->database->prepare(
				'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, CHARACTER_SET_NAME AS character_set, COLLATION_NAME AS collation_name, DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, CHARACTER_MAXIMUM_LENGTH AS max_length, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND ' . self::table_name_condition( $lower_case_table_names ) . ' ORDER BY TABLE_NAME, ORDINAL_POSITION LIMIT %d',
				$database_name,
				1 === $lower_case_table_names ? strtolower( $table_name ) : $table_name,
				self::LOOKUP_ROWS
			)
		);
		$stored_names = array_values( array_unique( array_map( 'strval', array_column( $column_rows, 'table_name' ) ) ) );
		$matching     = self::matching_names( $table_name, $stored_names, $lower_case_table_names );
		if ( 1 !== count( $matching ) ) {
			throw new RuntimeException( sprintf( '%d tables match the name', count( $matching ) ) );
		}
		$stored_name = $matching[0];

		$columns = array();
		foreach ( $column_rows as $column_row ) {
			if ( $stored_name !== (string) $column_row['table_name'] ) {
				continue;
			}
			$data_type = strtolower( (string) $column_row['data_type'] );
			$extra     = (string) $column_row['extra'];
			$columns[ (string) $column_row['column_name'] ] = array(
				'kind'           => isset( self::KINDS[ $data_type ] ) ? self::KINDS[ $data_type ] : 'other',
				'type'           => $data_type,
				'unsigned'       => false !== stripos( (string) $column_row['column_type'], 'unsigned' ),
				'zerofill'       => false !== stripos( (string) $column_row['column_type'], 'zerofill' ),
				'max_length'     => null === $column_row['max_length'] ? null : (int) $column_row['max_length'],
				'character_set'  => null === $column_row['character_set'] ? null : strtolower( (string) $column_row['character_set'] ),
				'collation'      => null === $column_row['collation_name'] ? null : strtolower( (string) $column_row['collation_name'] ),
				'invisible'      => false !== stripos( $extra, 'INVISIBLE' ),
				'generated'      => 1 === preg_match( '/\b(?:VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', $extra ),
				'on_update'      => false !== stripos( $extra, 'on update' ),
				'auto_increment' => false !== stripos( $extra, 'auto_increment' ),
			);
		}

		list( $primary_key, $unique_keys, $prefixed_keys ) = $this->keys( $stored_name, $database_name );

		$triggers = array();
		foreach ( $this->rows(
			$this->database->prepare(
				'SELECT EVENT_OBJECT_TABLE AS table_name, EVENT_MANIPULATION AS event FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = %s AND EVENT_OBJECT_TABLE = %s LIMIT %d',
				$database_name,
				$stored_name,
				self::LOOKUP_ROWS
			)
		) as $trigger_row ) {
			if ( $stored_name === (string) $trigger_row['table_name'] ) {
				$triggers[ strtoupper( (string) $trigger_row['event'] ) ] = true;
			}
		}

		$cascades = array();
		foreach ( $this->rows(
			$this->database->prepare(
				'SELECT REFERENCED_TABLE_NAME AS table_name, UPDATE_RULE AS update_rule, DELETE_RULE AS delete_rule FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = %s AND REFERENCED_TABLE_NAME = %s LIMIT %d',
				$database_name,
				$stored_name,
				self::LOOKUP_ROWS
			)
		) as $foreign_key_row ) {
			if ( $stored_name !== (string) $foreign_key_row['table_name'] ) {
				continue;
			}
			if ( in_array( strtoupper( (string) $foreign_key_row['update_rule'] ), self::WRITING_ACTIONS, true ) ) {
				$cascades['UPDATE'] = true;
			}
			if ( in_array( strtoupper( (string) $foreign_key_row['delete_rule'] ), self::WRITING_ACTIONS, true ) ) {
				$cascades['DELETE'] = true;
			}
		}

		// SHOW CREATE TABLE describes the table a statement reaches, so it shows a temporary table that shadows the name.
		$create_rows = $this->rows( 'SHOW CREATE TABLE ' . Key_Queries::qualified_table( $database_name, $stored_name ) );
		$create_text = isset( $create_rows[0]['Create Table'] ) ? (string) $create_rows[0]['Create Table'] : '';

		return array(
			'name'                 => $stored_name,
			'key'                  => self::normalised_name( $stored_name, $lower_case_table_names ),
			'temporary'            => 0 === stripos( ltrim( $create_text ), 'CREATE TEMPORARY TABLE' ),
			'primary_key'          => $primary_key,
			'primary_key_prefixed' => isset( $prefixed_keys['PRIMARY'] ),
			'unique_keys'          => array_values( $unique_keys ),
			'unique_key_prefixes'  => array_values(
				array_map(
					static function ( $key_name ) use ( $prefixed_keys ) {
						return isset( $prefixed_keys[ $key_name ] );
					},
					array_keys( $unique_keys )
				)
			),
			'columns'              => $columns,
			'triggers'             => $triggers,
			'cascades'             => $cascades,
		);
	}

	/**
	 * How the columns lookup finds a table by name, as the server compares names.
	 *
	 * With lower_case_table_names 0 names compare exactly, with 1 they are
	 * stored in lower case, so the name is lowered and compared exactly; only
	 * with 2, where they are stored as written and compared in lower case,
	 * LOWER() is needed, which keeps information_schema from using its index.
	 *
	 * @return string A condition with one placeholder for the name.
	 */
	private static function table_name_condition( int $lower_case_table_names ): string {
		return 2 === $lower_case_table_names ? 'LOWER(TABLE_NAME) = LOWER(%s)' : 'TABLE_NAME = %s';
	}

	/**
	 * The primary key and the unique keys of a table, from SHOW KEYS.
	 *
	 * @param string $stored_name   The table name as the server stores it.
	 * @param string $database_name The entry's database.
	 * @throws RuntimeException When the lookup fails.
	 * @return array The primary key columns in key order, the other unique keys as lists of columns by key
	 *               name, and the names of the unique keys that index a column prefix, as keys.
	 */
	private function keys( string $stored_name, string $database_name ): array {
		$key_rows = $this->rows( 'SHOW KEYS FROM ' . Key_Queries::qualified_table( $database_name, $stored_name ) );

		$keys     = array();
		$prefixed = array();
		foreach ( $key_rows as $key_row ) {
			if ( '0' !== (string) $key_row['Non_unique'] ) {
				continue;
			}
			$keys[ (string) $key_row['Key_name'] ][ (int) $key_row['Seq_in_index'] ] = (string) $key_row['Column_name'];
			if ( isset( $key_row['Sub_part'] ) && null !== $key_row['Sub_part'] && '' !== (string) $key_row['Sub_part'] ) {
				$prefixed[ (string) $key_row['Key_name'] ] = true;
			}
		}
		foreach ( $keys as $key_name => $key_columns ) {
			ksort( $key_columns );
			$keys[ $key_name ] = array_values( $key_columns );
		}

		$primary_key = isset( $keys['PRIMARY'] ) ? $keys['PRIMARY'] : array();
		unset( $keys['PRIMARY'] );

		return array( $primary_key, $keys, $prefixed );
	}

	/**
	 * Runs one lookup as a package query and fails instead of returning a partial answer.
	 *
	 * @param string $query The query, prepared, without the package marker.
	 * @throws RuntimeException With the error number when the query failed.
	 */
	private function rows( string $query ): array {
		return $this->queries->run(
			function () use ( $query ) {
				$this->database->flush();
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller, or identifiers quoted by the helper.
				$rows = $this->database->get_results( $this->queries->text( $query . Journal::QUERY_MARKER ), 'ARRAY_A' );
				if ( '' !== trim( (string) $this->database->last_error ) || ! is_array( $rows ) ) {
					// The server's message can quote a name; the number says enough.
					throw new RuntimeException( sprintf( 'a table lookup failed (MySQL error %d)', Database_State::last_error_number( $this->database ) ) );
				}
				return $rows;
			}
		);
	}
}
