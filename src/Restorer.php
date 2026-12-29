<?php
/**
 * Undoing one entry.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;
use Throwable;

/**
 * Runs `wp undo revert` and `wp undo last`: every check, then the restore in one transaction.
 *
 * See docs/design.md "Undoing".
 *
 * @since 0.1.0
 */
final class Restorer {

	/**
	 * Exit code: an error, a refusal, or the restore did not verify. Nothing was changed.
	 *
	 * @since 0.1.0
	 */
	const EXIT_ERROR = 1;

	/**
	 * Exit code: not restored because of conflicts or a later entry.
	 *
	 * @since 0.1.0
	 */
	const EXIT_CONFLICT = 2;

	/**
	 * Exit code: not restored because the entry is partial or still `recording`.
	 *
	 * @since 0.1.0
	 */
	const EXIT_NOT_RESTORABLE = 3;

	/**
	 * MySQL error numbers of a duplicate key: ER_DUP_ENTRY and ER_DUP_ENTRY_WITH_KEY_NAME.
	 */
	private const DUPLICATE_KEY_ERRORS = array( 1062, 1586 );

	/** @var \wpdb */
	private $database;

	/**
	 * Receives `log`, `warning`, `error` or `success`, and the message.
	 *
	 * @var callable
	 */
	private $output;

	/** @var Journal */
	private $journal;

	/** @var Journal_Reader */
	private $reader;

	/** @var Package_Queries */
	private $queries;

	/** @var Recording_Limits */
	private $limits;

	/** @var Restore_Session */
	private $restore_session;

	/**
	 * The session values read before the restore.
	 *
	 * @var array
	 */
	private $session = array();

	/**
	 * Creates the restorer for a connection.
	 *
	 * @since 0.1.0
	 *
	 * @param \wpdb                 $database The database connection.
	 * @param callable              $output   Receives `log`, `warning`, `error` or `success`, and the message.
	 * @param Recording_Limits|null $limits   The memory guard; the default one when null.
	 */
	public function __construct( $database, callable $output, $limits = null ) {
		$this->database = $database;
		$this->output   = $output;
		$this->journal  = new Journal( $database );
		$this->reader   = new Journal_Reader( $database, $this->journal );
		$this->queries  = new Package_Queries( $database, $this->journal );
		$this->limits   = null === $limits ? new Recording_Limits() : $limits;

		$this->restore_session = new Restore_Session( $database, $this->queries, $output );
	}

	/**
	 * Undoes one entry, or the most recent one, and says what happened.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $entry_id The entry, or null for the most recent entry of the site, whatever its status.
	 * @param bool     $dry_run  Whether to stop after the checks and write nothing.
	 * @param callable $confirm  Receives the question and returns whether to go on; anything but true writes nothing.
	 * @return int The exit code: 0 restored (or restorable, with $dry_run), 1, 2 or 3.
	 */
	public function revert( $entry_id, bool $dry_run, callable $confirm ): int {
		try {
			return $this->checked_revert( $entry_id, $dry_run, $confirm );
		} catch ( RuntimeException $refused ) {
			return $this->fail( self::EXIT_ERROR, $refused->getMessage() );
		} catch ( Throwable $unexpected ) {
			// Before the transaction nothing was written; inside it apply() has rolled back.
			return $this->fail( self::EXIT_ERROR, self::unexpected( $unexpected ) );
		}
	}

	/**
	 * The checks before the transaction, the summary and the confirmation.
	 *
	 * @param int|null $entry_id The entry, or null for the most recent.
	 * @param bool     $dry_run  Whether to stop after the checks.
	 * @param callable $confirm  Asks the user.
	 * @throws RuntimeException When a check cannot run or refuses the undo.
	 */
	private function checked_revert( $entry_id, bool $dry_run, callable $confirm ): int {
		$refusal = Undo_Command::site_refusal_reason( $this->database );
		if ( '' !== $refusal ) {
			call_user_func( $this->output, 'error', $refusal );
			return self::EXIT_ERROR;
		}
		$this->session       = $this->restore_session->read();
		$schema              = new Journal_Schema( $this->database, $this->journal );
		$missing_table_error = $this->queries->run(
			function () use ( $schema ) {
				return $schema->missing_table_error( (int) $this->session['lower_case_table_names'] );
			}
		);
		if ( '' !== $missing_table_error ) {
			return $this->fail( self::EXIT_ERROR, $missing_table_error );
		}
		// The restore locks the entry row and marks it in the transaction: only InnoDB tables of the defined structure can do that.
		$journal_difference = $this->queries->run(
			function () use ( $schema ) {
				return $schema->existing_difference();
			}
		);
		if ( array() !== $journal_difference ) {
			return $this->fail( self::EXIT_ERROR, sprintf( 'The journal table %s does not match the journal definition: %s', Output::printable( $journal_difference['table'] ), Output::printable( $journal_difference['difference'] ) ) );
		}
		$session_refusal = Restore_Session::refusal( $this->session );
		if ( '' !== $session_refusal ) {
			return $this->fail( self::EXIT_ERROR, $session_refusal );
		}

		$blog_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		$entry   = null === $entry_id ? $this->reader->newest_entry( $blog_id ) : $this->reader->entry( (int) $entry_id, $blog_id );
		if ( null === $entry ) {
			return $this->fail( self::EXIT_ERROR, null === $entry_id ? 'This site has no undo entries' : sprintf( 'Entry %d does not exist', $entry_id ) );
		}
		$id          = (int) $entry['id'];
		$entry_name  = null === $entry_id ? sprintf( 'The most recent entry, %d,', $id ) : sprintf( 'Entry %d', $id );
		$next_ready_id = null === $entry_id && Journal::STATUS_UNDONE === (string) $entry['status']
			? $this->reader->newest_ready_entry_before( $id, (int) $blog_id )
			: null;
		$status_code = $this->refuse_status( (string) $entry['status'], $entry, $entry_name, $next_ready_id );
		if ( null !== $status_code ) {
			return $status_code;
		}
		// Before the later-entry check, so that a damaged journal is never reported as a conflict.
		$journal_rows = $this->reader->row_count( $id );
		if ( (int) $entry['row_count'] !== $journal_rows ) {
			return $this->refuse_row_count( $entry_name, $journal_rows, (int) $entry['row_count'] );
		}
		$later_code = $this->refuse_later_entry( $id );
		if ( null !== $later_code ) {
			return $later_code;
		}

		$plan = new Restore_Plan( $this->database, $this->queries, $this->session );
		$this->reader->each_batch( $id, array( $plan, 'check' ) );
		$plan->seal();
		// The count above and these pages are separate reads; check_recheck_count() then ties the rows written to these.
		if ( (int) $entry['row_count'] !== $plan->row_count() ) {
			return $this->refuse_row_count( $entry_name, $plan->row_count(), (int) $entry['row_count'] );
		}
		$table_prefix = isset( $this->database->prefix ) ? (string) $this->database->prefix : '';
		$conflicts    = new Conflicts(
			$this->database,
			$this->queries,
			$this->limits,
			(string) $this->session['character_set_results'],
			(int) $this->session['max_allowed_packet'],
			new Reused_Keys( $this->database, $this->queries, $table_prefix, $this->session )
		);
		if ( $plan->has_timestamp_column() ) {
			$this->restore_session->use_utc();
		}
		try {
			$conflict_count = $this->count_conflicts( $id, $plan, $conflicts, false );
			if ( $conflict_count > 0 ) {
				return $this->fail( self::EXIT_CONFLICT, sprintf( 'Entry %d was not restored: %s changed after the command', $id, self::rows( $conflict_count, 'recorded row' ) ) );
			}
			$this->summarise( $entry, $plan );
			if ( $dry_run ) {
				call_user_func( $this->output, 'success', 'Dry run: nothing was changed.' );
				return 0;
			}
			if ( true !== $confirm( 'Undo this command?' ) ) {
				return $this->fail( self::EXIT_ERROR, 'The undo was not confirmed' );
			}
			return $this->apply( $id, $plan, $conflicts );
		} finally {
			$this->restore_session->restore_time_zone();
		}
	}

	/**
	 * The transaction: lock, check again, write, verify, mark undone, commit.
	 */
	private function apply( int $id, Restore_Plan $plan, Conflicts $conflicts ): int {
		// wpdb reconnects after a lost connection and sends the statement
		// again outside the transaction; without retries it stops instead,
		// and MySQL rolls the transaction back when the connection closes.
		$reconnect_retries = $this->set_reconnect_retries( 0 );
		$connection        = isset( $this->database->dbh ) ? $this->database->dbh : null;
		try {
			$this->restore_session->allow_zero_auto_values();
			$this->queries->run_fixed( 'START TRANSACTION' );
		} catch ( Throwable $not_started ) {
			$this->restore_session->restore_sql_mode();
			$this->set_reconnect_retries( $reconnect_retries );
			return $this->fail( self::EXIT_ERROR, $not_started instanceof RuntimeException ? $not_started->getMessage() : self::unexpected( $not_started ) );
		}
		try {
			return $this->apply_in_transaction( $id, $plan, $conflicts, $connection );
		} catch ( RuntimeException $failed ) {
			return $this->roll_back_and_fail( self::EXIT_ERROR, $failed->getMessage() );
		} catch ( Throwable $unexpected ) {
			return $this->roll_back_and_fail( self::EXIT_ERROR, self::unexpected( $unexpected ) );
		} finally {
			// After the COMMIT or the ROLLBACK, so that the restore's writes ran under the mode.
			$this->restore_session->restore_sql_mode();
			$this->set_reconnect_retries( $reconnect_retries );
		}
	}

	/**
	 * Everything between START TRANSACTION and COMMIT.
	 *
	 * @param int          $id         The entry.
	 * @param Restore_Plan $plan       The checked tables.
	 * @param Conflicts    $conflicts  The conflict check.
	 * @param mixed        $connection The connection object the transaction runs on.
	 * @throws RuntimeException When a statement fails; the caller rolls back.
	 */
	private function apply_in_transaction( int $id, Restore_Plan $plan, Conflicts $conflicts, $connection ): int {
		$status = $this->reader->locked_status( $id );
		if ( Journal::STATUS_READY !== $status ) {
			$this->roll_back_and_fail( self::EXIT_ERROR, '' );
			if ( null === $status ) {
				return $this->fail( self::EXIT_ERROR, sprintf( 'Entry %d no longer exists', $id ) );
			}
			return (int) $this->refuse_status( $status, array( 'partial_reasons' => null ), sprintf( 'Entry %d', $id ) );
		}
		$later_entry = $this->reader->newest_later_entry_touching( $id, (int) $this->session['lower_case_table_names'] );
		if ( null !== $later_entry ) {
			return $this->roll_back_and_fail( self::EXIT_CONFLICT, self::later_entry_message( $id, $later_entry ) );
		}
		$conflict_count = $this->count_conflicts( $id, $plan, $conflicts, true );
		if ( $conflict_count > 0 ) {
			return $this->roll_back_and_fail( self::EXIT_CONFLICT, sprintf( 'Entry %d was not restored: %s changed after the command', $id, self::rows( $conflict_count, 'recorded row' ) ) );
		}
		// The locking reads hold the tables now; a schema change waits for the COMMIT.
		$plan->recheck_tables();
		$this->check_connection( $connection );

		$this->write_rows( $id, $plan, $connection );
		$plan->check_recheck_count();
		$mismatch_count = $this->count_mismatches( $id, $plan, $conflicts );
		if ( $mismatch_count > 0 ) {
			return $this->roll_back_and_fail( self::EXIT_ERROR, sprintf( 'Entry %d was not restored: %s did not match the recorded state after the restore', $id, self::rows( $mismatch_count, 'row' ) ) );
		}
		$this->queries->run(
			function () use ( $id ) {
				$this->journal->mark_undone( $id );
			}
		);
		$this->check_connection( $connection );

		try {
			$this->queries->run_fixed( 'COMMIT' );
		} catch ( RuntimeException $commit_failed ) {
			call_user_func(
				$this->output,
				'error',
				sprintf( "%s. Whether the undo of entry %d was committed is not known: run 'wp undo show %d'. Status undone means the rows were restored, status ready means nothing was changed.", rtrim( $commit_failed->getMessage(), '.' ), $id, $id )
			);
			return self::EXIT_ERROR;
		}

		// Restored rows bypassed the functions that clean the object cache.
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		call_user_func(
			$this->output,
			'success',
			0 === $plan->row_count()
				? sprintf( 'Entry %d had no rows to restore. It is marked undone.', $id )
				: sprintf( 'Restored %s of entry %d.', self::rows( $plan->row_count(), 'row' ), $id )
		);
		return 0;
	}

	/**
	 * Writes every row back, newest first, each batch checked again before it is written.
	 *
	 * @param int          $id         The entry.
	 * @param Restore_Plan $plan       The checked tables.
	 * @param mixed        $connection The connection object the transaction runs on.
	 * @throws RuntimeException When a write fails.
	 */
	private function write_rows( int $id, Restore_Plan $plan, $connection ) {
		$results_charset = (string) $this->session['character_set_results'];
		$this->reader->each_batch(
			$id,
			function ( array $rows ) use ( $plan, $connection, $results_charset ) {
				$plan->recheck( $rows );
				foreach ( $rows as $row ) {
					$details      = $plan->table( $row['table_name'] );
					$quoted_table = $plan->quoted_table( $details );
					if ( 'I' === $row['operation'] ) {
						$statement = Restore_Statements::delete( $this->database, $quoted_table, $details, Row_Image::pk_values( $row['pk_json'] ), $results_charset );
					} else {
						$this->check_memory( Recording_Limits::RESTORE_DECODE_FACTOR * strlen( (string) $row['before_data'] ), 'decode a recorded row of table %s', $details['name'] );
						$before_row = Row_Image::decode_before_data( (string) $row['before_data'] );
						$this->check_memory( Recording_Limits::RESTORE_WRITE_COPIES * Before_Image::fetched_bytes( $before_row ), 'write a row of table %s back', $details['name'] );
						$statement = 'U' === $row['operation']
							? Restore_Statements::update( $this->database, $quoted_table, $details, $before_row, $results_charset )
							: Restore_Statements::insert( $this->database, $quoted_table, $details, $before_row );
						unset( $before_row );
					}
					if ( '' !== $statement ) {
						$this->write( $statement, $details['name'] );
						$this->check_connection( $connection );
					}
				}
			}
		);
	}

	/**
	 * Stops the restore before a step would take PHP close to its memory limit, so that it fails with exit code 1, not a fatal error.
	 *
	 * @param int    $more_bytes The memory the next step is predicted to need.
	 * @param string $step       What the step does, with %s for the table.
	 * @param string $table_name The table.
	 * @throws RuntimeException When the memory guard fires; the caller rolls back.
	 */
	private function check_memory( int $more_bytes, string $step, string $table_name ) {
		if ( $this->limits->memory_would_be_close( $more_bytes ) ) {
			throw new RuntimeException( "PHP's memory limit is too close to " . sprintf( $step, Output::printable( $table_name ) ) );
		}
	}

	/**
	 * Sends one restore write.
	 *
	 * @param string $statement  The statement, without the package marker.
	 * @param string $table_name The table, for the message.
	 * @throws RuntimeException When it fails; the message names the error number only, because the server's message can quote a value.
	 */
	private function write( string $statement, string $table_name ) {
		$this->queries->run(
			function () use ( $statement, $table_name ) {
				$this->database->flush();
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Built by Restore_Statements: values prepared as hex, identifiers quoted by the helper. Restored rows bypass the cache on purpose; it is flushed after the COMMIT.
				if ( false === $this->database->query( $this->queries->text( $statement . Journal::QUERY_MARKER ) ) ) {
					$error_number = Database_State::last_error_number( $this->database );
					if ( in_array( $error_number, self::DUPLICATE_KEY_ERRORS, true ) ) {
						throw new RuntimeException( sprintf( 'A restore write to table %s failed: the database refused a duplicate key%s (MySQL error %d). Rows are written back one at a time, so an entry whose command swapped unique values between rows cannot be undone', Output::printable( $table_name ), self::duplicate_key_name( (string) $this->database->last_error, $table_name ), $error_number ) );
					}
					throw new RuntimeException( sprintf( 'A restore write to table %s failed (MySQL error %d)', Output::printable( $table_name ), $error_number ) );
				}
			}
		);
	}

	/**
	 * Counts and names the conflicting rows of the entry.
	 *
	 * @param int          $id        The entry.
	 * @param Restore_Plan $plan      The checked tables.
	 * @param Conflicts    $conflicts The conflict check.
	 * @param bool         $locking   Whether to lock the rows, inside the transaction.
	 * @throws RuntimeException When a read fails.
	 */
	private function count_conflicts( int $id, Restore_Plan $plan, Conflicts $conflicts, bool $locking ): int {
		$conflict_count = 0;
		$this->reader->each_batch(
			$id,
			function ( array $rows ) use ( $id, $plan, $conflicts, $locking, &$conflict_count ) {
				foreach ( $this->rows_by_table( $plan, $rows ) as $table ) {
					$journal_table_name = (string) $table['rows'][0]['table_name'];
					$recorded_keys      = function ( array $pk_jsons ) use ( $id, $journal_table_name ): array {
						return $this->reader->recorded_keys( $id, $journal_table_name, $pk_jsons, (int) $this->session['lower_case_table_names'] );
					};
					foreach ( $conflicts->find( $plan->quoted_table( $table['details'] ), $table['details'], $table['rows'], $locking, $recorded_keys ) as $conflict ) {
						++$conflict_count;
						call_user_func( $this->output, 'warning', sprintf( 'Conflict: %s %s: %s.', Output::printable( $table['details']['name'] ), Output::printable( $conflict['row']['pk_json'] ), Output::printable( Conflicts::describe_conflict( $conflict ) ) ) );
					}
				}
			}
		);
		return $conflict_count;
	}

	/**
	 * Reads every restored row back, compares it with its before-image, and names those that differ.
	 *
	 * An updated or deleted row must equal its before-image under the
	 * after-hash function, generated columns included; an inserted row must
	 * be gone. The reads lock: inside the transaction a plain read would see
	 * its snapshot instead of the rows just written.
	 *
	 * @param int          $id        The entry.
	 * @param Restore_Plan $plan      The checked tables.
	 * @param Conflicts    $conflicts Reads the rows and hashes them.
	 * @throws RuntimeException When a read fails.
	 */
	private function count_mismatches( int $id, Restore_Plan $plan, Conflicts $conflicts ): int {
		$mismatch_count = 0;
		$this->reader->each_batch(
			$id,
			function ( array $rows ) use ( $plan, $conflicts, &$mismatch_count ) {
				foreach ( $this->rows_by_table( $plan, $rows ) as $table ) {
					$current = $conflicts->current_hashes( $plan->quoted_table( $table['details'] ), $table['details'], array_column( $table['rows'], 'pk_json' ), true );
					foreach ( $table['rows'] as $row ) {
						$current_hash = isset( $current[ $row['pk_json'] ] ) ? $current[ $row['pk_json'] ] : null;
						$restored     = 'I' === $row['operation']
							? null === $current_hash
							: null !== $current_hash && hash_equals( Row_Image::after_hash( Row_Image::decode_before_data( (string) $row['before_data'] ) ), $current_hash );
						if ( ! $restored ) {
							++$mismatch_count;
							call_user_func( $this->output, 'warning', sprintf( 'Mismatch: %s %s does not match its recorded state after the restore.', Output::printable( $table['details']['name'] ), Output::printable( $row['pk_json'] ) ) );
						}
					}
				}
			}
		);
		return $mismatch_count;
	}

	/**
	 * The rows of a batch grouped by table, in the order of the batch.
	 *
	 * @return array[] Each with `details` and `rows`.
	 */
	private function rows_by_table( Restore_Plan $plan, array $rows ): array {
		$tables = array();
		foreach ( $rows as $row ) {
			$details = $plan->table( $row['table_name'] );
			if ( ! isset( $tables[ $details['key'] ] ) ) {
				$tables[ $details['key'] ] = array(
					'details' => $details,
					'rows'    => array(),
				);
			}
			$tables[ $details['key'] ]['rows'][] = $row;
		}
		return array_values( $tables );
	}

	/**
	 * Prints what the undo restores, per table and operation.
	 */
	private function summarise( array $entry, Restore_Plan $plan ) {
		call_user_func( $this->output, 'log', sprintf( 'Entry %d: %s', (int) $entry['id'], Output::printable( (string) $entry['command'] ) ) );
		if ( 0 === $plan->row_count() ) {
			call_user_func( $this->output, 'log', 'It has no rows to restore.' );
			return;
		}
		$counts = $plan->counts();
		call_user_func( $this->output, 'log', sprintf( '%s to restore in %s, no conflicts:', self::rows( $plan->row_count(), 'row' ), self::rows( count( $counts ), 'table' ) ) );
		foreach ( $counts as $table_name => $operations ) {
			$parts = array();
			foreach ( array(
				'U' => '%d to update back',
				'D' => '%d to insert again',
				'I' => '%d to delete',
			) as $operation => $format ) {
				if ( $operations[ $operation ] > 0 ) {
					$parts[] = sprintf( $format, $operations[ $operation ] );
				}
			}
			call_user_func( $this->output, 'log', sprintf( '  %s: %s', Output::printable( (string) $table_name ), implode( ', ', $parts ) ) );
		}
	}

	/**
	 * Refuses an entry that is not `ready`, or returns null for one that is.
	 *
	 * @param string   $status        The entry's status.
	 * @param array    $entry         The entry, for its reasons.
	 * @param string   $name          How the messages name the entry.
	 * @param int|null $next_ready_id The newest older ready entry to name in the hint, or null for no hint.
	 */
	private function refuse_status( string $status, array $entry, string $name, $next_ready_id = null ) {
		switch ( $status ) {
			case Journal::STATUS_READY:
				return null;
			case Journal::STATUS_UNDONE:
				return $this->fail(
					self::EXIT_ERROR,
					null === $next_ready_id
						? sprintf( '%s was already undone', $name )
						: sprintf( '%s was already undone. To undo entry %d, run: wp undo revert %d', $name, $next_ready_id, $next_ready_id )
				);
			case Journal::STATUS_PARTIAL:
				$reasons = isset( $entry['partial_reasons'] ) ? json_decode( (string) $entry['partial_reasons'], true ) : null;
				return $this->fail(
					self::EXIT_NOT_RESTORABLE,
					sprintf( '%s is partial%s: something the command did was not recorded, so it is never restored', $name, is_array( $reasons ) && array() !== $reasons ? ' (' . Output::printable( implode( ', ', array_map( 'strval', $reasons ) ) ) . ')' : '' )
				);
			case Journal::STATUS_RECORDING:
				return $this->fail( self::EXIT_NOT_RESTORABLE, sprintf( '%s still has status recording: its command is still running, or its process ended without closing the entry. It is never restored', $name ) );
			default:
				return $this->fail( self::EXIT_ERROR, sprintf( '%s has the status %s and cannot be undone', $name, Output::printable( $status ) ) );
		}
	}

	/**
	 * Refuses an entry whose journal rows are not its row_count: rows deleted by hand, a partial backup restore, a recreated rows table.
	 *
	 * @param string $name         How the message names the entry.
	 * @param int    $journal_rows The rows the journal holds for it.
	 * @param int    $row_count    The entry's row_count.
	 */
	private function refuse_row_count( string $name, int $journal_rows, int $row_count ): int {
		return $this->fail( self::EXIT_ERROR, sprintf( '%s has %s in the journal, but its row count is %d. The journal was changed after the command, so the entry cannot be undone', $name, self::rows( $journal_rows, 'row' ), $row_count ) );
	}

	/**
	 * Refuses the undo when a later entry that is not undone touched the same rows.
	 *
	 * @throws RuntimeException When the read fails.
	 */
	private function refuse_later_entry( int $id ) {
		$later_entry = $this->reader->newest_later_entry_touching( $id, (int) $this->session['lower_case_table_names'] );
		return null === $later_entry ? null : $this->fail( self::EXIT_CONFLICT, self::later_entry_message( $id, $later_entry ) );
	}

	/**
	 * The message that names the later entry, and asks to undo it first only when it can be undone.
	 *
	 * @param int   $id          The entry.
	 * @param array $later_entry `id` and `status` of the later entry.
	 */
	private static function later_entry_message( int $id, array $later_entry ): string {
		if ( Journal::STATUS_READY === $later_entry['status'] ) {
			return sprintf( 'Entry %d was not restored: entry %d, which is not undone, changed some of the same rows later. Undo entry %d first', $id, $later_entry['id'], $later_entry['id'] );
		}
		return sprintf(
			'Entry %1$d was not restored: entry %2$d, which has status %3$s, changed some of the same rows later. Entry %2$d cannot be undone while it has this status, so entry %1$d cannot be undone either',
			$id,
			$later_entry['id'],
			Output::printable( (string) $later_entry['status'] )
		);
	}

	/**
	 * The message of an error the restore did not expect: its class and message, printable.
	 */
	private static function unexpected( Throwable $unexpected ): string {
		return sprintf( 'The undo stopped on an unexpected %s: %s', get_class( $unexpected ), Output::printable( rtrim( $unexpected->getMessage(), '.' ) ) );
	}

	/**
	 * The name of the index a duplicate key error names, as ` in index <name>`, or '' when the message names none.
	 *
	 * Only the index name is taken from the server's message, never the
	 * value it quotes. MySQL 8.0 writes the key as `<table>.<index>`.
	 */
	private static function duplicate_key_name( string $database_error, string $table_name ): string {
		$marker   = " for key '";
		$position = strrpos( $database_error, $marker );
		if ( false === $position || "'" !== substr( $database_error, -1 ) ) {
			return '';
		}
		$key_name = substr( $database_error, $position + strlen( $marker ), -1 );
		if ( 0 === strpos( $key_name, $table_name . '.' ) ) {
			$key_name = substr( $key_name, strlen( $table_name ) + 1 );
		}
		return '' === $key_name ? '' : ' in index ' . Output::printable( $key_name );
	}

	/**
	 * Sets wpdb's reconnect retries and returns the previous value, or null when wpdb has none.
	 *
	 * @param int|null $retries The retries, or null to leave them.
	 */
	private function set_reconnect_retries( $retries ) {
		if ( null === $retries || ! property_exists( $this->database, 'reconnect_retries' ) ) {
			return null;
		}
		$previous                          = (int) $this->database->reconnect_retries;
		$this->database->reconnect_retries = $retries;
		return $previous;
	}

	/**
	 * Fails when the connection object changed: the transaction would then be gone.
	 *
	 * @param mixed $connection The connection the transaction started on.
	 * @throws RuntimeException When it changed.
	 */
	private function check_connection( $connection ) {
		$current = isset( $this->database->dbh ) ? $this->database->dbh : null;
		if ( $current !== $connection ) {
			throw new RuntimeException( 'The database connection was replaced during the undo, so its transaction is gone' );
		}
	}

	/**
	 * Rolls the transaction back and reports why, or only rolls back when the message is ''.
	 *
	 * Only a ROLLBACK that worked is reported as one; a failed one says that the server rolls back when the process ends.
	 *
	 * @param int    $exit_code The exit code to return.
	 * @param string $message   Why, without "Nothing was changed".
	 */
	private function roll_back_and_fail( int $exit_code, string $message ): int {
		try {
			$this->queries->run_fixed( 'ROLLBACK' );
		} catch ( RuntimeException $rollback_failed ) {
			call_user_func(
				$this->output,
				'error',
				trim( self::sentence( $message ) . ' ' . self::sentence( $rollback_failed->getMessage() ) ) . ' MySQL rolls back the open transaction when this process ends, so nothing is committed.'
			);
			return $exit_code;
		}
		return '' === $message ? $exit_code : $this->fail( $exit_code, self::sentence( $message ) . ' The transaction was rolled back' );
	}

	/**
	 * Reports a refusal or an error after which nothing was changed.
	 *
	 * @param int    $exit_code The exit code to return.
	 * @param string $message   Why.
	 */
	private function fail( int $exit_code, string $message ): int {
		call_user_func( $this->output, 'error', self::sentence( $message ) . ' Nothing was changed.' );
		return $exit_code;
	}

	/**
	 * A message as a sentence: capital first letter, one full stop.
	 */
	private static function sentence( string $message ): string {
		$message = trim( $message );
		return '' === $message ? '' : ucfirst( rtrim( $message, '.' ) ) . '.';
	}

	/**
	 * A count with its noun, `1 row` or `3 rows`.
	 *
	 * @param int    $count The count.
	 * @param string $noun  The noun in the singular.
	 */
	private static function rows( int $count, string $noun ): string {
		return sprintf( '%d %s%s', $count, $noun, 1 === $count ? '' : 's' );
	}
}
