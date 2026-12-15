<?php
/**
 * The journal entry of the command being recorded.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;
use Throwable;

/**
 * Holds what the entry knows while the command runs and writes it to the journal.
 *
 * The entry row is created at the first thing to record, never while a
 * transaction may be open and never in the filter of a statement that reads
 * a result a package query would replace. Every write problem becomes a
 * warning and the reason `recording_error`; nothing in here throws to the
 * command.
 *
 * @since 0.1.0
 */
final class Entry {

	/** @var \wpdb */
	private $database;

	/** @var Journal */
	private $journal;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/** @var Session */
	private $session;

	/** @var Package_Queries */
	private $queries;

	/** @var Output */
	private $output;

	/** @var Before_Image */
	private $rows;

	/**
	 * The masked command line.
	 *
	 * @var string
	 */
	private $command_line = '';

	/**
	 * When recording started, UTC.
	 *
	 * @var string
	 */
	private $started_at = '';

	/**
	 * The operating system user that runs WP-CLI.
	 *
	 * @var string
	 */
	private $system_user = '';

	/**
	 * The entry's id once its row exists.
	 *
	 * @var int|null
	 */
	private $entry_id = null;

	/**
	 * Reason names in first-seen order.
	 *
	 * @var string[]
	 */
	private $reasons = array();

	/**
	 * How many of the reasons are in the journal.
	 *
	 * @var int
	 */
	private $stored_reason_count = 0;

	/**
	 * Excluded statements and rows.
	 *
	 * @var int
	 */
	private $excluded_count = 0;

	/**
	 * Whether this command is not recorded at all: a journal table is missing,
	 * or the entry row could not be written.
	 *
	 * @var bool
	 */
	private $not_recorded = false;

	/**
	 * Whether recording stopped after an error. Transactions are still
	 * followed, so that the journal writes that remain wait when they must.
	 *
	 * @var bool
	 */
	private $stopped = false;

	/**
	 * Whether the closer ran. A write after it is a late write.
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * Whether row_count and byte_count are read from the journal at close instead of the counts kept in memory.
	 *
	 * @var bool
	 */
	private $count_from_journal = false;

	/**
	 * Warnings already printed, by kind.
	 *
	 * @var bool[]
	 */
	private $warned = array();

	/**
	 * Creates the entry of one command.
	 *
	 * @since 0.1.0
	 *
	 * @param \wpdb             $database     The database connection.
	 * @param Journal           $journal      The journal on the same connection.
	 * @param Transaction_State $transactions What is known about transactions.
	 * @param Session           $session      The session tracking.
	 * @param Package_Queries   $queries      Sends the package's queries.
	 * @param Output            $output       Where warnings and debug lines go.
	 * @param Before_Image      $rows         The before-images of the command.
	 */
	public function __construct( $database, Journal $journal, Transaction_State $transactions, Session $session, Package_Queries $queries, Output $output, Before_Image $rows ) {
		$this->database     = $database;
		$this->journal      = $journal;
		$this->transactions = $transactions;
		$this->session      = $session;
		$this->queries      = $queries;
		$this->output       = $output;
		$this->rows         = $rows;
	}

	/**
	 * Takes the start of recording: when it started, the command line and the system user.
	 *
	 * @since 0.1.0
	 *
	 * @param string $command_line The masked command line.
	 */
	public function begin( string $command_line ) {
		$this->command_line = $command_line;
		$this->started_at   = gmdate( 'Y-m-d H:i:s' );
		$this->system_user  = self::system_user();
	}

	/**
	 * The entry's id, once its row exists.
	 *
	 * @since 0.1.0
	 *
	 * @return int|null
	 */
	public function id() {
		return $this->entry_id;
	}

	/**
	 * Forgets the entry's id after a ROLLBACK removed the row.
	 *
	 * @since 0.1.0
	 */
	public function forget_id() {
		$this->entry_id = null;
	}

	/**
	 * The reasons collected so far, in first-seen order.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public function reasons(): array {
		return $this->reasons;
	}

	/**
	 * The number of excluded statements and rows so far.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	public function excluded_count(): int {
		return $this->excluded_count;
	}

	/**
	 * Counts excluded statements or rows; a negative number takes them back.
	 *
	 * @since 0.1.0
	 *
	 * @param int $count How many.
	 */
	public function count_excluded( int $count ) {
		$this->excluded_count += $count;
	}

	/**
	 * Whether this command is not recorded at all.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_not_recorded(): bool {
		return $this->not_recorded;
	}

	/**
	 * Marks the command as not recorded at all.
	 *
	 * @since 0.1.0
	 */
	public function mark_not_recorded() {
		$this->not_recorded = true;
	}

	/**
	 * Whether recording stopped.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_stopped(): bool {
		return $this->stopped;
	}

	/**
	 * Whether the closer ran.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_closed(): bool {
		return $this->closed;
	}

	/**
	 * Marks the entry as closed: later writes are late writes.
	 *
	 * @since 0.1.0
	 */
	public function mark_closed() {
		$this->closed = true;
	}

	/**
	 * Adds reasons once each, in first-seen order, and writes new ones to the journal.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $reasons Reason names.
	 */
	public function add_reasons( array $reasons ) {
		$added = false;
		foreach ( $reasons as $reason ) {
			if ( ! in_array( $reason, $this->reasons, true ) ) {
				$this->reasons[] = $reason;
				$added           = true;
			}
		}

		if ( $added && ! $this->closed ) {
			$this->write_open();
		}
	}

	/**
	 * Whether there is anything to record: a reason, or a row.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function has_something_to_record(): bool {
		return array() !== $this->reasons || $this->rows->has_rows();
	}

	/**
	 * Whether something is due for the journal: the entry row, a reason, or held rows.
	 *
	 * @param bool $all_held_rows Whether every held row is due, or only a full batch of them.
	 */
	private function has_unwritten( bool $all_held_rows ): bool {
		if ( null === $this->entry_id ) {
			return $this->has_something_to_record();
		}
		return count( $this->reasons ) > $this->stored_reason_count || ( $all_held_rows ? $this->rows->has_held_rows() : $this->rows->has_full_batch() );
	}

	/**
	 * Stops recording because the size limit or the memory guard fired.
	 *
	 * No more before-images are read. Rows held in memory are written as far
	 * as the memory guard lets the journal writes run, and the rest are
	 * dropped, so that the memory goes back to the command. Only the warning
	 * of the limit that stopped recording prints.
	 *
	 * @since 0.1.0
	 *
	 * @param string $warning Recording_Limits::SIZE_WARNING or MEMORY_WARNING.
	 */
	public function stop_at_limit( string $warning ) {
		if ( $this->stopped ) {
			return;
		}
		$this->stopped = true;
		// Rows held so far are within the size limit; write_held() asks the memory guard before each batch.
		$this->write_open( true );
		$dropped = $this->rows->drop_held();

		$this->output->debug( sprintf( 'Recording stopped at a limit, %d held rows dropped: partial (size_limit).', $dropped ) );
		$this->add_reasons( array( Recorder::REASON_SIZE_LIMIT ) );
		$this->warn_once( 'limit', $warning );
	}

	/**
	 * Writes the closing state of the entry row: status, end time, reasons, counts.
	 *
	 * @since 0.1.0
	 *
	 * @param string $status Journal::STATUS_READY or Journal::STATUS_PARTIAL.
	 * @throws Throwable When the write fails.
	 */
	public function write_closing_state( string $status ) {
		$this->queries->run(
			function () use ( $status ) {
				$totals = $this->count_from_journal
					? $this->journal->row_totals( $this->entry_id )
					: array(
						'rows'  => $this->rows->written_row_count(),
						'bytes' => $this->rows->written_byte_count(),
					);
				$this->journal->close_entry( $this->entry_id, gmdate( 'Y-m-d H:i:s' ), $status, $this->reasons, $this->excluded_count, $totals['rows'], $totals['bytes'] );
			}
		);
	}

	/**
	 * Takes row_count and byte_count from the journal from now on.
	 *
	 * After a ROLLBACK of a transaction the recorder did not see, journal
	 * rows written inside it are gone, and the counts kept in memory would
	 * name rows the journal does not hold.
	 *
	 * @since 0.1.0
	 */
	public function count_rows_from_journal() {
		$this->count_from_journal = true;
	}

	/**
	 * Whether row_count and byte_count are taken from the journal instead of the counts kept in memory.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function counts_rows_from_journal(): bool {
		return $this->count_from_journal;
	}

	/**
	 * Whether the entry row is still in the journal, after a ROLLBACK that may have removed it.
	 *
	 * @since 0.1.0
	 *
	 * @throws Throwable When the read fails.
	 * @return bool
	 */
	public function row_exists(): bool {
		return (bool) $this->queries->run(
			function () {
				return $this->journal->entry_exists( $this->entry_id );
			}
		);
	}

	/**
	 * Drops the rows held for a batch and says how many went.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	public function drop_held_rows(): int {
		return $this->rows->drop_held();
	}

	/**
	 * The journal the entry is written to.
	 *
	 * @since 0.1.0
	 *
	 * @return Journal
	 */
	public function journal(): Journal {
		return $this->journal;
	}

	/**
	 * Notes that all reasons are in the journal, after a closing write.
	 *
	 * @since 0.1.0
	 */
	public function note_reasons_stored() {
		$this->stored_reason_count = count( $this->reasons );
	}

	/**
	 * Creates the entry row, stores new reasons and writes full batches of held rows, unless a transaction may be open.
	 *
	 * Rows are held across statements and written once they fill a batch;
	 * with $all_held_rows every held row is written, before a statement
	 * that may open a transaction, so that their journal writes still
	 * commit on their own. Never throws: a failure becomes a warning.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $all_held_rows Whether to write every held row, not only full batches.
	 */
	public function write_open( bool $all_held_rows = false ) {
		// Called at every filter call: the cheap question first.
		if ( ! $this->has_unwritten( $all_held_rows ) || $this->transactions->may_be_open() || $this->not_recorded || ! $this->session->package_queries_allowed() ) {
			return;
		}

		if ( null === $this->entry_id ) {
			if ( ! $this->create() ) {
				return;
			}
		} elseif ( count( $this->reasons ) > $this->stored_reason_count ) {
			$reasons = $this->reasons;
			try {
				$this->queries->run(
					function () use ( $reasons ) {
						$this->journal->update_entry_reasons( $this->entry_id, $reasons );
					}
				);
				$this->stored_reason_count = count( $reasons );
			} catch ( Throwable $journal_error ) {
				if ( ! $this->tables_went_missing() ) {
					$this->fail( $journal_error );
				}
				return;
			}
		}

		$this->write_held_rows( $all_held_rows );
	}

	/**
	 * Writes every held row at close, after the closer's ROLLBACK if it sent one.
	 *
	 * Rows are only read and recorded while no transaction may be open, so
	 * every held row belongs to a write that committed on its own. The
	 * closer commits these writes with the entry's closing write.
	 *
	 * @since 0.1.0
	 */
	public function write_held_rows_at_close() {
		if ( null !== $this->entry_id ) {
			$this->write_held_rows( true );
		}
	}

	/**
	 * Writes held rows of the existing entry row; a memory stop or a failed write becomes a warning.
	 *
	 * @param bool $all_held_rows Whether to write every held row, not only full batches.
	 */
	private function write_held_rows( bool $all_held_rows ) {
		if ( $this->not_recorded || ! ( $all_held_rows ? $this->rows->has_held_rows() : $this->rows->has_full_batch() ) ) {
			return;
		}
		if ( '' !== $this->journal->insert_id_restore_error() ) {
			// A later journal INSERT would hide the failed restore from the command's next read of LAST_INSERT_ID().
			return;
		}
		try {
			$within_memory = $this->rows->write_held( $this->entry_id, $all_held_rows );
			$this->note_restore_error();
			if ( ! $within_memory ) {
				$this->stop_at_limit( Recording_Limits::MEMORY_WARNING );
			}
		} catch ( Throwable $journal_error ) {
			if ( ! $this->tables_went_missing() ) {
				$this->fail( $journal_error );
			}
		}
	}

	/**
	 * Creates the entry row in the filter of an insert or upsert that will be recorded, before it is sent.
	 *
	 * Its row is only known once the statement has run, at the next
	 * statement; a process killed before that still leaves a `recording`
	 * entry. The closer deletes the entry again when the statement inserted
	 * nothing and the entry holds nothing else.
	 *
	 * @since 0.1.0
	 */
	public function create_before_insert() {
		if ( null === $this->entry_id && ! $this->not_recorded && ! $this->transactions->may_be_open() && $this->session->package_queries_allowed() ) {
			$this->create();
		}
	}

	/**
	 * Deletes the entry row at close when it holds nothing: no row and no reason.
	 *
	 * Never while a transaction may be open, where the delete could be rolled back; the entry then stays `recording`.
	 *
	 * @since 0.1.0
	 */
	public function delete_if_empty() {
		if ( null === $this->entry_id || $this->not_recorded || $this->has_something_to_record() || $this->transactions->may_be_open() ) {
			return;
		}
		try {
			$this->queries->run(
				function () {
					$this->journal->delete_empty_entry( $this->entry_id );
				}
			);
			$this->entry_id = null;
		} catch ( Throwable $journal_error ) {
			$this->output->debug( 'The empty entry could not be deleted and stays recording: ' . self::error_text( $journal_error ) );
		}
	}

	/**
	 * Writes the entry row with status `recording`.
	 *
	 * @since 0.1.0
	 *
	 * @return bool Whether the row exists now.
	 */
	public function create(): bool {
		$reasons = $this->reasons;
		try {
			$this->entry_id            = $this->queries->run(
				function () use ( $reasons ) {
					return $this->journal->create_entry(
						array(
							'blog_id'        => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0,
							'wp_user'        => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
							'system_user'    => $this->system_user,
							'command'        => $this->command_line,
							'started_at'     => $this->started_at,
							'reasons'        => $reasons,
							'excluded_count' => $this->excluded_count,
						)
					);
				}
			);
			$this->stored_reason_count = count( $reasons );
			$this->note_restore_error();
			return true;
		} catch ( Throwable $entry_error ) {
			if ( ! $this->tables_went_missing() ) {
				$this->not_recorded = true;
				$this->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', self::error_text( $entry_error ) ) );
			}
			return false;
		}//end try
	}

	/**
	 * Stops recording when the last journal INSERT could not set LAST_INSERT_ID() back.
	 *
	 * The command's next statement may read the journal's id. Whatever left
	 * the value changed may have changed the session too, so the state of
	 * transactions counts as unknown and the journal writes wait.
	 */
	private function note_restore_error() {
		$restore_error = $this->journal->insert_id_restore_error();
		if ( '' !== $restore_error ) {
			$this->transactions->mark_unknown();
			$this->fail( new RuntimeException( $restore_error ) );
		}
	}

	/**
	 * After a failed journal write: whether a journal table is gone.
	 *
	 * That happens with `wp db clean`. If so, the missing-table warning says so.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function tables_went_missing(): bool {
		try {
			$missing_tables = $this->queries->run(
				function () {
					return ( new Journal_Schema( $this->database, $this->journal ) )->missing_tables_for( $this->session->lower_case_table_names() );
				}
			);
		} catch ( Throwable $lookup_error ) {
			return false;
		}
		if ( array() === $missing_tables ) {
			return false;
		}

		$this->not_recorded = true;
		$this->warn_missing_table( $missing_tables[0] );
		return true;
	}

	/**
	 * Prints the missing-table warning once.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table_name The missing table.
	 */
	public function warn_missing_table( string $table_name ) {
		$this->warn_once( 'missing_table', sprintf( "Recording is on, but the journal table %s is missing. This command is not recorded. Run 'wp undo enable' to recreate it.", $table_name ) );
	}

	/**
	 * Stops recording after an error and marks the entry with `recording_error`.
	 *
	 * Runs once; the warning prints once. When the entry row itself cannot
	 * be written, the "could not record" warning prints instead.
	 *
	 * @since 0.1.0
	 *
	 * @param Throwable $error What went wrong.
	 */
	public function fail( Throwable $error ) {
		if ( $this->stopped ) {
			return;
		}
		$this->stopped = true;

		$this->output->debug( 'Recording stopped after an error: partial (recording_error).' );
		$this->add_reasons( array( Recorder::REASON_RECORDING_ERROR ) );
		if ( ! $this->not_recorded ) {
			$this->warn_once( 'recording_error', sprintf( 'wp undo stopped recording this command: %s. The entry is marked partial.', self::error_text( $error ) ) );
		}
	}

	/**
	 * Prints a warning once per kind.
	 *
	 * @since 0.1.0
	 *
	 * @param string $kind    Kind of warning.
	 * @param string $message The text.
	 */
	public function warn_once( string $kind, string $message ) {
		if ( isset( $this->warned[ $kind ] ) ) {
			return;
		}
		$this->warned[ $kind ] = true;
		$this->output->warning( $message );
	}

	/**
	 * The message of an error for a warning, without a final full stop.
	 *
	 * @since 0.1.0
	 *
	 * @param Throwable $error The error.
	 * @return string
	 */
	public static function error_text( Throwable $error ): string {
		$message = rtrim( trim( $error->getMessage() ), '.' );
		return '' === $message ? get_class( $error ) : $message;
	}

	/**
	 * Marks the entry partial with $reasons and says why under `--debug=undo`.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $label   The statement, as Statement_Router::label() names it.
	 * @param string[] $reasons Reason names.
	 * @param string   $why     Why, without values.
	 */
	public function give( string $label, array $reasons, string $why ) {
		$this->debug( sprintf( '%s: partial (%s), %s.', $label, implode( ', ', $reasons ), $why ) );
		$this->add_reasons( $reasons );
	}

	/**
	 * Sends a line to `--debug=undo`. It never holds a value.
	 *
	 * @since 0.1.0
	 *
	 * @param string $message The text.
	 */
	public function debug( string $message ) {
		$this->output->debug( $message );
	}

	/**
	 * Prints the "Recorded as" line.
	 *
	 * @since 0.1.0
	 *
	 * @param string $message The text.
	 */
	public function report( string $message ) {
		$this->output->log( $message );
	}

	/**
	 * The operating system user that runs WP-CLI, at most 64 bytes of valid UTF-8.
	 */
	private static function system_user(): string {
		$user_name = '';
		if ( function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
			$user_info = posix_getpwuid( posix_geteuid() );
			if ( is_array( $user_info ) && isset( $user_info['name'] ) ) {
				$user_name = (string) $user_info['name'];
			}
		}
		if ( '' === $user_name ) {
			$user_name = (string) get_current_user();
		}

		// A cut in the middle of a character would make the INSERT fail in
		// strict mode, so up to three more bytes of a split character go.
		$user_name = substr( Command_Line::valid_utf8( $user_name ), 0, 64 );
		foreach ( array( 0, 1, 2, 3 ) as $dropped_bytes ) {
			$shortened_name = substr( $user_name, 0, strlen( $user_name ) - $dropped_bytes );
			if ( 1 === preg_match( '//u', $shortened_name ) ) {
				return $shortened_name;
			}
		}

		return '';
	}
}
