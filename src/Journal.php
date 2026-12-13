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
 * Reads and writes the entries and rows of the journal.
 *
 * The tables themselves (definition, install, inspection and the check
 * that they exist) are Journal_Schema's. Only these two classes touch the
 * journal tables.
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
	 * The entries table without the prefix: one row per recorded command.
	 *
	 * @since 1.0.0
	 */
	const ENTRIES_TABLE = 'undo_entries';

	/**
	 * The rows table without the prefix: the recorded rows of every entry.
	 *
	 * @since 1.0.0
	 */
	const ROWS_TABLE = 'undo_rows';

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
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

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
	 * The database every journal query is qualified with, or '' for the connection's current one.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function database_name(): string {
		return $this->database_name;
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
		return $this->database->base_prefix . self::ENTRIES_TABLE;
	}

	/**
	 * Name of the table that holds the recorded rows of every entry.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function rows_table(): string {
		return $this->database->base_prefix . self::ROWS_TABLE;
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
	 * @param array[] $rows     Each with `seq`, `table_name`, `pk_json`, `operation` and `before_data`
	 *                          (null for an inserted row).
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
			if ( null === $row['before_data'] ) {
				$tuples[] = '(%d, %d, UNHEX(%s), UNHEX(%s), %s, NULL)';
				array_push( $values, $entry_id, (int) $row['seq'], bin2hex( (string) $row['table_name'] ), bin2hex( (string) $row['pk_json'] ), (string) $row['operation'] );
				continue;
			}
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
	 * @param array $results  Sequence number => operation (`U`, `D` or `I`) and after-hash (20 bytes, or null).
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
	 * Deletes rows of an entry by sequence number: rows the command inserted that are gone at close.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $entry_id The entry.
	 * @param int[] $seqs     Sequence numbers, at least one.
	 * @throws RuntimeException When the write fails; the message names only the error number.
	 */
	public function delete_entry_rows( int $entry_id, array $seqs ) {
		if ( array() === $seqs ) {
			return;
		}
		$this->write(
			'DELETE FROM ' . $this->quoted_rows_table() . ' WHERE entry_id = %d AND seq IN (' . implode( ', ', array_fill( 0, count( $seqs ), '%d' ) ) . ')',
			array_merge( array( $entry_id ), array_map( 'intval', $seqs ) ),
			true
		);
	}

	/**
	 * Ids of entries that started before a time, oldest first.
	 *
	 * @since 1.0.0
	 *
	 * @param string $cutoff UTC, `Y-m-d H:i:s`.
	 * @param int    $limit  The most ids to return.
	 * @throws RuntimeException When the query fails; its code is the server's error number.
	 * @return int[]
	 */
	public function old_entry_ids( string $cutoff, int $limit ): array {
		return $this->prune_ids( $this->database->prepare( 'SELECT id FROM ' . $this->quoted_entries_table() . ' WHERE started_at < %s ORDER BY id LIMIT %d', $cutoff, $limit ) );
	}

	/**
	 * Deletes entries by id that still started before a time.
	 *
	 * @since 1.0.0
	 *
	 * @param int[]  $entry_ids Entry ids, at least one.
	 * @param string $cutoff    UTC, `Y-m-d H:i:s`.
	 * @throws RuntimeException When the query fails; its code is the server's error number.
	 */
	public function delete_entries( array $entry_ids, string $cutoff ) {
		$this->prune_delete( $this->database->prepare( 'DELETE FROM ' . $this->quoted_entries_table() . ' WHERE id IN (' . self::id_placeholders( $entry_ids ) . ') AND started_at < %s', ...array_merge( array_map( 'intval', $entry_ids ), array( $cutoff ) ) ) );
	}

	/**
	 * Ids of rows of the given entries, in id order.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $entry_ids Entry ids, at least one.
	 * @param int   $limit     The most ids to return.
	 * @throws RuntimeException When the query fails; its code is the server's error number.
	 * @return int[]
	 */
	public function row_ids_of_entries( array $entry_ids, int $limit ): array {
		return $this->prune_ids( $this->database->prepare( 'SELECT id FROM ' . $this->quoted_rows_table() . ' WHERE entry_id IN (' . self::id_placeholders( $entry_ids ) . ') ORDER BY id LIMIT %d', ...array_merge( array_map( 'intval', $entry_ids ), array( $limit ) ) ) );
	}

	/**
	 * Ids of rows whose entry does not exist, as an interrupted prune leaves them.
	 *
	 * One snapshot for both tables, and an entry commits before its rows: another process's row is never taken.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit The most ids to return.
	 * @throws RuntimeException When the query fails; its code is the server's error number.
	 * @return int[]
	 */
	public function orphaned_row_ids( int $limit ): array {
		return $this->prune_ids( $this->database->prepare( 'SELECT r.id FROM ' . $this->quoted_rows_table() . ' AS r WHERE NOT EXISTS (SELECT 1 FROM ' . $this->quoted_entries_table() . ' AS e WHERE e.id = r.entry_id) ORDER BY r.id LIMIT %d', $limit ) );
	}

	/**
	 * Deletes rows by id.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $row_ids Row ids, at least one.
	 * @throws RuntimeException When the query fails; its code is the server's error number.
	 */
	public function delete_rows_by_id( array $row_ids ) {
		$this->prune_delete( $this->database->prepare( 'DELETE FROM ' . $this->quoted_rows_table() . ' WHERE id IN (' . self::id_placeholders( $row_ids ) . ')', ...array_map( 'intval', $row_ids ) ) );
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
		$query = $this->announce( $this->database->prepare( 'SELECT seq, table_name, pk_json, operation, before_data, after_hash FROM ' . $this->quoted_rows_table() . ' WHERE entry_id = %d ORDER BY seq LIMIT 18446744073709551615', $entry_id ) . self::QUERY_MARKER );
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
			$query        = $this->announce( $this->database->prepare( 'SELECT COUNT(*) FROM ' . $this->quoted_entries_table() . ' WHERE id = %d', $entry_id ) . self::QUERY_MARKER );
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
	 * Deletes an entry row that never got anything to hold: created before an insert that then did not insert.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry, still `recording`.
	 * @throws RuntimeException When the write fails.
	 */
	public function delete_empty_entry( int $entry_id ) {
		$this->write( 'DELETE FROM ' . $this->quoted_entries_table() . ' WHERE id = %d AND status = %s', array( $entry_id, self::STATUS_RECORDING ) );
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
		$query = $this->announce( $this->database->prepare( 'SELECT COUNT(*) FROM ' . $this->quoted_entries_table() . ' WHERE id = %d', $entry_id ) . self::QUERY_MARKER );
		$count = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return $this->database->get_var( $query );
			}
		);

		return '0' !== (string) $count;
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
		$query              = $this->announce( 'SELECT LAST_INSERT_ID()' . self::QUERY_MARKER );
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
	 * Runs one SELECT of ids for the prune.
	 *
	 * @param string $query The prepared query, without the package marker.
	 * @throws RuntimeException When the query fails; its code is the server's error number, the message names no value.
	 * @return int[]
	 */
	private function prune_ids( string $query ): array {
		$this->database->flush();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
		$ids = $this->database->get_col( $this->announce( $query . self::QUERY_MARKER ) );
		if ( '' !== trim( (string) $this->database->last_error ) || ! is_array( $ids ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message; the code is the error number.
			throw new RuntimeException( 'a prune query failed', $this->error_number() );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Runs one DELETE for the prune.
	 *
	 * @param string $query The prepared query, without the package marker.
	 * @throws RuntimeException When the query fails; its code is the server's error number, the message names no value.
	 */
	private function prune_delete( string $query ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Prepared by the caller; the journal is never cached.
		if ( false === $this->database->query( $this->announce( $query . self::QUERY_MARKER ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message; the code is the error number.
			throw new RuntimeException( 'a prune query failed', $this->error_number() );
		}
	}

	/**
	 * One `%d` per id, joined with commas.
	 *
	 * @param int[] $ids The ids.
	 * @return string
	 */
	private static function id_placeholders( array $ids ): string {
		return implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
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
		$result = $this->database->query( $this->announce( $this->database->prepare( $query_template, ...$values ) . self::QUERY_MARKER ) );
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
	 * Tells the listener about a journal query and returns it unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The exact text about to be sent.
	 * @return string
	 */
	public function announce( string $query ): string {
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
	 * A database error for a message, which wpdb sometimes leaves empty.
	 *
	 * @since 1.0.0
	 *
	 * @param string $database_error The error from wpdb.
	 * @return string
	 */
	public static function database_error( string $database_error ): string {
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
