<?php
/**
 * The queries the package sends on the command's connection.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Sends the package's own queries quietly and leaves wpdb as the command left it.
 *
 * The recorder sends its queries from inside the `query` filter of the
 * command's statements, so each one passes that filter again. This class is
 * the re-entrancy guard: it knows the exact text of every package query sent
 * during the current run, so that the filter can tell them from statements
 * another filter sends in the middle of one.
 *
 * @since 1.0.0
 */
final class Package_Queries {

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * Exact texts of the package queries sent during the current run, as keys.
	 *
	 * @var bool[]
	 */
	private $own_query_texts = array();

	/**
	 * True while the package sends its own queries.
	 *
	 * @var bool
	 */
	private $running = false;

	/**
	 * Reasons of statements that reached the filter during a run without being package queries.
	 *
	 * @var string[]
	 */
	private $deferred_reasons = array();

	/**
	 * How many package queries were sent so far, counted when their text is noted.
	 *
	 * @var int
	 */
	private $sent_count = 0;

	/**
	 * Receives the deferred reasons once the outermost run ends.
	 *
	 * @var callable|null
	 */
	private $reasons_listener = null;

	/**
	 * Creates the runner for a connection and learns the texts the journal sends.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb   $database The database connection.
	 * @param Journal $journal  The journal on the same connection.
	 */
	public function __construct( $database, Journal $journal ) {
		$this->database = $database;
		$journal->announce_queries_to(
			function ( string $query ) {
				$this->own_query_texts[ $query ] = true;
				++$this->sent_count;
			}
		);
	}

	/**
	 * Sets who receives the reasons of statements another filter sent during a run.
	 *
	 * @since 1.0.0
	 *
	 * @param callable $listener Receives a list of reason names.
	 */
	public function send_deferred_reasons_to( callable $listener ) {
		$this->reasons_listener = $listener;
	}

	/**
	 * Whether a package query is running now.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return $this->running;
	}

	/**
	 * Keeps reasons of a statement that reached the filter during a run, until the run ends.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $reasons Reason names.
	 */
	public function defer_reasons( array $reasons ) {
		$this->deferred_reasons = array_merge( $this->deferred_reasons, $reasons );
	}

	/**
	 * Runs package queries with errors suppressed, and puts back wpdb's state afterwards.
	 *
	 * The wpdb class adds every failed query to the global `$EZSQL_ERROR`, suppressed
	 * or not. The entries of package queries are taken out again: their
	 * text can quote a statement's `WHERE` or a before-image. Entries of
	 * other statements stay, also those sent during the run. The same holds
	 * for wpdb's query count and, with SAVEQUERIES, its query log, so that
	 * the command and a profiler count only the command's queries.
	 *
	 * @since 1.0.0
	 *
	 * @param callable $package_queries Sends the queries and returns a result.
	 * @return mixed The result.
	 */
	public function run( callable $package_queries ) {
		$was_running     = $this->running;
		$this->running   = true;
		$sent_before     = $this->sent_count;
		$log_length      = isset( $this->database->queries ) && is_array( $this->database->queries ) ? count( $this->database->queries ) : null;
		$saved_state     = Database_State::save( $this->database );
		$were_suppressed = $this->database->suppress_errors( true );
		$error_count     = self::logged_error_count();
		try {
			return $package_queries();
		} finally {
			if ( self::logged_error_count() > (int) $error_count ) {
				$this->forget_own_errors( (int) $error_count );
			}
			$this->database->suppress_errors( $were_suppressed );
			if ( $this->sent_count !== $sent_before ) {
				// wpdb keeps the last result as objects; a fetch of wide rows would stay in memory next to its before-images.
				$this->database->flush();
			}
			Database_State::restore( $this->database, $saved_state );
			$this->running = $was_running;
			if ( ! $was_running ) {
				$this->forget_own_queries( $this->sent_count - $sent_before, $log_length );
				$this->own_query_texts = array();
				if ( array() !== $this->deferred_reasons ) {
					$reasons                = $this->deferred_reasons;
					$this->deferred_reasons = array();
					if ( null !== $this->reasons_listener ) {
						call_user_func( $this->reasons_listener, $reasons );
					}
				}
			}
		}//end try
	}

	/**
	 * Sends one fixed statement without values, such as ROLLBACK or COMMIT.
	 *
	 * @since 1.0.0
	 *
	 * @param string $statement The statement.
	 * @throws RuntimeException When the statement fails.
	 */
	public function run_fixed( string $statement ) {
		$this->run(
			function () use ( $statement ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- A fixed statement without values.
				if ( false === $this->database->query( $this->text( $statement . Journal::QUERY_MARKER ) ) ) {
					$database_error = rtrim( trim( (string) $this->database->last_error ), '.' );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
					throw new RuntimeException( sprintf( '%s failed: %s', $statement, '' === $database_error ? 'the database gave no reason' : $database_error ) );
				}
			}
		);
	}

	/**
	 * Runs one row read as a package query and fails instead of returning a partial answer.
	 *
	 * The error message is left out: a failed read can quote the statement's
	 * `WHERE`, which can hold values.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The query, without the package marker.
	 * @throws RuntimeException When the read failed.
	 * @return array[]
	 */
	public function read_rows( string $query ): array {
		return $this->run(
			function () use ( $query ) {
				$this->database->flush();
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Values prepared or checked as numbers, identifiers quoted by the helper, and the statement's own WHERE in parentheses.
				$rows = $this->database->get_results( $this->text( $query . Journal::QUERY_MARKER ), 'ARRAY_A' );
				if ( '' !== trim( (string) $this->database->last_error ) || ! is_array( $rows ) ) {
					throw new RuntimeException( 'a row read failed' );
				}
				return $rows;
			}
		);
	}

	/**
	 * Notes the exact text of a package query before it is sent and returns it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The query.
	 * @return string
	 */
	public function text( string $query ): string {
		// The filter sees the query after wpdb took out the placeholder escape that prepare() adds for `%`.
		$filtered_text                           = method_exists( $this->database, 'remove_placeholder_escape' ) ? $this->database->remove_placeholder_escape( $query ) : $query;
		$this->own_query_texts[ $filtered_text ] = true;
		++$this->sent_count;
		return $query;
	}

	/**
	 * Takes the package's queries out of wpdb's query count and, with SAVEQUERIES, its query log.
	 *
	 * Entries of other statements in the log stay, also those another
	 * filter sent during the run.
	 *
	 * @param int      $sent_count The package queries sent during the run.
	 * @param int|null $log_length The length of `$wpdb->queries` before the run, or null.
	 */
	private function forget_own_queries( int $sent_count, $log_length ) {
		if ( isset( $this->database->num_queries ) && is_int( $this->database->num_queries ) ) {
			$this->database->num_queries = max( 0, $this->database->num_queries - $sent_count );
		}
		if ( null === $log_length || ! is_array( $this->database->queries ) || count( $this->database->queries ) <= $log_length ) {
			return;
		}
		$kept_entries = array_slice( $this->database->queries, 0, $log_length );
		foreach ( array_slice( $this->database->queries, $log_length ) as $entry ) {
			$logged_query = is_array( $entry ) && isset( $entry[0] ) ? (string) $entry[0] : '';
			if ( ! $this->is_own( $logged_query ) ) {
				$kept_entries[] = $entry;
			}
		}
		$this->database->queries = $kept_entries;
	}

	/**
	 * Takes the entries of package queries out of wpdb's global error log, from a position on.
	 *
	 * @param int $first_new The number of entries before the run.
	 */
	private function forget_own_errors( int $first_new ) {
		$kept_errors = array_slice( $GLOBALS['EZSQL_ERROR'], 0, $first_new );
		foreach ( array_slice( $GLOBALS['EZSQL_ERROR'], $first_new ) as $logged_error ) {
			$logged_query = is_array( $logged_error ) && isset( $logged_error['query'] ) ? (string) $logged_error['query'] : '';
			if ( ! $this->is_own( $logged_query ) ) {
				$kept_errors[] = $logged_error;
			}
		}
		// Assigned, not unset: a `global $EZSQL_ERROR` elsewhere holds a reference to the same value.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Takes back only what the package's own queries added.
		$GLOBALS['EZSQL_ERROR'] = $kept_errors;
	}

	/**
	 * How many entries wpdb's global error log holds, or null when there is none.
	 *
	 * @return int|null
	 */
	private static function logged_error_count() {
		return isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : null;
	}

	/**
	 * Whether a query is one the package sent: its exact text, or that text
	 * with something appended, as a tracing filter does. A query that only
	 * contains the text, such as a logger's INSERT of it, is not.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The query that reached the filter.
	 * @return bool
	 */
	public function is_own( string $query ): bool {
		if ( isset( $this->own_query_texts[ $query ] ) ) {
			return true;
		}
		foreach ( array_keys( $this->own_query_texts ) as $own_query ) {
			if ( 0 === strncmp( $query, (string) $own_query, strlen( (string) $own_query ) ) ) {
				return true;
			}
		}
		return false;
	}
}
