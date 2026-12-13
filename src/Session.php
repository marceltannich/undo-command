<?php
/**
 * What the recorder knows about the session of the command's connection.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * The checks of the first write and their repetition when the session may have changed.
 *
 * See docs/design.md "Checks on every run". One query reads the session
 * variables, one more checks the journal tables. The session is read again
 * before the next decision that uses statement text whenever it may have
 * changed: after a statement of class `transaction` or `other`, after
 * wpdb::set_sql_mode(), and when the connection object or its character set
 * changed. No package query runs in the filter of a statement that reads a
 * result a package query would replace.
 *
 * @since 1.0.0
 */
final class Session {

	/**
	 * SQL modes under which the statement masking cannot be trusted. MariaDB's
	 * combination modes (ORACLE, MSSQL, DB2 and others) include ANSI_QUOTES.
	 */
	private const REFUSED_SQL_MODES = array( 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ORACLE' );

	/**
	 * Character sets in which the byte 0x5C is never part of a multibyte character.
	 */
	private const ACCEPTED_CHARACTER_SETS = array( 'utf8mb4', 'utf8mb3', 'utf8', 'latin1', 'ascii' );

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * The journal.
	 *
	 * @var Journal
	 */
	private $journal;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/**
	 * Sends the package's queries.
	 *
	 * @var Package_Queries
	 */
	private $queries;

	/**
	 * Receives `debug` and a message.
	 *
	 * @var callable
	 */
	private $output;

	/**
	 * Whether the checks of the first write have run.
	 *
	 * @var bool
	 */
	private $checked = false;

	/**
	 * The server's lower_case_table_names.
	 *
	 * @var int
	 */
	private $lower_case_table_names = 0;

	/**
	 * `sql_mode` and `charset` when the session does not allow reading statement text.
	 *
	 * @var string[]
	 */
	private $reasons = array();

	/**
	 * Whether the session may have changed since it was read.
	 *
	 * @var bool
	 */
	private $stale = false;

	/**
	 * The connection's character set and identity when the session was read,
	 * to notice wpdb::set_charset() and reconnects, which pass no filter.
	 *
	 * @var string
	 */
	private $connection_fingerprint = '';

	/**
	 * The database the connection used at the first session read: the entry's database.
	 *
	 * @var string|null
	 */
	private $database_name = null;

	/**
	 * The session character_set_results at the last read, empty when unset.
	 *
	 * @var string
	 */
	private $character_set_results = '';

	/**
	 * The session sql_mode at the last read.
	 *
	 * @var string
	 */
	private $sql_mode = '';

	/**
	 * The session character_set_client at the last read, lower case.
	 *
	 * @var string
	 */
	private $character_set_client = '';

	/**
	 * Whether a read found autocommit off, and nobody took the news yet.
	 *
	 * @var bool
	 */
	private $autocommit_found_off = false;

	/**
	 * Words in a statement that reads what the previous statement left in the
	 * session: FOUND_ROWS(), ROW_COUNT(), LAST_INSERT_ID(), warnings, errors
	 * and diagnostics. Any package query would replace it.
	 */
	private const RESULT_READERS = array( 'FOUND_ROWS', 'ROW_COUNT', 'LAST_INSERT_ID', 'WARNING', 'ERRORS', 'ERROR_COUNT', 'DIAGNOSTICS' );

	/**
	 * Whether a `SELECT SQL_CALC_FOUND_ROWS` of `$wpdb` ran and no SELECT of `$wpdb` ran since, so FOUND_ROWS() still holds its count.
	 *
	 * @var bool
	 */
	private $found_rows_pending = false;

	/**
	 * Statements the filter saw that `$wpdb` has not shown as sent yet, oldest first.
	 *
	 * A statement runs after the reads wpdb sends for it, which pass the
	 * filter in between, so more than one can wait at a time.
	 *
	 * @var string[]
	 */
	private $unconfirmed_queries = array();

	/**
	 * How many statements wait to be shown as sent; older ones are forgotten.
	 */
	private const UNCONFIRMED_QUERIES = 8;

	/**
	 * Warnings that the last statement on `$wpdb`'s connection left, which the command may still read.
	 *
	 * @var int
	 */
	private $pending_warnings = 0;

	/**
	 * Whether the statement the filter looks at now writes rows, and so replaces the warnings before it runs.
	 *
	 * @var bool
	 */
	private $current_query_writes_rows = false;

	/**
	 * The session's max_allowed_packet in bytes, 0 until read.
	 *
	 * @var int
	 */
	private $max_allowed_packet = 0;

	/**
	 * Whether the session's time zone is UTC, so that TIMESTAMP values print as the instants an undo writes back in UTC.
	 *
	 * @var bool
	 */
	private $time_zone_is_utc = true;

	/**
	 * The statement the filter is looking at, to decide whether package queries may run now.
	 *
	 * @var string|null
	 */
	private $current_query = null;

	/**
	 * Whether $current_query reads a result that a package query would replace; null until asked.
	 *
	 * @var bool|null
	 */
	private $current_query_reads_results = null;

	/**
	 * Creates the session tracking for a connection.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb             $database     The database connection.
	 * @param Journal           $journal      The journal on the same connection.
	 * @param Transaction_State $transactions Takes the server's autocommit.
	 * @param Package_Queries   $queries      Sends the package's queries.
	 * @param callable          $output       Receives `debug` and a message.
	 */
	public function __construct( $database, Journal $journal, Transaction_State $transactions, Package_Queries $queries, callable $output ) {
		$this->database     = $database;
		$this->journal      = $journal;
		$this->transactions = $transactions;
		$this->queries      = $queries;
		$this->output       = $output;
	}

	/**
	 * The reasons a session gives every write: `sql_mode`, `charset`, both or none.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sql_mode           @@SESSION.sql_mode.
	 * @param string $client_charset     @@SESSION.character_set_client.
	 * @param string $connection_charset @@SESSION.character_set_connection.
	 * @return string[]
	 */
	public static function reasons_of( string $sql_mode, string $client_charset, string $connection_charset ): array {
		$reasons = array();

		$modes = array_map( 'trim', explode( ',', strtoupper( $sql_mode ) ) );
		if ( array() !== array_intersect( self::REFUSED_SQL_MODES, $modes ) ) {
			$reasons[] = Recorder::REASON_SQL_MODE;
		}

		foreach ( array( $client_charset, $connection_charset ) as $character_set ) {
			if ( ! in_array( strtolower( $character_set ), self::ACCEPTED_CHARACTER_SETS, true ) ) {
				$reasons[] = Recorder::REASON_CHARSET;
				break;
			}
		}

		return $reasons;
	}

	/**
	 * Notes the statement the filter is looking at now.
	 *
	 * An update, delete, insert or upsert without reasons cannot read
	 * FOUND_ROWS(), ROW_COUNT() or LAST_INSERT_ID(): the classifier refuses a
	 * call of any of them in the `WHERE`, `SET` and `ORDER BY` of an update
	 * or delete and in the `ON DUPLICATE KEY UPDATE` of an upsert, and takes
	 * only plain literals as insert values. A name in a literal, a comment
	 * or an identifier then does not stop its package queries.
	 *
	 * Whether the statement before this one came from `$wpdb` shows now:
	 * wpdb's `last_query` holds it. Only such a statement changes what
	 * FOUND_ROWS() holds: a `SELECT SQL_CALC_FOUND_ROWS` leaves a count that
	 * the command reads later, and until the next SELECT no package query
	 * runs. Comments and parentheses before the SELECT are skipped. The
	 * warnings the last statement left are taken from the connection without
	 * a query.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query                 The statement.
	 * @param bool   $cannot_read_them      Whether the statement is an update, delete, insert or upsert without reasons.
	 * @param bool   $writes_rows           Whether the statement writes rows (an update, delete, insert or upsert).
	 * @param bool   $sent_after_the_filter Whether wpdb sends it right after the filter, without checking its text first.
	 */
	public function begin_statement( string $query, bool $cannot_read_them = false, bool $writes_rows = false, bool $sent_after_the_filter = true ) {
		$this->note_previous_statement();
		$this->pending_warnings            = $this->warning_count();
		$this->current_query               = $query;
		$this->current_query_reads_results = $cannot_read_them ? false : null;
		// A row write replaces the warnings only once it runs, and wpdb can refuse one whose text it checks.
		$this->current_query_writes_rows = $writes_rows && $sent_after_the_filter;
	}

	/**
	 * Notes that the filter returned.
	 *
	 * @since 1.0.0
	 */
	public function end_statement() {
		if ( null !== $this->current_query ) {
			$this->unconfirmed_queries[] = $this->current_query;
			if ( count( $this->unconfirmed_queries ) > self::UNCONFIRMED_QUERIES ) {
				array_shift( $this->unconfirmed_queries );
			}
		}
		$this->current_query               = null;
		$this->current_query_reads_results = null;
		$this->current_query_writes_rows   = false;
	}

	/**
	 * Applies the statement `$wpdb` sent last to FOUND_ROWS(), once it shows in `last_query`.
	 *
	 * A statement of another wpdb object, or one wpdb has not sent yet,
	 * leaves `$wpdb`'s FOUND_ROWS() alone. While `last_query` is empty, wpdb
	 * has flushed and not sent anything since, so every statement waits. A
	 * filter that runs after this one may have appended to the statement.
	 */
	private function note_previous_statement() {
		$last_query = isset( $this->database->last_query ) ? (string) $this->database->last_query : '';
		if ( '' === $last_query ) {
			return;
		}
		foreach ( array_reverse( $this->unconfirmed_queries, true ) as $index => $query ) {
			if ( ! self::is_sent_as( $query, $last_query ) ) {
				continue;
			}
			unset( $this->unconfirmed_queries[ $index ] );
			$this->unconfirmed_queries = array_values( $this->unconfirmed_queries );
			$first_word                = self::first_word( $query );
			$calculates_found_rows     = false !== stripos( $query, 'SQL_CALC_FOUND_ROWS' );
			if ( $calculates_found_rows ) {
				// Also behind WITH or in an executable comment: when unsure, a count may be left.
				$this->found_rows_pending = true;
			} elseif ( 'SELECT' === $first_word ) {
				// A SELECT replaces FOUND_ROWS() with its own count; SHOW and DESCRIBE do not.
				$this->found_rows_pending = false;
			}
			return;
		}
	}

	/**
	 * Whether wpdb sent a statement as `$last_query`: the same text, or the text with comments that a later filter added in front or at the end.
	 *
	 * @param string $query      The statement as the filter saw it.
	 * @param string $last_query What wpdb sent last.
	 * @return bool
	 */
	private static function is_sent_as( string $query, string $last_query ): bool {
		// A plain comment a later filter put in front: `/* ... */ `, never an executable one.
		$sent_text = preg_replace( '/\A(?:\s*\/\*(?![!+M])(?:(?!\*\/).)*\*\/)+\s*/s', '', $last_query );
		foreach ( array_unique( array( $last_query, (string) $sent_text ) ) as $candidate ) {
			if ( $query === $candidate ) {
				return true;
			}
			if ( 0 === strncmp( $candidate, $query, strlen( $query ) ) && 1 === preg_match( '/\A\s*(?:\/\*|#|--)/', substr( $candidate, strlen( $query ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The first word of a statement, upper case, after leading whitespace, comments and opening parentheses.
	 *
	 * An executable comment (`/*!`, `/*M!`) is not skipped: what it holds
	 * runs, so the statement has no plain first word.
	 *
	 * @param string $query The statement.
	 * @return string '' when there is none.
	 */
	private static function first_word( string $query ): string {
		$length = strlen( $query );
		$offset = 0;
		while ( $offset < $length ) {
			$offset += strspn( $query, " \t\n\r\f\v(", $offset );
			if ( '/*' === substr( $query, $offset, 2 ) && '!' !== substr( $query, $offset + 2, 1 ) && 'M!' !== substr( $query, $offset + 2, 2 ) ) {
				$comment_end = strpos( $query, '*/', $offset + 2 );
				if ( false === $comment_end ) {
					return '';
				}
				$offset = $comment_end + 2;
			} elseif ( '#' === substr( $query, $offset, 1 ) || 1 === preg_match( '/\G--(?:[\s\x00-\x1f]|\z)/', $query, $dash, 0, $offset ) ) {
				$line_end = strpos( $query, "\n", $offset );
				if ( false === $line_end ) {
					return '';
				}
				$offset = $line_end + 1;
			} else {
				return 1 === preg_match( '/\G[A-Za-z]+(?![A-Za-z0-9_$])/', $query, $word, 0, $offset ) ? strtoupper( $word[0] ) : '';
			}
		}
		return '';
	}

	/**
	 * The warning count the connection reports for its last statement, without a query.
	 *
	 * @return int
	 */
	private function warning_count(): int {
		$connection = isset( $this->database->dbh ) ? $this->database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the state of wpdb's connection, opens none.
		if ( ! ( $connection instanceof \mysqli ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_warning_count -- Reads what the last statement left, without a query.
		return (int) mysqli_warning_count( $connection );
	}

	/**
	 * Whether the package may send queries now.
	 *
	 * Not in the filter of a statement that reads FOUND_ROWS(), ROW_COUNT(),
	 * LAST_INSERT_ID(), warnings, errors or diagnostics: a package query
	 * would replace what it reads. The text is searched as written, so a
	 * name inside a literal also counts, which only postpones the package's
	 * work to the next statement. Not while the count of a
	 * `SELECT SQL_CALC_FOUND_ROWS` waits to be read. Not while the last
	 * statement's warnings can still be read, in the filter of a statement
	 * that does not write rows: MariaDB keeps them across a statement without
	 * tables, such as `SELECT 1`, and every package query replaces them. A
	 * row write replaces them anyway when it runs.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function package_queries_allowed(): bool {
		if ( null === $this->current_query ) {
			return true;
		}
		if ( $this->found_rows_pending || ( $this->pending_warnings > 0 && ! $this->current_query_writes_rows ) ) {
			return false;
		}
		if ( null === $this->current_query_reads_results ) {
			$this->current_query_reads_results = false;
			foreach ( self::RESULT_READERS as $word ) {
				if ( false !== stripos( $this->current_query, $word ) ) {
					$this->current_query_reads_results = true;
					break;
				}
			}
		}

		return ! $this->current_query_reads_results;
	}

	/**
	 * Runs the checks of the first write once: the session, then both journal tables.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When a query fails; the checks run again at the next call then.
	 * @return string[] The journal tables that are missing, at the call that ran the checks; empty otherwise.
	 */
	public function check_once(): array {
		if ( $this->checked ) {
			return array();
		}

		$this->read();
		$missing_tables = $this->queries->run(
			function () {
				return ( new Journal_Schema( $this->database, $this->journal ) )->missing_tables_for( $this->lower_case_table_names );
			}
		);
		$this->checked  = true;

		return $missing_tables;
	}

	/**
	 * Whether the checks of the first write have run.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_checked(): bool {
		return $this->checked;
	}

	/**
	 * Reads the session variables that decide whether statement text can be trusted.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException With the session query's own error when it fails.
	 */
	public function read() {
		$session = $this->queries->run(
			function () {
				$this->database->flush();
				$row = $this->database->get_row(
					$this->queries->text( 'SELECT @@SESSION.sql_mode AS sql_mode, @@SESSION.character_set_client AS character_set_client, @@SESSION.character_set_connection AS character_set_connection, @@SESSION.character_set_results AS character_set_results, @@lower_case_table_names AS lower_case_table_names, @@SESSION.autocommit AS autocommit, DATABASE() AS database_name, @@SESSION.max_allowed_packet AS max_allowed_packet, @@SESSION.time_zone AS time_zone, @@system_time_zone AS system_time_zone' . Journal::QUERY_MARKER ),
					'ARRAY_A'
				);
				if ( ! is_array( $row ) ) {
					// Read here: run() puts back the command's last_error afterwards.
					$database_error = rtrim( trim( (string) $this->database->last_error ), '.' );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
					throw new RuntimeException( '' === $database_error ? 'the session check returned no row' : $database_error );
				}
				return $row;
			}
		);

		$this->reasons                = self::reasons_of( (string) $session['sql_mode'], (string) $session['character_set_client'], (string) $session['character_set_connection'] );
		$this->lower_case_table_names = (int) $session['lower_case_table_names'];
		$this->stale                  = false;
		$this->character_set_results  = isset( $session['character_set_results'] ) ? strtolower( (string) $session['character_set_results'] ) : '';
		$this->sql_mode               = (string) $session['sql_mode'];
		$this->character_set_client   = strtolower( (string) $session['character_set_client'] );
		$this->max_allowed_packet     = isset( $session['max_allowed_packet'] ) ? (int) $session['max_allowed_packet'] : 0;
		$this->time_zone_is_utc       = self::time_zone_read_is_utc( $session );
		if ( null === $this->database_name ) {
			$this->database_name = isset( $session['database_name'] ) ? (string) $session['database_name'] : '';
		}
		// Autocommit can be off before recording started, set by a plugin or the connection.
		$autocommit_on = ! isset( $session['autocommit'] ) || '0' !== (string) $session['autocommit'];
		$this->transactions->note_server_autocommit( $autocommit_on );
		if ( ! $autocommit_on ) {
			$this->autocommit_found_off = true;
		}
		$this->connection_fingerprint = $this->connection_fingerprint();
		if ( array() !== $this->reasons ) {
			call_user_func( $this->output, 'debug', sprintf( 'The session does not allow reading statement text (%s).', implode( ', ', $this->reasons ) ) );
		}
	}

	/**
	 * Marks the session as possibly changed.
	 *
	 * @since 1.0.0
	 */
	public function mark_stale() {
		$this->stale = true;
	}

	/**
	 * Whether the session may have changed since it was read.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_stale(): bool {
		return $this->stale;
	}

	/**
	 * Marks the session stale when wpdb::set_charset() or a reconnect changed the connection past the filter.
	 *
	 * @since 1.0.0
	 */
	public function notice_connection_change() {
		if ( $this->connection_fingerprint !== $this->connection_fingerprint() ) {
			$this->stale = true;
		}
	}

	/**
	 * `sql_mode` and `charset` when the session does not allow reading statement text.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function reasons(): array {
		return $this->reasons;
	}

	/**
	 * The server's lower_case_table_names, 0 until the session was read.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function lower_case_table_names(): int {
		return $this->lower_case_table_names;
	}

	/**
	 * The entry's database: the one the connection used at the first session read, '' before it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function database_name(): string {
		return null === $this->database_name ? '' : $this->database_name;
	}

	/**
	 * The session character_set_results at the last read, lower case, empty when unset.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function character_set_results(): string {
		return $this->character_set_results;
	}

	/**
	 * The session sql_mode at the last read, '' before it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function sql_mode(): string {
		return $this->sql_mode;
	}

	/**
	 * The session character_set_client at the last read, lower case, '' before it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function character_set_client(): string {
		return $this->character_set_client;
	}

	/**
	 * The session's max_allowed_packet in bytes, 0 until read.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function max_allowed_packet(): int {
		return $this->max_allowed_packet;
	}

	/**
	 * Whether the session's time zone is UTC, so that a TIMESTAMP prints as the instant an undo writes back in UTC.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_utc_time_zone(): bool {
		return $this->time_zone_is_utc;
	}

	/**
	 * Whether a time zone has one fixed offset: `+hh:mm`, a named UTC or GMT zone, or SYSTEM on a server that runs in UTC.
	 *
	 * Not the recording rule: TIMESTAMP columns are recorded only in a UTC
	 * session, see is_utc_time_zone(). Kept for the tests that pin which
	 * zones have a fixed offset.
	 *
	 * A named zone with daylight saving time prints two instants an hour
	 * apart as the same local time once a year. `@@system_time_zone` is the
	 * abbreviation the operating system used when the server started, so
	 * only `UTC` there says that SYSTEM never moves: a server in London
	 * started in winter reports `GMT` and moves to BST in summer.
	 *
	 * @since 1.0.0
	 *
	 * @param string $time_zone        @@SESSION.time_zone.
	 * @param string $system_time_zone @@system_time_zone.
	 * @return bool
	 */
	public static function is_fixed_time_zone( string $time_zone, string $system_time_zone ): bool {
		if ( 'SYSTEM' === strtoupper( $time_zone ) ) {
			return 'UTC' === $system_time_zone;
		}
		return 1 === preg_match( '/\A(?:[+-][0-9]{1,2}:[0-9]{2}|UTC|GMT|Etc\/UTC|Etc\/GMT)\z/i', $time_zone );
	}

	/**
	 * Whether a time zone is UTC: exactly `+00:00` or `UTC`, or SYSTEM on a server that runs in UTC.
	 *
	 * A TIMESTAMP prints in the session's time zone, and the before-image
	 * keeps the printed text. An undo writes it back in UTC, so only a
	 * session in UTC records it as the instant it is. Another fixed offset
	 * would be exact too, but the journal does not keep it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $time_zone        @@SESSION.time_zone.
	 * @param string $system_time_zone @@system_time_zone.
	 * @return bool
	 */
	public static function is_utc_time_zone( string $time_zone, string $system_time_zone ): bool {
		if ( 'SYSTEM' === strtoupper( $time_zone ) ) {
			return 'UTC' === $system_time_zone;
		}
		return '+00:00' === $time_zone || 'UTC' === strtoupper( $time_zone );
	}

	/**
	 * Whether a session read says UTC; a missing value is never taken as UTC.
	 *
	 * @param array $values A row with `time_zone` and `system_time_zone`.
	 * @return bool
	 */
	private static function time_zone_read_is_utc( array $values ): bool {
		if ( ! isset( $values['time_zone'], $values['system_time_zone'] ) ) {
			return false;
		}
		return self::is_utc_time_zone( (string) $values['time_zone'], (string) $values['system_time_zone'] );
	}

	/**
	 * The session values that decide whether rows read now are exact, read again without changing what was read before.
	 *
	 * Run before the after-images, so that a session changed past the
	 * filter (wpdb::set_charset(), wpdb::select()) after the last write is
	 * noticed.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the query fails.
	 * @return array `character_set_results` (lower case, '' when unset), `database_name` and `time_zone_is_utc`.
	 */
	public function read_values_for_rows(): array {
		$values = $this->queries->run(
			function () {
				$this->database->flush();
				$row = $this->database->get_row(
					$this->queries->text( 'SELECT @@SESSION.character_set_results AS character_set_results, DATABASE() AS database_name, @@SESSION.time_zone AS time_zone, @@system_time_zone AS system_time_zone' . Journal::QUERY_MARKER ),
					'ARRAY_A'
				);
				if ( ! is_array( $row ) ) {
					throw new RuntimeException( 'the session could not be read again' );
				}
				return $row;
			}
		);

		return array(
			'character_set_results' => isset( $values['character_set_results'] ) ? strtolower( (string) $values['character_set_results'] ) : '',
			'database_name'         => isset( $values['database_name'] ) ? (string) $values['database_name'] : '',
			'time_zone_is_utc'      => self::time_zone_read_is_utc( $values ),
		);
	}

	/**
	 * Whether a read found autocommit off since the last call; asking clears it.
	 *
	 * Autocommit off counts as an open transaction, and every write of the
	 * command may still be rolled back when the connection closes.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function take_autocommit_found_off(): bool {
		$found_off                  = $this->autocommit_found_off;
		$this->autocommit_found_off = false;
		return $found_off;
	}

	/**
	 * The connection's client character set and identity, without a query.
	 *
	 * @return string
	 */
	private function connection_fingerprint(): string {
		$connection = isset( $this->database->dbh ) ? $this->database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the state of wpdb's connection, opens none.
		if ( ! ( $connection instanceof \mysqli ) ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_character_set_name -- Reads what mysqli_set_charset() set, without a query.
		return spl_object_id( $connection ) . ':' . (string) mysqli_character_set_name( $connection );
	}
}
