<?php
/**
 * Closing the entry when the command ends.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use Throwable;

/**
 * The two-step close of docs/design.md "Close".
 *
 * The shutdown function registered when the package loads closes at once
 * after a fatal error and otherwise defers itself to the end of the queue.
 * At a normal end with a transaction possibly open, the closing state is
 * written into that transaction and the final closing write (ROLLBACK,
 * write, COMMIT) waits for one more shutdown function. Nothing here throws
 * and nothing calls exit.
 *
 * @since 1.0.0
 */
final class Entry_Closer {

	/**
	 * How much the closer raises memory_limit to finish after memory ran out, in bytes.
	 */
	private const MEMORY_MARGIN = 33554432;

	/**
	 * Error types after which PHP runs shutdown functions but WordPress's own
	 * fatal error handler ends the process with `exit`.
	 */
	private const FATAL_ERROR_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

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
	 * Sends the package's queries.
	 *
	 * @var Package_Queries
	 */
	private $queries;

	/**
	 * Receives `warning`, `log` or `debug`, and the message.
	 *
	 * @var callable
	 */
	private $output;

	/**
	 * Settles what ran since the filter last returned; may throw.
	 *
	 * @var callable
	 */
	private $catch_up;

	/**
	 * The before-images of the command.
	 *
	 * @var Before_Image
	 */
	private $rows;

	/**
	 * Reads after-images and runs the checks of the closing step; never throws.
	 *
	 * @var callable
	 */
	private $final_checks;

	/**
	 * Whether a closing write asked for one more closing write at the end of the shutdown queue.
	 *
	 * @var bool
	 */
	private $final_close_registered = false;

	/**
	 * Whether the final closing write ran.
	 *
	 * @var bool
	 */
	private $finished = false;

	/**
	 * Whether the "Recorded as" line was printed.
	 *
	 * @var bool
	 */
	private $reported = false;

	/**
	 * Deletes old entries after the closing write.
	 *
	 * @var Retention
	 */
	private $retention;

	/**
	 * Whether this process pruned already.
	 *
	 * @var bool
	 */
	private $pruned = false;

	/**
	 * Whether the entry row was created inside a transaction that may still be rolled back.
	 *
	 * @var bool
	 */
	private $entry_created_in_transaction = false;

	/**
	 * Creates the closer of one entry.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb             $database     The database connection.
	 * @param Journal           $journal      The journal.
	 * @param Entry             $entry        The entry.
	 * @param Transaction_State $transactions What is known about transactions.
	 * @param Package_Queries   $queries      Sends the package's queries.
	 * @param callable          $output       Receives `warning`, `log` or `debug` and a message.
	 * @param callable          $catch_up     Settles what ran since the filter last returned.
	 * @param Before_Image      $rows         The before-images of the command.
	 * @param callable          $final_checks Reads after-images and runs the checks of the closing step, given the
	 *                                        entry id; called after the last ROLLBACK, before the closing write.
	 * @param Retention         $retention    Deletes old entries after the closing write.
	 */
	public function __construct( $database, Journal $journal, Entry $entry, Transaction_State $transactions, Package_Queries $queries, callable $output, callable $catch_up, Before_Image $rows, callable $final_checks, Retention $retention ) {
		$this->retention    = $retention;
		$this->rows         = $rows;
		$this->final_checks = $final_checks;
		$this->database     = $database;
		$this->journal      = $journal;
		$this->entry        = $entry;
		$this->transactions = $transactions;
		$this->queries      = $queries;
		$this->output       = $output;
		$this->catch_up     = $catch_up;
	}

	/**
	 * The closer's first turn on shutdown: closes at once after a fatal error, otherwise defers.
	 *
	 * After a fatal error WordPress's handler ends the process with `exit`,
	 * so the entry is closed now. Otherwise the closer registers itself
	 * again, which puts it after WordPress's `shutdown` action.
	 *
	 * @since 1.0.0
	 *
	 * @param array|null $last_error What error_get_last() returned.
	 */
	public function on_shutdown( $last_error ) {
		if ( is_array( $last_error ) && 0 !== ( (int) $last_error['type'] & self::FATAL_ERROR_TYPES ) ) {
			$this->close_with_memory_margin( false );
			return;
		}

		register_shutdown_function( array( $this, 'close_at_end_of_queue' ) );
	}

	/**
	 * The closer's second turn, at the end of the shutdown queue. Registered as a shutdown function.
	 *
	 * @since 1.0.0
	 */
	public function close_at_end_of_queue() {
		$this->close_with_memory_margin( true );
	}

	/**
	 * Closes the entry and prints the "Recorded as" line. Never throws, never calls exit.
	 *
	 * @since 1.0.0
	 */
	public function close() {
		if ( $this->entry->is_closed() ) {
			return;
		}
		$this->catch_up_or_fail();

		// The filter stays added; a write that still arrives is a late write.
		$this->entry->mark_closed();
		$this->write_closed_entry();
	}

	/**
	 * Closes the entry at a normal end, when shutdown functions registered later may still commit.
	 *
	 * With a transaction possibly open, a ROLLBACK here would take away work
	 * that a later shutdown function commits. So the closing state is written
	 * into the open transaction, without ROLLBACK or COMMIT: if the command
	 * commits later, the entry commits with it. The final closing write waits
	 * for one more shutdown function at the end of the queue (close_again()).
	 * Without a transaction the entry is closed now.
	 *
	 * @since 1.0.0
	 */
	public function close_at_normal_end() {
		if ( $this->entry->is_closed() ) {
			return;
		}
		$this->catch_up_or_fail();

		if ( $this->entry->is_not_recorded() || ! $this->entry->has_something_to_record() || ! ( $this->transactions->may_be_open() || $this->autocommit_is_off() ) ) {
			$this->close();
			return;
		}

		$this->entry->mark_closed();
		$this->output( 'debug', 'A transaction may be open: the entry is written into it and closed again at the end of the shutdown queue.' );
		$created_now = null === $this->entry->id();
		if ( ! $created_now || $this->entry->create() ) {
			// The final ROLLBACK removes a row created here unless the command commits first.
			$this->entry_created_in_transaction = $created_now;
			try {
				$this->queries->run(
					function () {
						$this->journal->close_entry( $this->entry->id(), gmdate( 'Y-m-d H:i:s' ), Journal::STATUS_PARTIAL, $this->entry->reasons(), $this->entry->excluded_count(), $this->rows->written_row_count(), $this->rows->written_byte_count() );
					}
				);
			} catch ( Throwable $close_error ) {
				// close_again() tries once more and warns if it fails too.
				$this->output( 'debug', 'The closing write inside the transaction failed: ' . Entry::error_text( $close_error ) );
			}
		}
		$this->register_final_close();
	}

	/**
	 * Writes the closed entry for the last time, at the end of the shutdown queue. Registered as a shutdown function.
	 *
	 * By now every shutdown function registered before it has run. A
	 * transaction still open would be rolled back when the connection
	 * closes, so this closer rolls it back, writes and commits.
	 *
	 * @since 1.0.0
	 */
	public function close_again() {
		if ( $this->finished ) {
			return;
		}
		$this->finished = true;
		try {
			call_user_func( $this->catch_up );
		} catch ( Throwable $settle_error ) {
			$this->transactions->mark_unknown();
		}
		$this->write_closed_entry();
	}

	/**
	 * Asks for one more closing write at the end of the shutdown queue, once per turn.
	 *
	 * A late write that arrives after the final closing write ran asks again.
	 *
	 * @since 1.0.0
	 */
	public function register_final_close() {
		if ( $this->final_close_registered && ! $this->finished ) {
			return;
		}
		$this->final_close_registered = true;
		$this->finished               = false;
		register_shutdown_function( array( $this, 'close_again' ) );
	}

	/**
	 * Writes the entry as closed, and prints the "Recorded as" line once its write is committed.
	 *
	 * When a transaction may be open, it is rolled back first, so that the
	 * journal writes are not part of it; MySQL would roll it back when the
	 * connection closes anyway. The journal writes are committed afterwards,
	 * because `SET autocommit = 0` outlives the ROLLBACK. If the ROLLBACK
	 * fails, nothing is written: the entry keeps status `recording`.
	 *
	 * Once the closing write is committed, and only when no transaction
	 * may be open and autocommit is on, old entries are pruned, once per
	 * process.
	 *
	 * @since 1.0.0
	 */
	public function write_closed_entry() {
		if ( $this->entry->is_not_recorded() ) {
			return;
		}
		if ( ! $this->entry->has_something_to_record() ) {
			// An entry created before an insert that then inserted nothing.
			$this->entry->delete_if_empty();
			return;
		}

		try {
			$transaction_seen = $this->transactions->may_be_open();
			$roll_back        = $transaction_seen || $this->autocommit_is_off();
			if ( $roll_back ) {
				$this->queries->run_fixed( 'ROLLBACK' );
				$this->transactions->note_rollback();
				if ( ! $transaction_seen ) {
					// Autocommit was turned off past the filter: the held rows may belong to writes the ROLLBACK took back,
					// and journal rows written since then went with it. The entry cannot be complete.
					$dropped = $this->rows->drop_held();
					$this->output( 'debug', sprintf( 'Autocommit was off at close without a transaction the recorder saw, %d held rows dropped: partial (transaction).', $dropped ) );
					$this->entry->add_reasons( array( Statement::REASON_TRANSACTION ) );
				}
				if ( $this->entry_created_in_transaction && ! $this->queries->run(
					function () {
						return $this->journal->entry_exists( $this->entry->id() );
					}
				) ) {
					// The row was created inside the transaction the ROLLBACK removed.
					$this->entry->forget_id();
				}
				$this->entry_created_in_transaction = false;
			}
		} catch ( Throwable $rollback_error ) {
			$this->entry->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', Entry::error_text( $rollback_error ) ) );
			return;
		}//end try

		if ( null === $this->entry->id() && ( ! $this->entry->has_something_to_record() || ! $this->entry->create() ) ) {
			return;
		}

		// Held rows belong to writes made while no transaction could be open, which committed on their own.
		$this->entry->write_held_rows_at_close();
		// After the last ROLLBACK, so that the after-images describe what stays.
		call_user_func( $this->final_checks, $this->entry->id() );
		$reasons = $this->entry->reasons();
		$status  = array() === $reasons ? Journal::STATUS_READY : Journal::STATUS_PARTIAL;

		try {
			$this->queries->run(
				function () use ( $status, $reasons ) {
					$this->journal->close_entry( $this->entry->id(), gmdate( 'Y-m-d H:i:s' ), $status, $reasons, $this->entry->excluded_count(), $this->rows->written_row_count(), $this->rows->written_byte_count() );
				}
			);
			$this->entry->note_reasons_stored();
			if ( $roll_back ) {
				$this->queries->run_fixed( 'COMMIT' );
			}
		} catch ( Throwable $close_error ) {
			if ( ! $this->entry->tables_went_missing() ) {
				// The entry keeps status `recording` and is never restored.
				$this->entry->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', Entry::error_text( $close_error ) ) );
			}
			return;
		}

		if ( ! $this->reported ) {
			$this->reported = true;
			$this->output(
				'log',
				array() === $reasons
					? sprintf( 'Recorded as undo entry %d.', $this->entry->id() )
					: sprintf( 'Recorded as undo entry %d (partial: %s).', $this->entry->id(), implode( ', ', $reasons ) )
			);
		}
		if ( ! $roll_back ) {
			// A transaction may be open or autocommit off whenever a ROLLBACK was needed: then a later command prunes.
			$this->prune();
		}
	}

	/**
	 * Deletes entries older than 30 days, once per process; a failure stops it and prints the warning once.
	 *
	 * The entry is closed already, so a failure changes neither the entry nor the exit code.
	 */
	private function prune() {
		if ( $this->pruned ) {
			return;
		}
		$this->pruned = true;
		try {
			$deleted = $this->queries->run(
				function () {
					return $this->retention->prune( $this->journal, time() );
				}
			);
			if ( $deleted['entries'] > 0 || $deleted['rows'] > 0 ) {
				$this->output( 'debug', sprintf( 'Deleted %d entries and %d rows older than %d days.', $deleted['entries'], $deleted['rows'], Retention::DAYS ) );
			}
		} catch ( Throwable $prune_error ) {
			$this->entry->warn_once( 'prune', sprintf( Retention::FAILURE_WARNING, (int) $prune_error->getCode() ) );
		}
	}

	/**
	 * Closes the entry with room to work after memory ran out, and puts the limit back.
	 *
	 * Without the reset, WP-CLI 2.12 changed the exit code after memory
	 * exhaustion from 255 to 1.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $normal_end Whether the command ended without a fatal error, so that shutdown functions
	 *                         registered later may still commit its transaction.
	 */
	public function close_with_memory_margin( bool $normal_end ) {
		$original_limit = (string) ini_get( 'memory_limit' );
		$limit_bytes    = self::bytes( $original_limit );
		$raised         = false;
		if ( $limit_bytes > 0 ) {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Raised for the closer only and set back below.
			$raised = false !== ini_set( 'memory_limit', (string) ( $limit_bytes + self::MEMORY_MARGIN ) );
		}

		try {
			if ( $normal_end ) {
				$this->close_at_normal_end();
			} else {
				$this->close();
			}
		} catch ( Throwable $close_error ) {
			$this->entry->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', Entry::error_text( $close_error ) ) );
		} finally {
			if ( $raised ) {
				// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Sets back the value the command had.
				ini_set( 'memory_limit', $original_limit );
			}
		}
	}

	/**
	 * A memory_limit value in bytes, or 0 for no limit or a value that cannot be read.
	 *
	 * @since 1.0.0
	 *
	 * @param string $memory_limit The ini value, such as `128M`.
	 * @return int
	 */
	public static function bytes( string $memory_limit ): int {
		$memory_limit = trim( $memory_limit );
		if ( '' === $memory_limit || '-1' === $memory_limit ) {
			return 0;
		}

		$number = (int) $memory_limit;
		switch ( strtolower( substr( $memory_limit, -1 ) ) ) {
			case 'g':
				$number *= 1024;
				// Falls through.
			case 'm':
				$number *= 1024;
				// Falls through.
			case 'k':
				$number *= 1024;
		}

		return max( 0, $number );
	}

	/**
	 * Settles what ran since the filter last returned; a failure stops recording.
	 */
	private function catch_up_or_fail() {
		try {
			call_user_func( $this->catch_up );
		} catch ( Throwable $settle_error ) {
			$this->transactions->mark_unknown();
			$this->entry->fail( $settle_error );
		}
	}

	/**
	 * Whether the server says autocommit is off, which a statement the recorder could not follow may have done.
	 *
	 * @return bool True also when the question fails: a ROLLBACK outside a transaction changes nothing.
	 */
	private function autocommit_is_off(): bool {
		try {
			$autocommit = $this->queries->run(
				function () {
					return $this->database->get_var( $this->queries->text( 'SELECT @@SESSION.autocommit' . Journal::QUERY_MARKER ) );
				}
			);
		} catch ( Throwable $read_error ) {
			return true;
		}

		return '1' !== (string) $autocommit;
	}

	/**
	 * Sends a message to the output.
	 *
	 * @param string $kind    `warning`, `log` or `debug`.
	 * @param string $message The text.
	 */
	private function output( string $kind, string $message ) {
		call_user_func( $this->output, $kind, $message );
	}
}
