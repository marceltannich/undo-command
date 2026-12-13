<?php
/**
 * What a statement that is not a read means for the entry.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Routes each statement of `$wpdb` that is not a read, once the recorder
 * knows it was sent by `$wpdb`: the session check, the exclusions, recording
 * row by row, or the reasons that make the entry partial.
 *
 * Also handles a write sent through another connection and a write that
 * arrives after the entry was closed. See docs/design.md "Checks on every
 * run", "Excluded writes" and "Close".
 *
 * @since 1.0.0
 */
final class Statement_Router {

	/**
	 * Statement classes that write rows.
	 *
	 * @since 1.0.0
	 */
	const ROW_WRITES = array( Statement::UPDATE, Statement::DELETE, Statement::INSERT, Statement::UPSERT );

	/**
	 * Statement classes this version records row by row.
	 */
	private const RECORDED_ROW_BY_ROW = array( Statement::UPDATE, Statement::DELETE, Statement::INSERT, Statement::UPSERT );

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * The journal, for the names of its tables.
	 *
	 * @var Journal
	 */
	private $journal;

	/**
	 * The session tracking.
	 *
	 * @var Session
	 */
	private $session;

	/**
	 * The entry.
	 *
	 * @var Entry
	 */
	private $entry;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/**
	 * Records the rows of row writes without reasons.
	 *
	 * @var Row_Recorder
	 */
	private $row_recorder;

	/**
	 * The two-step close, for writes that arrive after it.
	 *
	 * @var Entry_Closer
	 */
	private $closer;

	/**
	 * What `$wpdb` really sent, told when a statement was excluded.
	 *
	 * @var Sent_Statements
	 */
	private $sent;

	/**
	 * Receives `debug` and a message.
	 *
	 * @var callable
	 */
	private $output;

	/**
	 * Creates the router of one command.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb             $database     The database connection.
	 * @param Journal           $journal      The journal.
	 * @param Session           $session      The session tracking.
	 * @param Entry             $entry        The entry.
	 * @param Transaction_State $transactions What is known about transactions.
	 * @param Row_Recorder      $row_recorder Records the rows of statements without reasons.
	 * @param Entry_Closer      $closer       The two-step close.
	 * @param Sent_Statements   $sent         What `$wpdb` really sent.
	 * @param callable          $output       Receives `debug` and a message.
	 */
	public function __construct( $database, Journal $journal, Session $session, Entry $entry, Transaction_State $transactions, Row_Recorder $row_recorder, Entry_Closer $closer, Sent_Statements $sent, callable $output ) {
		$this->database     = $database;
		$this->journal      = $journal;
		$this->session      = $session;
		$this->entry        = $entry;
		$this->transactions = $transactions;
		$this->row_recorder = $row_recorder;
		$this->closer       = $closer;
		$this->sent         = $sent;
		$this->output       = $output;
	}

	/**
	 * The reasons a statement gives the entry before it runs: its own.
	 *
	 * Every row write without reasons of its own (update, delete, insert,
	 * upsert) is recorded row by row in this version; a statement of a class
	 * this version does not record row by row would get
	 * `unsupported_statement`, so that an entry without its rows never looks
	 * complete.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement A statement that is not a read.
	 * @return string[]
	 */
	public static function statement_reasons( Statement $statement ): array {
		$reasons = $statement->get_reasons();
		if ( array() === $reasons && in_array( $statement->get_class(), self::ROW_WRITES, true ) && ! in_array( $statement->get_class(), self::RECORDED_ROW_BY_ROW, true ) ) {
			return array( Statement::REASON_UNSUPPORTED_STATEMENT );
		}

		return $reasons;
	}

	/**
	 * The reasons of a statement looked at after it ran, when no before-image can be read any more.
	 *
	 * A statement changed by a later filter, a write after the closer ran, or
	 * a statement sent inside a package query: the rows have changed already,
	 * so a row write without reasons of its own gets `unsupported_statement`.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement A statement that is not a read.
	 * @return string[]
	 */
	public static function after_the_fact_reasons( Statement $statement ): array {
		$reasons = $statement->get_reasons();
		if ( array() === $reasons && in_array( $statement->get_class(), self::ROW_WRITES, true ) ) {
			return array( Statement::REASON_UNSUPPORTED_STATEMENT );
		}

		return $reasons;
	}

	/**
	 * Whether this version records a statement row by row: a row write of a recorded class without reasons.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement The statement.
	 * @return bool
	 */
	public static function is_recorded_row_by_row( Statement $statement ): bool {
		return in_array( $statement->get_class(), self::RECORDED_ROW_BY_ROW, true ) && array() === $statement->get_reasons();
	}

	/**
	 * Decides what one statement of `$wpdb` that is not a read means for the entry.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement      The statement.
	 * @param bool      $after_the_fact Whether it already ran, so that no before-image can be read.
	 * @throws RuntimeException When a query of the checks fails.
	 */
	public function observe( Statement $statement, bool $after_the_fact = false ) {
		$label = self::label( $statement );
		// A statement recorded row by row that cannot be read now cannot be read later either.
		$waiting_reasons = $after_the_fact || self::is_recorded_row_by_row( $statement ) ? self::after_the_fact_reasons( $statement ) : self::statement_reasons( $statement );

		if ( ! $this->session->package_queries_allowed() ) {
			$this->session->notice_connection_change();
			if ( ! $this->session->is_checked() || $this->session->is_stale() ) {
				// The session cannot be checked now, so nothing is excluded by text.
				$this->output( sprintf( '%s: partial (%s), the session check waits for the next statement.', $label, implode( ', ', $waiting_reasons ) ) );
				$this->entry->add_reasons( $waiting_reasons );
				return;
			}
		} else {
			if ( ! $this->ensure_checked() ) {
				return;
			}
			$this->session->notice_connection_change();
			if ( $this->session->is_stale() ) {
				$this->session->read();
				$this->take_autocommit_news();
			}
		}

		$session_reasons = $this->session->reasons();
		if ( array() !== $session_reasons ) {
			// The masking cannot be trusted, so the statement text decides nothing.
			$this->output( sprintf( '%s: partial (%s), statement text is not read in this session.', $label, implode( ', ', $session_reasons ) ) );
			$this->entry->add_reasons( $session_reasons );
			return;
		}

		$exclusion = Excluded_Writes::of_statement(
			$statement,
			(string) $this->database->options,
			array( $this->journal->entries_table(), $this->journal->rows_table() ),
			$this->session->lower_case_table_names()
		);
		if ( '' !== $exclusion ) {
			$this->entry->count_excluded( 1 );
			if ( ! $after_the_fact ) {
				$this->sent->note_excluded();
			}
			$this->output( sprintf( '%s: excluded (%s).', $label, $exclusion ) );
			return;
		}

		if ( ! $after_the_fact && self::is_recorded_row_by_row( $statement ) ) {
			$this->row_recorder->record( $statement );
			return;
		}

		$this->output(
			sprintf(
				'%s: partial (%s)%s.',
				$label,
				implode( ', ', $waiting_reasons ),
				array() === $statement->get_reasons() ? ( $after_the_fact ? ', looked at after it ran' : ', not recorded by this version' ) : ''
			)
		);
		$this->entry->add_reasons( $waiting_reasons );
	}

	/**
	 * Handles a write sent through another wpdb object or none: the entry is partial, and `$wpdb`'s state stays.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement The statement, not a read.
	 * @throws RuntimeException When a query of the checks fails.
	 */
	public function observe_other_connection( Statement $statement ) {
		if ( $this->entry->is_stopped() ) {
			return;
		}
		if ( $this->session->package_queries_allowed() && ! $this->ensure_checked() ) {
			return;
		}

		$this->output( sprintf( '%s: sent through another connection: partial (other_connection).', self::label( $statement ) ) );
		$reasons = array( Recorder::REASON_OTHER_CONNECTION );
		if ( $this->entry->is_closed() ) {
			$this->entry->add_reasons( array_merge( $reasons, array( Recorder::REASON_RECORDING_ERROR ) ) );
			$this->closer->register_final_close();
			return;
		}
		$this->entry->add_reasons( $reasons );
	}

	/**
	 * Handles a write that arrives after the closer ran.
	 *
	 * Such a write comes from a shutdown function registered while the
	 * shutdown queue ran, after the closer. The entry is written again with
	 * `recording_error`. Inside an open transaction that would cost the
	 * command its transaction, so the write waits for one more shutdown
	 * function at the end of the queue.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement The statement, before it runs.
	 * @throws RuntimeException When a query of the checks fails.
	 */
	public function observe_late( Statement $statement ) {
		if ( Statement::TRANSACTION === $statement->get_class() ) {
			// It changes no row; its effect is applied when it is settled.
			return;
		}
		$excluded_before = $this->entry->excluded_count();
		$reasons_before  = count( $this->entry->reasons() );
		if ( ! $this->entry->is_stopped() ) {
			$this->observe( $statement, true );
		}
		if ( $this->entry->is_not_recorded() || ( $this->entry->excluded_count() > $excluded_before && count( $this->entry->reasons() ) === $reasons_before ) ) {
			return;
		}

		$this->output( sprintf( '%s: ran after the entry was closed: partial (recording_error).', self::label( $statement ) ) );
		// No warning: the command's output is complete by now; the entry says it.
		$this->entry->add_reasons( array_merge( self::after_the_fact_reasons( $statement ), array( Recorder::REASON_RECORDING_ERROR ) ) );

		if ( $this->transactions->may_be_open() || ! $this->session->package_queries_allowed() ) {
			$this->closer->register_final_close();
			return;
		}
		$this->closer->write_closed_entry();
	}

	/**
	 * Runs the checks of the first write once: the session, then both journal tables.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When a query fails.
	 * @return bool Whether this command is recorded.
	 */
	public function ensure_checked(): bool {
		$first_check    = ! $this->session->is_checked();
		$missing_tables = $this->session->check_once();
		if ( $first_check ) {
			// Journal writes and after-image reads stay in the entry's database.
			$this->journal->use_database( $this->session->database_name() );
			$this->take_autocommit_news();
		}
		if ( array() !== $missing_tables ) {
			// enable creates journal tables; a CREATE TABLE in the middle of a command would commit its transaction.
			$this->entry->mark_not_recorded();
			$this->entry->warn_missing_table( $missing_tables[0] );
		}

		return ! $this->entry->is_not_recorded();
	}

	/**
	 * Names a statement for debug output by class and table, never by its text.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement The statement.
	 * @return string
	 */
	public static function label( Statement $statement ): string {
		return $statement->get_class() . ( null === $statement->get_table() ? '' : ' on ' . $statement->get_table() );
	}

	/**
	 * Adds `transaction` when the last session read found autocommit off.
	 *
	 * Every write of the command may then still be rolled back when the connection closes.
	 */
	private function take_autocommit_news() {
		if ( $this->session->take_autocommit_found_off() ) {
			$this->output( 'Autocommit is off in the session: partial (transaction).' );
			$this->entry->add_reasons( array( Statement::REASON_TRANSACTION ) );
		}
	}

	/**
	 * Sends a debug line.
	 *
	 * @param string $message The text.
	 */
	private function output( string $message ) {
		call_user_func( $this->output, 'debug', $message );
	}
}
