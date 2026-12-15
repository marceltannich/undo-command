<?php
/**
 * Recording the rows of single-table updates, deletes, inserts and upserts.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Decides whether a row write without reasons is recorded row by row, reads
 * the before-image of an update or delete, checks the statement's result,
 * and runs the checks of the closing step. Inserts and upserts pass the same
 * checks and are handed to Insert_Recorder.
 *
 * See docs/design.md "Before-images" and "Checking the result".
 *
 * @since 0.1.0
 */
final class Row_Recorder {

	/**
	 * The only results character set rows are read in, WordPress's own: every
	 * text in the journal is UTF-8, so an entry has one encoding.
	 */
	private const READ_RESULTS = 'utf8mb4';

	/**
	 * Column character sets whose every value converts to utf8mb4 and back
	 * to the same bytes. Others are refused: cp932,
	 * for example, maps two byte sequences to one Unicode character, so one
	 * of them comes back as the other, and swe7 has bytes Unicode lacks.
	 */
	private const ROUND_TRIP_CHARACTER_SETS = array( 'utf8mb4', 'utf8mb3', 'latin1', 'ascii', 'binary' );

	/**
	 * The events whose triggers and foreign key actions each statement class can fire. An upsert may insert or update.
	 */
	private const EVENTS = array(
		Statement::UPDATE => array( 'UPDATE' ),
		Statement::DELETE => array( 'DELETE' ),
		Statement::INSERT => array( 'INSERT' ),
		Statement::UPSERT => array( 'INSERT', 'UPDATE' ),
	);

	/** @var \wpdb */
	private $database;

	/** @var Package_Queries */
	private $queries;

	/** @var Session */
	private $session;

	/** @var Entry */
	private $entry;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/** @var Before_Image */
	private $rows;

	/** @var After_Image */
	private $after_images;

	/** @var Table_Details */
	private $tables;

	/**
	 * Records the rows of inserts and upserts.
	 *
	 * @var Insert_Recorder
	 */
	private $inserts;

	/**
	 * Reads the counts of the last statement, see Statement_Counts::of_connection().
	 *
	 * @var callable
	 */
	private $read_counts;

	/**
	 * The result check of the last recorded statement, until it is settled.
	 *
	 * @var array|null
	 */
	private $pending_check = null;

	/**
	 * A delete's check that every row is gone, waiting until package queries may run.
	 *
	 * @var array|null
	 */
	private $waiting_gone_check = null;

	/**
	 * How often wpdb::set_sql_mode() ran, which sends a statement past the filter.
	 *
	 * @var int
	 */
	private $sql_mode_changes = 0;

	/**
	 * The last value this process wrote to the `cron` option, serialised as stored, or null.
	 *
	 * @var string|null
	 */
	private $cron_value = null;

	/**
	 * Creates the row recorder of one command.
	 *
	 * @since 0.1.0
	 *
	 * @param \wpdb             $database     The database connection.
	 * @param Package_Queries   $queries      Sends the package's queries.
	 * @param Session           $session      The session tracking.
	 * @param Entry             $entry        The entry.
	 * @param Transaction_State $transactions What is known about transactions.
	 * @param Before_Image      $rows         The before-images.
	 * @param After_Image       $after_images The after-images, read at close.
	 * @param callable|null     $read_counts  Reads the counts of the last statement from the connection;
	 *                                        Statement_Counts::of_connection() when null. Only tests pass one.
	 */
	public function __construct( $database, Package_Queries $queries, Session $session, Entry $entry, Transaction_State $transactions, Before_Image $rows, After_Image $after_images, $read_counts = null ) {
		$this->database     = $database;
		$this->queries      = $queries;
		$this->session      = $session;
		$this->entry        = $entry;
		$this->transactions = $transactions;
		$this->rows         = $rows;
		$this->after_images = $after_images;
		$this->tables       = new Table_Details( $database, $queries );
		$this->inserts      = new Insert_Recorder( $database, $session, $entry, $rows );
		$this->read_counts  = null === $read_counts ? array( Statement_Counts::class, 'of_connection' ) : $read_counts;
	}

	/**
	 * Records the rows a row write without reasons is about to change.
	 *
	 * Called in the statement's own filter, after the session check and the
	 * exclusions. Every problem becomes a reason; nothing stops the statement.
	 *
	 * @since 0.1.0
	 *
	 * @param Statement $statement An update, delete, insert or upsert without reasons.
	 * @throws RuntimeException When a read or journal write fails, which stops recording.
	 */
	public function record( Statement $statement ) {
		$label = $statement->get_class() . ' on ' . $statement->get_table();

		if ( ! $this->session->package_queries_allowed() ) {
			// A result the command reads next would be replaced; the rows cannot be read now.
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'a result the command reads next must stay' );
			return;
		}
		if ( $this->transactions->may_be_open() ) {
			// A read inside the command's transaction can fix its snapshot early; the entry is partial with `transaction` anyway.
			$this->entry->give( $label, array( Statement::REASON_TRANSACTION ), $this->transactions->is_unknown() ? 'the transaction state is unknown, no before-image' : 'a transaction may be open, no before-image' );
			return;
		}

		$current_database = $this->current_database();
		if ( $current_database !== $this->session->database_name() ) {
			$this->entry->give( $label, array( Recorder::REASON_OTHER_CONNECTION ), 'the connection uses another database' );
			return;
		}

		try {
			$details = $this->tables->of( (string) $statement->get_table(), $current_database, $this->session->lower_case_table_names() );
		} catch ( RuntimeException $lookup_error ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'the table details could not be read' );
			return;
		} catch ( InvalidArgumentException $refused_identifier ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'an identifier could not be quoted' );
			return;
		}

		$reason = Table_Details::reason_for( $details, self::EVENTS[ $statement->get_class() ] );
		if ( '' !== $reason ) {
			$why = Table_Details::unsupported_because( $details );
			$this->entry->give( $label, array( $reason ), Statement::REASON_UNSUPPORTED_STATEMENT === $reason && '' !== $why ? $why : 'from the table details' );
			return;
		}
		if ( Table_Details::has_timestamp_column( $details ) && ! $this->session->has_utc_time_zone() ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'a TIMESTAMP column prints in a session time zone other than UTC' );
			return;
		}
		if ( ( Statement::UPDATE === $statement->get_class() || Statement::UPSERT === $statement->get_class() ) && ! self::set_columns_are_recordable( $statement, $details ) ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'the SET names a primary key column or a column SELECT * leaves out' );
			return;
		}
		if ( ! self::results_lose_nothing( $details, $this->session->character_set_results() ) ) {
			$this->entry->give( $label, array( Recorder::REASON_CHARSET ), 'rows are read only as utf8mb4 from character sets that convert to it without loss' );
			return;
		}

		$this->rows->use_session( $this->session->character_set_results(), $this->session->max_allowed_packet() );
		if ( Statement::INSERT === $statement->get_class() || Statement::UPSERT === $statement->get_class() ) {
			$prepared = $this->inserts->record( $statement, $details, $label );
			if ( null !== $prepared ) {
				$this->entry->create_before_insert();
				$this->pending_check = array_merge(
					$prepared,
					array(
						'class'      => $statement->get_class(),
						'details'    => $details,
						'connection' => $this->connection_id(),
						'sql_mode'   => $this->sql_mode_changes,
						'counts'     => null,
					)
				);
			}
			return;
		}

		$result = $this->rows->read(
			$statement->get_where(),
			Statement::quote_identifier( (string) $statement->get_table() ),
			$details,
			Statement::UPDATE === $statement->get_class() ? 'U' : 'D',
			$this->excludes_option_rows( $statement, $details ),
			function () {
				$this->entry->write_open();
			}
		);

		$this->entry->count_excluded( $result['excluded'] );
		$this->entry->debug(
			sprintf(
				'%s: %d %s read, %d recorded, %d excluded, %d recorded before.',
				$label,
				$result['found'],
				1 === $result['found'] ? 'row' : 'rows',
				$result['recorded'],
				$result['excluded'],
				$result['already_touched']
			)
		);
		if ( array() !== $result['reasons'] ) {
			$this->entry->give( $label, array_values( array_unique( $result['reasons'] ) ), 'a key cannot be sent back exactly, a read would not fit into max_allowed_packet, or a row the read found was not fetched' );
		}
		if ( '' !== $result['stopped'] ) {
			$this->entry->stop_at_limit( Recording_Limits::WARNINGS[ $result['stopped'] ] );
			return;
		}
		if ( ! $result['complete'] ) {
			// The rows found are not all known, so the counts cannot be checked.
			return;
		}

		$this->pending_check = array(
			'class'      => $statement->get_class(),
			'found'      => $result['found'],
			'keys'       => $result['keys'],
			'details'    => $details,
			'connection' => $this->connection_id(),
			'sql_mode'   => $this->sql_mode_changes,
			'counts'     => null,
		);
	}

	/**
	 * Whether rows of the options table with an excluded name are left out of this statement's before-image.
	 *
	 * Not when the update's `SET` names `option_name` or `option_id`: it may
	 * turn a transient into an ordinary option, which the entry must hold.
	 */
	private function excludes_option_rows( Statement $statement, array $details ): bool {
		if ( array() === Table_Details::matching_names( $details['name'], array( (string) $this->database->options ), $this->session->lower_case_table_names() ) ) {
			return false;
		}
		$set_columns = array_map( 'strtolower', $statement->get_set_columns() );
		return ! in_array( 'option_name', $set_columns, true ) && ! in_array( 'option_id', $set_columns, true );
	}

	/**
	 * Reads the counts of the recorded statement from mysqli, once, before any package query.
	 *
	 * Called at the first filter call after the statement and in the closer.
	 *
	 * @since 0.1.0
	 */
	public function read_counts() {
		if ( null === $this->pending_check || null !== $this->pending_check['counts'] ) {
			return;
		}
		$counts = call_user_func( $this->read_counts, $this->database );
		if ( null === $counts ) {
			$this->pending_check = null;
			return;
		}
		$this->pending_check['counts'] = $counts;
	}

	/**
	 * Forgets the result check: the statement did not run as the filter saw it.
	 *
	 * @since 0.1.0
	 */
	public function forget_pending_check() {
		$this->pending_check = null;
	}

	/**
	 * Compares the counts of the recorded statement with its before-image.
	 *
	 * @since 0.1.0
	 */
	public function settle() {
		$check               = $this->pending_check;
		$this->pending_check = null;
		if ( null === $check || null === $check['counts'] ) {
			return;
		}
		$counts = $check['counts'];
		$label  = $check['class'] . ' on ' . $check['details']['name'];

		if ( $counts['connection'] !== $check['connection'] || $check['sql_mode'] !== $this->sql_mode_changes ) {
			$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), 'the counts belong to another statement' );
			return;
		}
		if ( 0 !== $counts['errno'] ) {
			$this->entry->debug( sprintf( '%s: the statement failed, its result is not checked.', $label ) );
			return;
		}
		if ( Statement::INSERT === $check['class'] || Statement::UPSERT === $check['class'] ) {
			$this->inserts->settle( $check, $label );
			return;
		}
		if ( Statement::UPDATE === $check['class'] ) {
			// Rows matched, not rows changed: a row that matches but keeps its values still matched.
			if ( $counts['matched'] !== $check['found'] ) {
				$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%s rows matched, %d read', null === $counts['matched'] ? 'unknown' : (string) $counts['matched'], $check['found'] ) );
			}
			return;
		}
		if ( $counts['affected'] !== $check['found'] ) {
			$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows deleted, %d read', $counts['affected'], $check['found'] ) );
			return;
		}
		if ( array() !== $check['keys'] ) {
			$this->waiting_gone_check = $check;
		}
	}

	/**
	 * Runs a delete's check that every row it read is gone, when package queries may run and no transaction may be open.
	 *
	 * @since 0.1.0
	 *
	 * @throws RuntimeException When the read fails, which stops recording.
	 */
	public function run_waiting_checks() {
		if ( null === $this->waiting_gone_check || ! $this->session->package_queries_allowed() || $this->transactions->may_be_open() ) {
			// Inside a transaction the read would fix the command's snapshot early; the check waits until it ends.
			return;
		}
		$check                    = $this->waiting_gone_check;
		$this->waiting_gone_check = null;

		$existing = $this->rows->count_existing( $this->session->database_name(), $check['details'], $check['keys'] );
		if ( $existing > 0 ) {
			$this->entry->give( 'delete on ' . $check['details']['name'], array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows it read still exist', $existing ) );
		}
	}

	/**
	 * Notes that wpdb::set_sql_mode() ran: counts read after it belong to its statement.
	 *
	 * @since 0.1.0
	 */
	public function note_sql_mode_set() {
		++$this->sql_mode_changes;
	}

	/**
	 * Keeps the last value this process wrote to the `cron` option.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value The value as the option API received it.
	 */
	public function note_cron_value( $value ) {
		$this->cron_value = (string) maybe_serialize( $value );
	}

	/**
	 * The checks of the closing step, after the last ROLLBACK: after-images and `cron`.
	 *
	 * None after recording stopped with `recording_error`. The session is
	 * read again first: when it now returns a table's rows with loss, or
	 * uses another database, no after-image is read, and the rows keep the
	 * operation they were written with and no hash. A failure becomes
	 * `recording_error`.
	 *
	 * @since 0.1.0
	 *
	 * @param int $entry_id The entry.
	 */
	public function final_checks( int $entry_id ) {
		if ( in_array( Recorder::REASON_RECORDING_ERROR, $this->entry->reasons(), true ) ) {
			return;
		}
		try {
			$results_now = $this->rows->written_row_count() > 0 ? $this->results_for_after_images() : null;
			if ( null !== $results_now ) {
				// Keys go back in the character set the results come in now.
				$outcome = $this->after_images->write( $entry_id, $this->session->database_name(), $results_now );
				if ( $outcome['not_fetched'] > 0 ) {
					$this->entry->give( 'close', array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows found by key were not returned by the row read', $outcome['not_fetched'] ) );
				}
				if ( $outcome['gone_unseen'] > 0 && array() === $this->entry->reasons() ) {
					// An UPDATE, INSERT or upsert never deletes a row; whatever did was not seen.
					$this->entry->give( 'close', array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows that no recorded delete found are gone', $outcome['gone_unseen'] ) );
				}
				if ( $outcome['drop_difference'] > 0 && ! $this->entry->counts_rows_from_journal() ) {
					// The counts kept in memory would name rows the journal does not hold; the journal's own count is true.
					$this->entry->count_rows_from_journal();
					$this->entry->fail( new RuntimeException( 'deleting the rows dropped at close removed another number of journal rows than it named' ) );
				}
				if ( '' !== $outcome['stopped'] ) {
					$this->entry->give( 'close', array( Recorder::REASON_SIZE_LIMIT ), 'the memory guard stopped the after-images' );
					$this->entry->warn_once( 'limit', Recording_Limits::WARNINGS[ $outcome['stopped'] ] );
				}
			}
			if ( null !== $this->cron_value && $this->current_cron_value() !== $this->cron_value ) {
				$this->entry->give( 'option cron', array( Recorder::REASON_CRON_CHANGED ), 'another process wrote it during the command' );
			}
		} catch ( Throwable $close_error ) {
			$this->entry->fail( $close_error );
		}//end try
	}

	/**
	 * The results character set when the session still reads the recorded tables exactly, after a change past the filter; null otherwise.
	 *
	 * Adds `other_connection` when the connection uses another database
	 * now, `charset` when the results character set loses characters of a
	 * recorded table, and `unsupported_statement` when a recorded table has
	 * a TIMESTAMP column and the time zone is not UTC.
	 *
	 * @throws RuntimeException When the session cannot be read.
	 */
	private function results_for_after_images() {
		$now     = $this->session->read_values_for_rows();
		$reasons = array();
		if ( $now['database_name'] !== $this->session->database_name() ) {
			$reasons[] = Recorder::REASON_OTHER_CONNECTION;
		}
		foreach ( $this->rows->written_tables() as $details ) {
			if ( ! self::results_lose_nothing( $details, $now['character_set_results'] ) ) {
				$reasons[] = Recorder::REASON_CHARSET;
			}
			if ( Table_Details::has_timestamp_column( $details ) && ! $now['time_zone_is_utc'] ) {
				$reasons[] = Statement::REASON_UNSUPPORTED_STATEMENT;
			}
		}
		if ( array() === $reasons ) {
			return $now['character_set_results'];
		}
		$this->entry->give( 'close', array_values( array_unique( $reasons ) ), 'the session changed since the rows were read, no after-images' );
		return null;
	}

	/**
	 * Whether the `SET` of an update or the `ON DUPLICATE KEY UPDATE` of an upsert names no primary key column and no column `SELECT *` leaves out.
	 *
	 * Column names compare without regard to case, as the server does.
	 */
	private static function set_columns_are_recordable( Statement $statement, array $details ): bool {
		$primary_key     = array_map( 'strtolower', $details['primary_key'] );
		$visible_columns = array();
		foreach ( $details['columns'] as $column_name => $column ) {
			if ( ! $column['invisible'] ) {
				$visible_columns[] = strtolower( (string) $column_name );
			}
		}
		foreach ( $statement->get_set_columns() as $set_column ) {
			$set_column = strtolower( $set_column );
			if ( in_array( $set_column, $primary_key, true ) || ! in_array( $set_column, $visible_columns, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether rows of the table are read now as every other row of the entry: as UTF-8, without loss.
	 *
	 * The results character set must be utf8mb4, and every character column
	 * must use a character set that round-trips through it (utf8mb4, utf8mb3,
	 * latin1, ascii, binary). Binary strings arrive as their bytes.
	 */
	private static function results_lose_nothing( array $details, string $character_set_results ): bool {
		if ( self::READ_RESULTS !== self::character_set_name( $character_set_results ) ) {
			return false;
		}
		foreach ( $details['columns'] as $column ) {
			if ( null !== $column['character_set'] && ! in_array( self::character_set_name( $column['character_set'] ), self::ROUND_TRIP_CHARACTER_SETS, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A character set name as both servers mean it: `utf8` is `utf8mb3`.
	 */
	private static function character_set_name( string $name ): string {
		$name = strtolower( $name );
		return 'utf8' === $name ? 'utf8mb3' : $name;
	}

	/**
	 * The database the connection uses now, read before each before-image.
	 *
	 * @throws RuntimeException When the query fails.
	 */
	private function current_database(): string {
		return (string) $this->queries->run(
			function () {
				$this->database->flush();
				$database_name = $this->database->get_var( $this->queries->text( 'SELECT DATABASE()' . Journal::QUERY_MARKER ) );
				if ( '' !== trim( (string) $this->database->last_error ) ) {
					throw new RuntimeException( 'the current database could not be read' );
				}
				return $database_name;
			}
		);
	}

	/**
	 * The `cron` option as stored now, in the entry's database.
	 *
	 * @throws RuntimeException When the query fails.
	 */
	private function current_cron_value() {
		$query = $this->queries->text(
			'SELECT option_value FROM ' . Key_Queries::qualified_table( $this->session->database_name(), (string) $this->database->options )
			. $this->database->prepare( ' WHERE option_name = %s LIMIT 1', 'cron' ) . Journal::QUERY_MARKER
		);
		return $this->queries->run(
			function () use ( $query ) {
				$this->database->flush();
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted by the helper, the value prepared.
				$value = $this->database->get_var( $query );
				if ( '' !== trim( (string) $this->database->last_error ) ) {
					throw new RuntimeException( 'the cron option could not be read' );
				}
				return $value;
			}
		);
	}

	/**
	 * The identity of the connection object, or 0 without one.
	 */
	private function connection_id(): int {
		return isset( $this->database->dbh ) && is_object( $this->database->dbh ) ? spl_object_id( $this->database->dbh ) : 0;
	}
}
