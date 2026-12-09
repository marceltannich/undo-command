<?php
/**
 * The journal tables.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;

/**
 * The only class that reads and writes the journal tables.
 *
 * @since 1.0.0
 */
class Journal {

	/**
	 * Status of an entry whose command is still running, or whose process ended without closing it.
	 *
	 * @since 1.0.0
	 */
	const STATUS_RECORDING = 'recording';

	/**
	 * Status of an entry in which something was not recorded.
	 *
	 * @since 1.0.0
	 */
	const STATUS_PARTIAL = 'partial';

	/**
	 * Status of an entry in which everything was recorded.
	 *
	 * @since 1.0.0
	 */
	const STATUS_READY = 'ready';

	/**
	 * Ends every query the recorder sends, so that its `query` filter can
	 * tell them from statements of the command, also from statements a
	 * plugin sends from inside another filter while a package query passes.
	 * A comment at the end, because wpdb reads the first word to decide
	 * whether a query was an INSERT.
	 *
	 * @since 1.0.0
	 */
	const QUERY_MARKER = ' /* undo-command */';

	/**
	 * Bytes the `command` column holds: TEXT.
	 */
	private const COMMAND_BYTES = 65535;

	/**
	 * Room in a row INSERT for everything but its row tuples: the column
	 * list, the qualified table name and the marker, with ample margin.
	 *
	 * @since 1.0.0
	 */
	const ROWS_STATEMENT_OVERHEAD_BYTES = 262144;

	/**
	 * Bytes of one row tuple in a row INSERT besides its three hex values:
	 * `(<entry id, 20 digits>, <seq, 10 digits>, UNHEX('...'), UNHEX('...'), 'U', UNHEX('...')), `.
	 */
	private const ROW_TUPLE_TEXT_BYTES = 74;

	/**
	 * The columns of docs/design.md "The journal", per table, in order: type
	 * as MySQL 8 spells it, nullable, default (null for none) and whether the
	 * column is AUTO_INCREMENT.
	 */
	const COLUMNS = array(
		'undo_entries' => array(
			'id'              => array( 'bigint unsigned', false, null, true ),
			'blog_id'         => array( 'bigint unsigned', false, '0', false ),
			'command'         => array( 'text', false, null, false ),
			'wp_user'         => array( 'bigint unsigned', false, '0', false ),
			'system_user'     => array( 'varchar(64)', false, '', false ),
			'started_at'      => array( 'datetime', false, null, false ),
			'finished_at'     => array( 'datetime', true, null, false ),
			'status'          => array( 'varchar(20)', false, null, false ),
			'partial_reasons' => array( 'text', true, null, false ),
			'row_count'       => array( 'int unsigned', false, '0', false ),
			'byte_count'      => array( 'bigint unsigned', false, '0', false ),
			'excluded_count'  => array( 'int unsigned', false, '0', false ),
			'undone_by'       => array( 'bigint unsigned', true, null, false ),
		),
		'undo_rows'    => array(
			'id'          => array( 'bigint unsigned', false, null, true ),
			'entry_id'    => array( 'bigint unsigned', false, null, false ),
			'seq'         => array( 'int unsigned', false, null, false ),
			'table_name'  => array( 'varbinary(255)', false, null, false ),
			'pk_json'     => array( 'varbinary(255)', false, null, false ),
			'operation'   => array( 'char(1)', false, null, false ),
			'before_data' => array( 'longblob', true, null, false ),
			'after_hash'  => array( 'binary(20)', true, null, false ),
		),
	);

	/**
	 * The keys of docs/design.md "The journal", per table: name, whether it is
	 * unique, and its columns in order.
	 */
	const KEYS = array(
		'undo_entries' => array(
			'PRIMARY'     => array( true, array( 'id' ) ),
			'blog_status' => array( false, array( 'blog_id', 'status' ) ),
		),
		'undo_rows'    => array(
			'PRIMARY'   => array( true, array( 'id' ) ),
			'entry_seq' => array( false, array( 'entry_id', 'seq' ) ),
		),
	);

	/**
	 * The column and key lines of the CREATE TABLE statements, from
	 * docs/design.md without its comments. COLUMNS and KEYS describe the same
	 * tables; the check after CREATE TABLE fails if the two drift apart.
	 */
	const CREATE_DEFINITIONS = array(
		'undo_entries' => "
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint unsigned NOT NULL DEFAULT 0,
  command text NOT NULL,
  wp_user bigint unsigned NOT NULL DEFAULT 0,
  system_user varchar(64) NOT NULL DEFAULT '',
  started_at datetime NOT NULL,
  finished_at datetime NULL,
  status varchar(20) NOT NULL,
  partial_reasons text NULL,
  row_count int unsigned NOT NULL DEFAULT 0,
  byte_count bigint unsigned NOT NULL DEFAULT 0,
  excluded_count int unsigned NOT NULL DEFAULT 0,
  undone_by bigint unsigned NULL,
  PRIMARY KEY (id),
  KEY blog_status (blog_id, status)
",
		'undo_rows'    => '
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint unsigned NOT NULL,
  seq int unsigned NOT NULL,
  table_name varbinary(255) NOT NULL,
  pk_json varbinary(255) NOT NULL,
  operation char(1) NOT NULL,
  before_data longblob NULL,
  after_hash binary(20) NULL,
  PRIMARY KEY (id),
  KEY entry_seq (entry_id, seq)
',
	);

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * Why the last install() could not create or verify the tables, or ''.
	 *
	 * @var string
	 */
	private $install_error = '';

	/**
	 * The table that made the last install() stop before creating anything,
	 * and its first difference from the definition. Empty when none did.
	 *
	 * @var string[]
	 */
	private $mismatch = array();

	/**
	 * Receives the text of every recorder query before it is sent, or null.
	 *
	 * @var callable|null
	 */
	private $query_listener = null;

	/**
	 * Why the last create_entry() could not set LAST_INSERT_ID() back, or ''.
	 *
	 * @var string
	 */
	private $insert_id_restore_error = '';

	/**
	 * Why an existing journal table could not be checked in step 1, as a sentence, or ''.
	 *
	 * @var string
	 */
	private $check_error = '';

	/**
	 * The database that holds the journal, or '' for the connection's current one.
	 *
	 * @var string
	 */
	private $database_name = '';

	/**
	 * Creates the journal for a database connection.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb $database The database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Tells $listener the exact text of every recorder query before it is sent.
	 *
	 * The recorder's `query` filter recognises its own queries by that text,
	 * also when another filter appends to every query.
	 *
	 * @since 1.0.0
	 *
	 * @param callable|null $listener Receives the query text; null to stop.
	 */
	public function announce_queries_to( $listener ) {
		$this->query_listener = $listener;
	}

	/**
	 * Qualifies every journal query with a database from now on.
	 *
	 * The recorder passes the entry's database, read at the first write, so
	 * that journal writes never reach another database after `$wpdb->select()`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $database_name The database, or '' for the connection's current one.
	 */
	public function use_database( string $database_name ) {
		$this->database_name = $database_name;
	}

	/**
	 * Why the last create_entry() could not set LAST_INSERT_ID() back, or ''.
	 *
	 * The entry row exists in that case; the command's next statement may
	 * read the journal's id instead of its own.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function insert_id_restore_error(): string {
		return $this->insert_id_restore_error;
	}

	/**
	 * Name of the table that holds one row per recorded command.
	 *
	 * The base prefix, so that a later multisite release shares one journal
	 * across the network.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function entries_table(): string {
		return $this->database->base_prefix . 'undo_entries';
	}

	/**
	 * Name of the table that holds the recorded rows of every entry.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function rows_table(): string {
		return $this->database->base_prefix . 'undo_rows';
	}

	/**
	 * Says why a journal table name cannot be used, before anything is created.
	 *
	 * A long table prefix can make a name longer than the 64 characters
	 * MySQL and MariaDB allow.
	 *
	 * @since 1.0.0
	 *
	 * @return string The reason, as a sentence, or '' when both names can be used.
	 */
	public function table_name_error(): string {
		foreach ( $this->table_names() as $table_name ) {
			try {
				Statement::quote_identifier( $table_name );
			} catch ( InvalidArgumentException $invalid_name ) {
				return sprintf( 'The journal table name %s cannot be used: %s', $table_name, lcfirst( $invalid_name->getMessage() ) );
			}
		}

		return '';
	}

	/**
	 * Creates the journal tables that are missing and checks both.
	 *
	 * Three steps (docs/design.md "The journal"): inspect every existing
	 * journal table and stop before creating anything if one differs from the
	 * definition; create the missing ones; inspect both again. An existing
	 * table is never altered, renamed or dropped, also not one that step 2
	 * created and step 3 rejects.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] The tables this call created.
	 */
	public function install(): array {
		$this->install_error = '';
		$this->mismatch      = array();
		$this->check_error   = '';

		$table_name_error = $this->table_name_error();
		if ( '' !== $table_name_error ) {
			$this->install_error = rtrim( lcfirst( $table_name_error ), '.' );
			return array();
		}

		$missing_tables = array();
		foreach ( $this->table_names() as $journal_table => $table_name ) {
			try {
				$inspection = $this->inspect( $journal_table, $table_name );
			} catch ( RuntimeException $failed_check ) {
				// A failed query must not read as "no such table" or "no
				// trigger": that would create tables or accept a journal
				// that was never checked.
				$this->check_error = sprintf( 'Table %s could not be checked: %s', $table_name, $failed_check->getMessage() );
				return array();
			}
			if ( ! $inspection['exists'] ) {
				$missing_tables[ $journal_table ] = $table_name;
			} elseif ( '' !== $inspection['difference'] ) {
				$this->mismatch = array(
					'table'      => $table_name,
					'difference' => $inspection['difference'],
				);
				return array();
			}
		}

		$created_tables = array();
		foreach ( $missing_tables as $journal_table => $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The identifier is quoted by the helper; the rest is fixed text.
			$created = $this->database->query( 'CREATE TABLE IF NOT EXISTS ' . Statement::quote_identifier( $table_name ) . ' (' . self::CREATE_DEFINITIONS[ $journal_table ] . ') ENGINE=InnoDB ' . $this->database->get_charset_collate() );
			if ( false === $created ) {
				$this->install_error = self::database_error( (string) $this->database->last_error );
				return $created_tables;
			}
			$created_tables[] = $table_name;
		}

		foreach ( $this->table_names() as $journal_table => $table_name ) {
			try {
				$inspection = $this->inspect( $journal_table, $table_name );
			} catch ( RuntimeException $failed_check ) {
				$this->install_error = sprintf( 'table %s could not be checked: %s', $table_name, $failed_check->getMessage() );
				return $created_tables;
			}
			if ( ! $inspection['exists'] ) {
				$this->install_error = sprintf( 'table %s does not exist after CREATE TABLE', $table_name );
				return $created_tables;
			}
			if ( '' !== $inspection['difference'] ) {
				$this->install_error = sprintf( 'table %s does not match the journal definition: %s', $table_name, $inspection['difference'] );
				return $created_tables;
			}
		}

		return $created_tables;
	}

	/**
	 * Why the last install() could not check an existing journal table before creating anything.
	 *
	 * @since 1.0.0
	 *
	 * @return string A sentence that names the table and the database error, or '' when every check ran.
	 */
	public function check_error(): string {
		return $this->check_error;
	}

	/**
	 * Why the last install() could not create or verify the tables.
	 *
	 * @since 1.0.0
	 *
	 * @return string The reason, or '' when there was none.
	 */
	public function install_error(): string {
		return $this->install_error;
	}

	/**
	 * The existing table that made the last install() stop before creating anything.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] `table` and `difference`, or an empty array when no table differed.
	 */
	public function mismatch(): array {
		return $this->mismatch;
	}

	/**
	 * Names the journal tables that do not exist.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the lookup query fails.
	 *
	 * @return string[] Table names, entries table first.
	 */
	public function missing_tables(): array {
		$missing_tables = array();
		foreach ( $this->table_names() as $table_name ) {
			if ( array() === $this->existing_tables( $table_name ) ) {
				$missing_tables[] = $table_name;
			}
		}

		return $missing_tables;
	}

	/**
	 * Names the journal tables that do not exist, with one query.
	 *
	 * The recorder runs this once per command, at the first write, so it
	 * takes the server's lower_case_table_names from the session query that
	 * runs at the same moment instead of reading it again.
	 *
	 * @since 1.0.0
	 *
	 * @param int $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When the query fails.
	 * @return string[] Table names, entries table first.
	 */
	public function missing_tables_for( int $lower_case_table_names ): array {
		$query           = $this->announced(
			'' === $this->database_name
				? $this->database->prepare(
					'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) IN (LOWER(%s), LOWER(%s)) LIMIT 10' . self::QUERY_MARKER,
					$this->entries_table(),
					$this->rows_table()
				)
				: $this->database->prepare(
					'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND LOWER(TABLE_NAME) IN (LOWER(%s), LOWER(%s)) LIMIT 10' . self::QUERY_MARKER,
					$this->database_name,
					$this->entries_table(),
					$this->rows_table()
				)
		);
		$candidate_names = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return $this->database->get_col( $query );
			}
		);

		$missing_tables = array();
		foreach ( $this->table_names() as $table_name ) {
			if ( array() === self::matching_table_names( $table_name, array_map( 'strval', $candidate_names ), $lower_case_table_names ) ) {
				$missing_tables[] = $table_name;
			}
		}

		return $missing_tables;
	}

	/**
	 * Writes a new entry with status `recording`.
	 *
	 * @since 1.0.0
	 *
	 * @param array $entry `blog_id`, `wp_user`, `system_user`, `command`, `started_at` (UTC,
	 *                     `Y-m-d H:i:s`), `reasons` (list of reason names) and `excluded_count`.
	 * @throws RuntimeException When the row could not be written.
	 * @return int The id of the entry.
	 */
	public function create_entry( array $entry ): int {
		$this->insert_id_restore_error = '';

		$reasons = self::reasons_json( $entry['reasons'] );
		// Free text is sent as hex: no byte of it can end the literal, whatever
		// character set the command switched the connection to.
		list( $entry_id, $restore_error ) = $this->insert_keeping_last_insert_id(
			'INSERT INTO ' . $this->quoted_entries_table() . ' (blog_id, command, wp_user, system_user, started_at, status, partial_reasons, excluded_count) VALUES (%d, CONVERT(UNHEX(%s) USING utf8mb4), %d, CONVERT(UNHEX(%s) USING utf8mb4), %s, %s, ' . ( null === $reasons ? 'NULL' : '%s' ) . ', %d)',
			array_merge(
				array(
					(int) $entry['blog_id'],
					bin2hex( Command_Line::cut( Command_Line::valid_utf8( (string) $entry['command'] ), self::COMMAND_BYTES ) ),
					(int) $entry['wp_user'],
					bin2hex( Command_Line::valid_utf8( (string) $entry['system_user'] ) ),
					(string) $entry['started_at'],
					self::STATUS_RECORDING,
				),
				null === $reasons ? array() : array( $reasons ),
				array( (int) $entry['excluded_count'] )
			)
		);
		if ( $entry_id <= 0 ) {
			throw new RuntimeException( 'the database returned no id for the new entry' );
		}
		$this->insert_id_restore_error = $restore_error;

		return $entry_id;
	}

	/**
	 * The bytes one row adds to a row INSERT, every byte counted: the hex of
	 * its table name, key and before-image, and the text around them.
	 *
	 * @since 1.0.0
	 *
	 * @param string $table_name  The table name.
	 * @param string $pk_json     The row's pk_json.
	 * @param string $before_data The compressed before-image.
	 * @return int
	 */
	public static function row_tuple_bytes( string $table_name, string $pk_json, string $before_data ): int {
		return self::ROW_TUPLE_TEXT_BYTES + 2 * ( strlen( $table_name ) + strlen( $pk_json ) + strlen( $before_data ) );
	}

	/**
	 * Writes before-images of an entry with one INSERT.
	 *
	 * The caller keeps a batch at 500 rows or 4 MB of compressed data, and
	 * its tuples (row_tuple_bytes()) within max_allowed_packet less
	 * ROWS_STATEMENT_OVERHEAD_BYTES. Text and data are sent as hex, so that
	 * no byte can end a literal.
	 *
	 * @since 1.0.0
	 *
	 * @param int     $entry_id The entry.
	 * @param array[] $rows     Each with `seq`, `table_name`, `pk_json`, `operation` and `before_data`.
	 * Table name and key are stored as the bytes they are, so a journal in
	 * any character set holds them. When LAST_INSERT_ID() could not be set
	 * back, the rows exist and insert_id_restore_error() says why.
	 *
	 * @throws RuntimeException When the write fails; the message names only the error number.
	 */
	public function insert_rows( int $entry_id, array $rows ) {
		$this->insert_id_restore_error = '';
		if ( array() === $rows ) {
			return;
		}
		$tuples = array();
		$values = array();
		foreach ( $rows as $row ) {
			$tuples[] = '(%d, %d, UNHEX(%s), UNHEX(%s), %s, UNHEX(%s))';
			array_push( $values, $entry_id, (int) $row['seq'], bin2hex( (string) $row['table_name'] ), bin2hex( (string) $row['pk_json'] ), (string) $row['operation'], bin2hex( (string) $row['before_data'] ) );
		}

		list( , $this->insert_id_restore_error ) = $this->insert_keeping_last_insert_id(
			'INSERT INTO ' . $this->quoted_rows_table() . ' (entry_id, seq, table_name, pk_json, operation, before_data) VALUES ' . implode( ', ', $tuples ),
			$values,
			true
		);
	}

	/**
	 * Writes the final operation and after-hash of rows of an entry with one UPDATE.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $entry_id The entry.
	 * @param array $results  Sequence number => operation (`U` or `D`) and after-hash (20 bytes, or null).
	 * @throws RuntimeException When the write fails; the message names only the error number.
	 */
	public function update_row_results( int $entry_id, array $results ) {
		if ( array() === $results ) {
			return;
		}
		$operation_cases = array();
		$hash_cases      = array();
		$operations      = array();
		$hashes          = array();
		$seqs            = array();
		foreach ( $results as $seq => $result ) {
			$operation_cases[] = 'WHEN %d THEN %s';
			array_push( $operations, (int) $seq, (string) $result[0] );
			if ( null === $result[1] ) {
				$hash_cases[] = 'WHEN %d THEN NULL';
				$hashes[]     = (int) $seq;
			} else {
				$hash_cases[] = 'WHEN %d THEN UNHEX(%s)';
				array_push( $hashes, (int) $seq, bin2hex( (string) $result[1] ) );
			}
			$seqs[] = (int) $seq;
		}

		$this->write(
			'UPDATE ' . $this->quoted_rows_table() . ' SET operation = CASE seq ' . implode( ' ', $operation_cases ) . ' END, after_hash = CASE seq ' . implode( ' ', $hash_cases ) . ' END WHERE entry_id = %d AND seq IN (' . implode( ', ', array_fill( 0, count( $seqs ), '%d' ) ) . ')',
			array_merge( $operations, $hashes, array( $entry_id ), $seqs ),
			true
		);
	}

	/**
	 * The rows of an entry in sequence order, decoded.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @throws RuntimeException When the query fails or a row cannot be decoded.
	 * @return array[] Each with `seq` (int), `table_name`, `pk_json`, `operation`, `before_data` (as stored),
	 *                 `before` (the decoded row, or null) and `after_hash` (20 bytes, or null).
	 */
	public function rows_of_entry( int $entry_id ): array {
		$query = $this->announced( $this->database->prepare( 'SELECT seq, table_name, pk_json, operation, before_data, after_hash FROM ' . $this->quoted_rows_table() . ' WHERE entry_id = %d ORDER BY seq LIMIT 18446744073709551615', $entry_id ) . self::QUERY_MARKER );
		$rows  = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return $this->database->get_results( $query, 'ARRAY_A' );
			}
		);

		$decoded = array();
		foreach ( $rows as $row ) {
			$decoded[] = array(
				'seq'         => (int) $row['seq'],
				'table_name'  => (string) $row['table_name'],
				'pk_json'     => (string) $row['pk_json'],
				'operation'   => (string) $row['operation'],
				'before_data' => null === $row['before_data'] ? null : (string) $row['before_data'],
				'before'      => null === $row['before_data'] ? null : Row_Image::decode_before_data( (string) $row['before_data'] ),
				'after_hash'  => null === $row['after_hash'] ? null : (string) $row['after_hash'],
			);
		}

		return $decoded;
	}

	/**
	 * Stores the reasons of an entry that is still recording.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $entry_id The entry.
	 * @param string[] $reasons  Reason names in first-seen order.
	 * @throws RuntimeException When the row could not be written.
	 */
	public function update_entry_reasons( int $entry_id, array $reasons ) {
		$reasons_json = self::reasons_json( $reasons );
		$this->write(
			'UPDATE ' . $this->quoted_entries_table() . ' SET partial_reasons = ' . ( null === $reasons_json ? 'NULL' : '%s' ) . ' WHERE id = %d',
			null === $reasons_json ? array( $entry_id ) : array( $reasons_json, $entry_id )
		);
	}

	/**
	 * Closes an entry: its end time, final status, reasons and excluded count.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $entry_id       The entry.
	 * @param string   $finished_at    UTC, `Y-m-d H:i:s`.
	 * @param string   $status         The final status, STATUS_READY or STATUS_PARTIAL.
	 * @param string[] $reasons        Reason names in first-seen order.
	 * @param int      $excluded_count Writes left out of the entry.
	 * @param int      $row_count      Rows in the journal.
	 * @param int      $byte_count     Compressed bytes of their before-images.
	 * @throws RuntimeException When the row could not be written or no longer exists.
	 */
	public function close_entry( int $entry_id, string $finished_at, string $status, array $reasons, int $excluded_count, int $row_count = 0, int $byte_count = 0 ) {
		$reasons_json = self::reasons_json( $reasons );
		$this->write(
			'UPDATE ' . $this->quoted_entries_table() . ' SET finished_at = %s, status = %s, partial_reasons = ' . ( null === $reasons_json ? 'NULL' : '%s' ) . ', excluded_count = %d, row_count = %d, byte_count = %d WHERE id = %d',
			array_merge(
				array( $finished_at, $status ),
				null === $reasons_json ? array() : array( $reasons_json ),
				array( $excluded_count, $row_count, $byte_count, $entry_id )
			)
		);

		// MySQL counts changed rows only: closing an entry a second time within
		// the same second changes nothing, so no affected row is checked again.
		if ( (int) $this->database->rows_affected < 1 ) {
			$query        = $this->announced( $this->database->prepare( 'SELECT COUNT(*) FROM ' . $this->quoted_entries_table() . ' WHERE id = %d', $entry_id ) . self::QUERY_MARKER );
			$entry_exists = $this->checked_result(
				function () use ( $query ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
					return $this->database->get_var( $query );
				}
			);
			if ( '0' === (string) $entry_exists ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
				throw new RuntimeException( sprintf( 'entry %d no longer exists', $entry_id ) );
			}
		}
	}

	/**
	 * Whether an entry row exists, as this connection sees it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @throws RuntimeException When the query fails.
	 * @return bool
	 */
	public function entry_exists( int $entry_id ): bool {
		$query = $this->announced( $this->database->prepare( 'SELECT COUNT(*) FROM ' . $this->quoted_entries_table() . ' WHERE id = %d', $entry_id ) . self::QUERY_MARKER );
		$count = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return $this->database->get_var( $query );
			}
		);

		return '0' !== (string) $count;
	}

	/**
	 * Picks the table names that the server treats as $table_name.
	 *
	 * With lower_case_table_names 0 the server compares names exactly; with
	 * 1 or 2 it ignores case.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $table_name             The name to look for.
	 * @param string[] $candidate_names        Names of existing tables.
	 * @param int      $lower_case_table_names The server's lower_case_table_names.
	 * @return string[] The matching names, in the order given.
	 */
	public static function matching_table_names( string $table_name, array $candidate_names, int $lower_case_table_names ): array {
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
	 * The full table names, keyed by the journal table they hold.
	 *
	 * @return string[]
	 */
	private function table_names(): array {
		return array(
			'undo_entries' => $this->entries_table(),
			'undo_rows'    => $this->rows_table(),
		);
	}

	/**
	 * Names of the existing tables that the server treats as $table_name.
	 *
	 * @param string $table_name The table name.
	 * @throws RuntimeException When a query fails.
	 * @return string[]
	 */
	private function existing_tables( string $table_name ): array {
		$candidate_names        = $this->checked_result(
			function () use ( $table_name ) {
				return $this->database->get_col(
					$this->database->prepare(
						'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(%s)',
						$table_name
					)
				);
			}
		);
		$lower_case_table_names = $this->checked_result(
			function () {
				return $this->database->get_var( 'SELECT @@lower_case_table_names' );
			}
		);

		return self::matching_table_names( $table_name, array_map( 'strval', $candidate_names ), (int) $lower_case_table_names );
	}

	/**
	 * The entries table, quoted for a query.
	 *
	 * @throws RuntimeException When the name cannot be quoted. The journal
	 *                          names come from the table prefix, not from a
	 *                          statement, so this is a journal failure.
	 * @return string
	 */
	private function quoted_entries_table(): string {
		return $this->quoted_table( $this->entries_table() );
	}

	/**
	 * The rows table, quoted for a query.
	 *
	 * @throws RuntimeException When the name cannot be quoted.
	 * @return string
	 */
	private function quoted_rows_table(): string {
		return $this->quoted_table( $this->rows_table() );
	}

	/**
	 * A journal table, quoted and qualified with the journal's database when one is set, for a prepare() template.
	 *
	 * @param string $table_name The journal table.
	 * @throws RuntimeException When a name cannot be quoted. The journal
	 *                          names come from the table prefix, not from a
	 *                          statement, so this is a journal failure.
	 * @return string
	 */
	private function quoted_table( string $table_name ): string {
		try {
			// Every journal query that names a table is a prepare() template.
			$quoted_table = self::template_identifier( $table_name );
			return '' === $this->database_name ? $quoted_table : self::template_identifier( $this->database_name ) . '.' . $quoted_table;
		} catch ( InvalidArgumentException $invalid_name ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( sprintf( 'the journal table name %s cannot be used: %s', $table_name, rtrim( lcfirst( $invalid_name->getMessage() ), '.' ) ) );
		}
	}

	/**
	 * Runs an INSERT and sets LAST_INSERT_ID() back to what it was before.
	 *
	 * Journal rows are written in the `query` filter of the command's
	 * statements; the command may read LAST_INSERT_ID() in its next statement.
	 * mysqli_insert_id() and wpdb's insert_id need nothing: the command's own
	 * statement runs after the package's queries and sets the first, and
	 * Package_Queries puts back the second.
	 *
	 * The value is set back from its decimal text as UNSIGNED, so that an id
	 * above PHP's integer range survives.
	 *
	 * @param string $query_template A fixed INSERT from this class with placeholders.
	 * @param array  $values         The values for the placeholders.
	 * @param bool   $row_write      Whether the INSERT writes rows, whose errors are named by number only.
	 * @throws RuntimeException When LAST_INSERT_ID() cannot be read or the INSERT fails.
	 * @return array The id of the first inserted row, and why LAST_INSERT_ID() could not be set back ('' when it was).
	 */
	private function insert_keeping_last_insert_id( string $query_template, array $values, bool $row_write = false ): array {
		$query              = $this->announced( 'SELECT LAST_INSERT_ID()' . self::QUERY_MARKER );
		$previous_insert_id = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed text.
				return $this->database->get_var( $query );
			}
		);

		$this->write( $query_template, $values, $row_write );
		$inserted_id = (int) $this->database->insert_id;

		// The rows exist now; a failure from here on must not lose them.
		$previous_insert_id = (string) $previous_insert_id;
		try {
			if ( 1 !== preg_match( '/\A[0-9]{1,20}\z/', $previous_insert_id ) ) {
				throw new RuntimeException( 'unexpected value' );
			}
			$this->write( 'SELECT LAST_INSERT_ID(CAST(%s AS UNSIGNED))', array( $previous_insert_id ) );
		} catch ( RuntimeException $restore_error ) {
			return array( $inserted_id, sprintf( 'LAST_INSERT_ID() was changed and could not be set back (MySQL error %d)', $this->error_number() ) );
		}

		return array( $inserted_id, '' );
	}

	/**
	 * Runs one journal write and fails loudly.
	 *
	 * @param string $query_template A fixed query from this class with placeholders; the only
	 *                               identifier in it is quoted by the helper.
	 * @param array  $values         The values for the placeholders.
	 * @param bool   $row_write      Whether it writes row data: its error is named by number only,
	 *                               because the server's message can quote a value.
	 * @throws RuntimeException With the database error when the write failed.
	 */
	private function write( string $query_template, array $values, bool $row_write = false ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- The template is fixed text plus an identifier quoted by the helper; every value is a placeholder. The journal is never cached.
		$result = $this->database->query( $this->announced( $this->database->prepare( $query_template, ...$values ) . self::QUERY_MARKER ) );
		if ( false === $result ) {
			if ( $row_write ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
				throw new RuntimeException( sprintf( 'a journal row write failed (MySQL error %d)', $this->error_number() ) );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( self::database_error( (string) $this->database->last_error ) );
		}
	}

	/**
	 * The error number of the connection's last statement, 0 when it cannot be read.
	 *
	 * @return int
	 */
	private function error_number(): int {
		$connection = isset( $this->database->dbh ) ? $this->database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the error of the package's own write.
		if ( ! ( $connection instanceof \mysqli ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb keeps only the message, which can quote a value.
		return (int) mysqli_errno( $connection );
	}

	/**
	 * Tells the listener about a query and returns it unchanged.
	 *
	 * @param string $query The exact text about to be sent.
	 * @return string
	 */
	private function announced( string $query ): string {
		if ( null !== $this->query_listener ) {
			// The listener compares with what the `query` filter sees, after wpdb took out its placeholder escape.
			call_user_func( $this->query_listener, method_exists( $this->database, 'remove_placeholder_escape' ) ? $this->database->remove_placeholder_escape( $query ) : $query );
		}
		return $query;
	}

	/**
	 * The reasons as the JSON list the journal stores, or null for none.
	 *
	 * @param string[] $reasons Reason names.
	 * @return string|null
	 */
	private static function reasons_json( array $reasons ) {
		if ( array() === $reasons ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fixed ASCII names; the unit tests run this class without WordPress.
		return json_encode( array_values( array_map( 'strval', $reasons ) ) );
	}

	/**
	 * Runs one inspection query and fails instead of returning a partial answer.
	 *
	 * For a failed query wpdb returns an empty result, which would read as
	 * "no such table" or "no trigger". The error is cleared first, so that
	 * only an error of this query counts.
	 *
	 * @param callable $run_query Sends one query through wpdb and returns its result.
	 * @throws RuntimeException With the database error when the query failed.
	 * @return mixed The result.
	 */
	private function checked_result( callable $run_query ) {
		$this->database->flush();
		$result         = $run_query();
		$database_error = trim( (string) $this->database->last_error );
		if ( '' !== $database_error || null === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught in install() and printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( self::database_error( $database_error ) );
		}

		return $result;
	}

	/**
	 * Reads one journal table's structure and compares it with the definition.
	 *
	 * @param string $journal_table `undo_entries` or `undo_rows`.
	 * @param string $table_name    The full table name.
	 * @throws RuntimeException When a query fails.
	 * @return array `exists` (bool) and `difference` ('' when the table matches).
	 */
	private function inspect( string $journal_table, string $table_name ): array {
		$existing_tables = $this->existing_tables( $table_name );
		if ( array() === $existing_tables ) {
			return array(
				'exists'     => false,
				'difference' => '',
			);
		}
		if ( count( $existing_tables ) > 1 ) {
			return array(
				'exists'     => true,
				'difference' => sprintf( '%d tables match this name', count( $existing_tables ) ),
			);
		}
		$existing_table = $existing_tables[0];

		// information_schema may compare names without regard to case, so
		// every query also returns TABLE_NAME, and only exact rows count.
		$table_rows  = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s'
		);
		$column_rows = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION'
		);
		$index_rows  = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq_in_index, COLUMN_NAME AS column_name, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s'
		);
		if ( array() === $table_rows ) {
			// Dropped between the two reads.
			return array(
				'exists'     => false,
				'difference' => '',
			);
		}
		$table_row               = $table_rows[0];
		$table_row['is_mariadb'] = false !== stripos( (string) $this->database->db_server_info(), 'MariaDB' );

		return array(
			'exists'     => true,
			'difference' => Journal_Structure::difference( $journal_table, $table_row, $column_rows, $index_rows, $this->attachment_rows( $existing_table ) ),
		);
	}

	/**
	 * CHECK constraints and foreign keys of a table, foreign keys of other
	 * tables that point at it, and its triggers, in that order.
	 *
	 * @param string $table_name The exact table name.
	 * @throws RuntimeException When a query fails.
	 * @return array[] Rows as Journal_Structure::difference() takes them.
	 */
	private function attachment_rows( string $table_name ): array {
		$attachment_rows = array();

		$constraint_rows = $this->exact_rows(
			$table_name,
			"SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS name, CONSTRAINT_TYPE AS constraint_type FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_TYPE IN ('CHECK', 'FOREIGN KEY') ORDER BY CONSTRAINT_TYPE, CONSTRAINT_NAME"
		);
		foreach ( $constraint_rows as $constraint_row ) {
			$attachment_rows[] = array(
				'kind' => 'CHECK' === $constraint_row['constraint_type'] ? 'check' : 'foreign key',
				'name' => (string) $constraint_row['name'],
			);
		}

		$referencing_rows = $this->exact_rows(
			$table_name,
			'SELECT REFERENCED_TABLE_NAME AS table_name, CONSTRAINT_NAME AS name, TABLE_NAME AS referencing_table FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = %s ORDER BY CONSTRAINT_NAME'
		);
		foreach ( $referencing_rows as $referencing_row ) {
			$attachment_rows[] = array(
				'kind'  => 'referencing foreign key',
				'name'  => (string) $referencing_row['name'],
				'table' => (string) $referencing_row['referencing_table'],
			);
		}

		$trigger_rows = $this->exact_rows(
			$table_name,
			'SELECT EVENT_OBJECT_TABLE AS table_name, TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = %s ORDER BY TRIGGER_NAME'
		);
		foreach ( $trigger_rows as $trigger_row ) {
			$attachment_rows[] = array(
				'kind' => 'trigger',
				'name' => (string) $trigger_row['name'],
			);
		}

		return $attachment_rows;
	}

	/**
	 * Runs an information_schema query for one table and keeps the rows of exactly that table.
	 *
	 * @param string $table_name The exact table name.
	 * @param string $query      A query with one %s placeholder for the table name that returns `table_name`.
	 *                           Only fixed strings from this class.
	 * @throws RuntimeException When the query fails.
	 * @return array[]
	 */
	private function exact_rows( string $table_name, string $query ): array {
		$rows = $this->checked_result(
			function () use ( $table_name, $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is one of the fixed strings in inspect() and attachment_rows().
				return $this->database->get_results( $this->database->prepare( $query, $table_name ), ARRAY_A );
			}
		);

		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $table_name ) {
					return $table_name === $row['table_name'];
				}
			)
		);
	}


	/**
	 * A database error for a message, which wpdb sometimes leaves empty.
	 *
	 * @param string $database_error The error from wpdb.
	 * @return string
	 */
	private static function database_error( string $database_error ): string {
		$database_error = rtrim( trim( $database_error ), '.' );
		return '' === $database_error ? 'the database gave no reason' : $database_error;
	}

	/**
	 * Quotes an identifier for a prepare() template: `%` in a name would read as a placeholder, so it is doubled.
	 *
	 * @param string $name Unquoted identifier.
	 * @throws \InvalidArgumentException For a name Statement::quote_identifier() refuses.
	 * @return string
	 */
	private static function template_identifier( string $name ): string {
		return str_replace( '%', '%%', Statement::quote_identifier( $name ) );
	}
}
