<?php
/**
 * The session an undo runs in.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Reads the session values an undo depends on, refuses sessions it cannot restore in, and sets and sets back what the restore changes.
 *
 * See docs/design.md "Order of checks", "Conflicts" and "Restore". Refused
 * are the recorder's SQL modes and character sets, results in another
 * character set than utf8mb4, no database, the SQL mode
 * EMPTY_STRING_IS_NULL (MariaDB), which would write every empty string
 * back as NULL, and an isolation level other than REPEATABLE-READ and
 * SERIALIZABLE, because only these lock a missing key against inserts until
 * the COMMIT. For the restore, the time zone is set to UTC when a table has
 * a TIMESTAMP column, and NO_AUTO_VALUE_ON_ZERO is added to the SQL mode;
 * both are set back afterwards.
 *
 * @since 1.0.0
 */
final class Restore_Session {

	/**
	 * The time zone TIMESTAMP values are recorded in, and read and written in by the restore.
	 */
	private const UTC = '+00:00';

	/**
	 * The isolation levels under which a locking read locks a missing key until the COMMIT.
	 */
	private const LOCKING_ISOLATION_LEVELS = array( 'REPEATABLE-READ', 'SERIALIZABLE' );

	/**
	 * The SQL mode that keeps an AUTO_INCREMENT value of 0 as 0 on INSERT.
	 */
	private const ZERO_AUTO_VALUE_MODE = 'NO_AUTO_VALUE_ON_ZERO';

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
	 * Receives `warning` and the message.
	 *
	 * @var callable
	 */
	private $output;

	/**
	 * The values read by read().
	 *
	 * @var array
	 */
	private $values = array();

	/**
	 * The session's time zone before use_utc() set it, or null when it did not.
	 *
	 * @var string|null
	 */
	private $saved_time_zone = null;

	/**
	 * The session's SQL mode before allow_zero_auto_values() changed it, or null when it did not.
	 *
	 * @var string|null
	 */
	private $saved_sql_mode = null;

	/**
	 * Creates the session of one undo.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb           $database The database connection.
	 * @param Package_Queries $queries  Sends the package's queries.
	 * @param callable        $output   Receives `warning` and the message.
	 */
	public function __construct( $database, Package_Queries $queries, callable $output ) {
		$this->database = $database;
		$this->queries  = $queries;
		$this->output   = $output;
	}

	/**
	 * Reads the session values the checks and the restore depend on.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When a query fails.
	 * @return array `sql_mode`, `character_set_client`, `character_set_connection`, `character_set_results`
	 *               (lower case, '' for none), `lower_case_table_names`, `database_name`, `max_allowed_packet`,
	 *               `time_zone` and `transaction_isolation` (upper case, '' when the server names none).
	 */
	public function read(): array {
		$row = $this->queries->run(
			function () {
				$this->database->flush();
				$row = $this->database->get_row(
					$this->queries->text( 'SELECT @@SESSION.sql_mode AS sql_mode, @@SESSION.character_set_client AS character_set_client, @@SESSION.character_set_connection AS character_set_connection, @@SESSION.character_set_results AS character_set_results, @@lower_case_table_names AS lower_case_table_names, DATABASE() AS database_name, @@SESSION.max_allowed_packet AS max_allowed_packet, @@SESSION.time_zone AS time_zone' . Journal::QUERY_MARKER ),
					'ARRAY_A'
				);
				if ( ! is_array( $row ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
					throw new RuntimeException( sprintf( 'The session could not be read (MySQL error %d)', Database_State::last_error_number( $this->database ) ) );
				}
				return $row;
			}
		);
		// MySQL 8.0 names the variable transaction_isolation, MariaDB before 11.1 tx_isolation; SHOW returns whichever exists.
		$isolation = '';
		foreach ( $this->queries->read_rows( "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')" ) as $variable ) {
			if ( '' === $isolation || 'transaction_isolation' === strtolower( (string) $variable['Variable_name'] ) ) {
				$isolation = strtoupper( (string) $variable['Value'] );
			}
		}

		$this->values = array(
			'sql_mode'                 => (string) $row['sql_mode'],
			'character_set_client'     => strtolower( (string) $row['character_set_client'] ),
			'character_set_connection' => strtolower( (string) $row['character_set_connection'] ),
			'character_set_results'    => null === $row['character_set_results'] ? '' : strtolower( (string) $row['character_set_results'] ),
			'lower_case_table_names'   => (int) $row['lower_case_table_names'],
			'database_name'            => null === $row['database_name'] ? '' : (string) $row['database_name'],
			'max_allowed_packet'       => (int) $row['max_allowed_packet'],
			'time_zone'                => (string) $row['time_zone'],
			'transaction_isolation'    => $isolation,
		);
		return $this->values;
	}

	/**
	 * Why the session does not allow a restore, or ''.
	 *
	 * The same modes and character sets as the recorder's session check, and
	 * text returned as utf8mb4, as the after-hashes were read.
	 *
	 * @since 1.0.0
	 *
	 * @param array $session The values read().
	 * @return string
	 */
	public static function refusal( array $session ): string {
		$reasons = Session::reasons_of( (string) $session['sql_mode'], (string) $session['character_set_client'], (string) $session['character_set_connection'] );
		if ( in_array( Recorder::REASON_SQL_MODE, $reasons, true ) ) {
			return 'The connection uses the SQL mode NO_BACKSLASH_ESCAPES, ANSI_QUOTES or ORACLE, under which wp undo does not restore rows';
		}
		if ( self::has_mode( (string) $session['sql_mode'], 'EMPTY_STRING_IS_NULL' ) ) {
			return 'The connection uses the SQL mode EMPTY_STRING_IS_NULL, under which every empty string would be written back as NULL, so wp undo does not restore rows';
		}
		if ( in_array( Recorder::REASON_CHARSET, $reasons, true ) ) {
			return 'The connection uses a character set other than utf8mb4, utf8mb3, utf8, latin1 or ascii, under which wp undo does not restore rows';
		}
		if ( 'utf8mb4' !== $session['character_set_results'] ) {
			return 'The connection does not return text as utf8mb4, so the rows cannot be compared with the journal';
		}
		if ( '' === $session['database_name'] ) {
			return 'The connection has no database selected';
		}
		$isolation = isset( $session['transaction_isolation'] ) ? (string) $session['transaction_isolation'] : '';
		if ( ! in_array( $isolation, self::LOCKING_ISOLATION_LEVELS, true ) ) {
			return sprintf(
				'The connection uses the transaction isolation level %s. wp undo restores rows only under REPEATABLE-READ or SERIALIZABLE, because only these keep a newer row from being added under a key the restore puts back',
				'' === $isolation ? '(unknown)' : Output::printable( $isolation )
			);
		}
		return '';
	}

	/**
	 * Sets the session's time zone to UTC, in which TIMESTAMP values were recorded.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the statement fails.
	 */
	public function use_utc() {
		if ( self::UTC === $this->values['time_zone'] ) {
			return;
		}
		$this->queries->run_fixed( "SET time_zone = '" . self::UTC . "'" );
		$this->saved_time_zone = $this->values['time_zone'];
	}

	/**
	 * Sets the time zone back after use_utc(), and warns when that fails.
	 *
	 * @since 1.0.0
	 */
	public function restore_time_zone() {
		if ( null === $this->saved_time_zone ) {
			return;
		}
		$saved_time_zone       = $this->saved_time_zone;
		$this->saved_time_zone = null;
		if ( ! $this->set_variable( 'time_zone', $saved_time_zone ) ) {
			call_user_func( $this->output, 'warning', 'The session time zone could not be set back after the undo.' );
		}
	}

	/**
	 * Adds NO_AUTO_VALUE_ON_ZERO to the session's SQL mode, so that a row put back with an AUTO_INCREMENT value of 0 keeps it.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the statement fails.
	 */
	public function allow_zero_auto_values() {
		$sql_mode = $this->values['sql_mode'];
		if ( self::has_mode( $sql_mode, self::ZERO_AUTO_VALUE_MODE ) ) {
			return;
		}
		if ( ! $this->set_variable( 'sql_mode', '' === $sql_mode ? self::ZERO_AUTO_VALUE_MODE : $sql_mode . ',' . self::ZERO_AUTO_VALUE_MODE ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( sprintf( 'The SQL mode could not be set for the restore (MySQL error %d)', Database_State::last_error_number( $this->database ) ) );
		}
		$this->saved_sql_mode = $sql_mode;
	}

	/**
	 * Sets the SQL mode back after allow_zero_auto_values(), and warns when that fails.
	 *
	 * @since 1.0.0
	 */
	public function restore_sql_mode() {
		if ( null === $this->saved_sql_mode ) {
			return;
		}
		$saved_sql_mode       = $this->saved_sql_mode;
		$this->saved_sql_mode = null;
		if ( ! $this->set_variable( 'sql_mode', $saved_sql_mode ) ) {
			call_user_func( $this->output, 'warning', 'The session SQL mode could not be set back after the undo.' );
		}
	}

	/**
	 * Whether a comma-separated SQL mode holds a mode, in any case.
	 *
	 * @param string $sql_mode The SQL mode.
	 * @param string $mode     The mode to look for, in upper case.
	 * @return bool
	 */
	private static function has_mode( string $sql_mode, string $mode ): bool {
		return in_array( $mode, array_map( 'trim', explode( ',', strtoupper( $sql_mode ) ) ), true );
	}

	/**
	 * Sets one session variable from a value, prepared.
	 *
	 * @param string $variable `time_zone` or `sql_mode`, fixed text of this class.
	 * @param string $value    The value.
	 * @return bool Whether it worked.
	 */
	private function set_variable( string $variable, string $value ): bool {
		return false !== $this->queries->run(
			function () use ( $variable, $value ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A session variable, no data; the name is fixed text of this class.
				return $this->database->query( $this->queries->text( $this->database->prepare( "SET SESSION {$variable} = %s", $value ) . Journal::QUERY_MARKER ) );
			}
		);
	}
}
