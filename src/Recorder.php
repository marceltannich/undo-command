<?php
/**
 * Recording of one WP-CLI command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use Throwable;
use WP_CLI;

/**
 * Watches the `query` filter while a command runs and keeps its journal entry.
 *
 * The lifecycle follows docs/design.md "When": registered when the package
 * file loads, started in `after_wp_load` when the checks on every run pass,
 * closed by a shutdown function that defers itself to the end of the queue.
 * The user's command always runs and exits as it would without the package:
 * every problem in here becomes a warning and a partial entry.
 *
 * What each statement means for the entry is Statement_Router's; rows of
 * statements without reasons are recorded by Row_Recorder.
 *
 * @since 1.0.0
 */
final class Recorder {

	/**
	 * Reason: the session's SQL mode does not allow reading statement text safely.
	 *
	 * @since 1.0.0
	 */
	const REASON_SQL_MODE = 'sql_mode';

	/**
	 * Reason: the connection's character set does not allow reading statement text safely.
	 *
	 * @since 1.0.0
	 */
	const REASON_CHARSET = 'charset';

	/**
	 * Reason: a journal write or the recorder itself failed.
	 *
	 * @since 1.0.0
	 */
	const REASON_RECORDING_ERROR = 'recording_error';

	/**
	 * Reason: a `wp db` command that sends SQL past the recorder ran in the recorded process.
	 *
	 * @since 1.0.0
	 */
	const REASON_BYPASS_COMMAND = 'bypass_command';

	/**
	 * Reason: a write went through another database connection than `$wpdb`'s, or to another database after `$wpdb->select()`.
	 *
	 * @since 1.0.0
	 */
	const REASON_OTHER_CONNECTION = 'other_connection';

	/**
	 * Reason: the database changed a different number of rows than the before-image read.
	 *
	 * @since 1.0.0
	 */
	const REASON_ROWS_MISMATCH = 'rows_mismatch';

	/**
	 * Reason: the size limit or the memory guard stopped recording.
	 *
	 * @since 1.0.0
	 */
	const REASON_SIZE_LIMIT = 'size_limit';

	/**
	 * Reason: another process wrote the `cron` option during the command.
	 *
	 * @since 1.0.0
	 */
	const REASON_CRON_CHANGED = 'cron_changed_during_command';

	/**
	 * The `wp db` commands that send SQL without the recorder seeing all of it.
	 *
	 * @since 1.0.0
	 */
	const BYPASS_COMMANDS = array( 'db query', 'db import', 'db reset', 'db drop', 'db clean', 'db cli' );

	/**
	 * How many call frames the look for the statement's wpdb object reads.
	 */
	private const CALLER_FRAMES = 12;

	/**
	 * The recorder of this process, once recording has started.
	 *
	 * @var Recorder|null
	 */
	private static $process_recorder = null;

	/**
	 * Whether `after_wp_load` was handled. One recording per process: a
	 * nested `WP_CLI::runcommand()` with `launch => false` stays in the outer entry.
	 *
	 * @var bool
	 */
	private static $start_attempted = false;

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
	 * Receives output: `warning`, `log` or `debug`, and the message.
	 *
	 * @var callable
	 */
	private $output;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/**
	 * Sends the package's queries and recognises them in the filter.
	 *
	 * @var Package_Queries
	 */
	private $queries;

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
	 * The two-step close.
	 *
	 * @var Entry_Closer
	 */
	private $closer;

	/**
	 * Records the rows of updates and deletes.
	 *
	 * @var Row_Recorder
	 */
	private $row_recorder;

	/**
	 * Decides what each statement of `$wpdb` that is not a read means for the entry.
	 *
	 * @var Statement_Router
	 */
	private $router;

	/**
	 * The last statement that was not a read, until it is settled.
	 *
	 * @var Pending_Statement
	 */
	private $pending;

	/**
	 * What `$wpdb` really sent, to notice a filter that ran after this one and changed a statement.
	 *
	 * @var Sent_Statements
	 */
	private $sent;

	/**
	 * Creates a recorder that has not started yet.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb                 $database The database connection.
	 * @param Journal               $journal  The journal on the same connection.
	 * @param callable|null         $output   Receives `warning`, `log` or `debug` and a message. WP-CLI's output when null.
	 * @param Recording_Limits|null $limits    The size limit and the memory guard; only tests pass lower ones.
	 * @param Retention|null        $retention The prune at close; only tests pass lower caps.
	 * @param callable|null         $counts    Reads the counts of the last statement from the connection;
	 *                                         only tests pass one, see Statement_Counts::of_connection().
	 */
	public function __construct( $database, Journal $journal, $output = null, $limits = null, $retention = null, $counts = null ) {
		$this->database     = $database;
		$this->journal      = $journal;
		$this->output       = null === $output ? Output::wp_cli() : $output;
		$this->transactions = new Transaction_State();
		$this->sent         = new Sent_Statements();
		$this->pending      = new Pending_Statement();
		$this->queries      = new Package_Queries( $database, $journal );
		$this->session      = new Session( $database, $journal, $this->transactions, $this->queries, $this->output );
		$limits             = null === $limits ? new Recording_Limits() : $limits;
		$rows               = new Before_Image( $database, $journal, $this->queries, $limits );
		$this->entry        = new Entry( $database, $journal, $this->transactions, $this->session, $this->queries, $this->output, $rows );
		$this->row_recorder = new Row_Recorder( $database, $this->queries, $this->session, $this->entry, $this->transactions, $rows, new After_Image( $journal, $this->queries, $limits, $rows ), $this->output, $counts );
		$this->closer       = new Entry_Closer(
			$database,
			$journal,
			$this->entry,
			$this->transactions,
			$this->queries,
			$this->output,
			function () {
				$this->catch_up();
			},
			$rows,
			function ( int $entry_id ) {
				$this->row_recorder->final_checks( $entry_id );
			},
			null === $retention ? new Retention() : $retention
		);
		$this->router       = new Statement_Router( $database, $journal, $this->session, $this->entry, $this->transactions, $this->row_recorder, $this->closer, $this->sent, $this->output );
		$this->queries->send_deferred_reasons_to(
			function ( array $reasons ) {
				$this->output( 'debug', sprintf( 'A statement ran inside a package query: partial (%s).', implode( ', ', $reasons ) ) );
				$this->entry->add_reasons( $reasons );
			}
		);
	}

	/**
	 * Registers the closer and the start of recording. Called when the package file loads.
	 *
	 * The closer is registered now, before WordPress registers its fatal
	 * error handler, so that it runs first after a fatal error. Until
	 * recording starts it returns at once.
	 *
	 * @since 1.0.0
	 */
	public static function register() {
		register_shutdown_function( array( self::class, 'close_on_shutdown' ) );
		WP_CLI::add_hook( 'after_wp_load', array( self::class, 'start' ) );
	}

	/**
	 * Starts recording for this process if the checks on every run pass. Hooked to `after_wp_load`.
	 *
	 * @since 1.0.0
	 */
	public static function start() {
		if ( self::$start_attempted ) {
			return;
		}
		self::$start_attempted = true;

		try {
			global $wpdb;
			$runner = WP_CLI::get_runner();

			self::$process_recorder = self::start_if_enabled(
				$wpdb,
				(array) $runner->arguments,
				(array) $runner->assoc_args,
				(array) $runner->extra_config,
				null,
				isset( $GLOBALS['argv'] ) && is_array( $GLOBALS['argv'] ) ? array_slice( $GLOBALS['argv'], 1 ) : null
			);
		} catch ( Throwable $start_error ) {
			WP_CLI::warning( sprintf( 'wp undo could not record this command: %s.', Entry::error_text( $start_error ) ) );
		}
	}

	/**
	 * Runs the checks on every run and, when they pass, starts a recorder and adds its filter.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb         $database      The database connection.
	 * @param array         $arguments     The runner's positional arguments of the outer command.
	 * @param array         $assoc_args    The runner's associative arguments of the outer command.
	 * @param array         $extra_config  The runner's extra config, which holds the `env` section of wp-cli.yml.
	 * @param callable|null $output        See __construct().
	 * @param array|null    $raw_arguments The command line as typed, see Command_Line::mask().
	 * @return Recorder|null The started recorder, or null when this command is not recorded.
	 */
	public static function start_if_enabled( $database, array $arguments, array $assoc_args, array $extra_config, $output = null, $raw_arguments = null ) {
		$output = null === $output ? Output::wp_cli() : $output;

		$option_value = is_multisite() ? get_site_option( Command::ENABLED_OPTION ) : get_option( Command::ENABLED_OPTION );
		$config_value = isset( $extra_config['env'] ) && is_array( $extra_config['env'] ) && array_key_exists( 'WP_CLI_UNDO', $extra_config['env'] )
			? $extra_config['env']['WP_CLI_UNDO']
			: null;

		$decision = Run_Checks::decide(
			$option_value,
			getenv( 'WP_CLI_UNDO' ),
			$config_value,
			$arguments,
			static function () use ( $database ) {
				return Command::site_refusal_reason( $database );
			}
		);
		if ( '' !== $decision['warning'] ) {
			$output( 'warning', $decision['warning'] );
		}
		$output( 'debug', $decision['debug'] );
		if ( ! $decision['record'] ) {
			return null;
		}

		$recorder = new self( $database, new Journal( $database ), $output );
		$recorder->begin( Command_Line::mask( $arguments, $assoc_args, Sensitive_Arguments::of_command( $arguments ), $raw_arguments ) );
		$recorder->attach();

		return $recorder;
	}

	/**
	 * Closes the entry when PHP shuts down. Registered when the package file loads.
	 *
	 * See Entry_Closer::on_shutdown().
	 *
	 * @since 1.0.0
	 */
	public static function close_on_shutdown() {
		if ( null !== self::$process_recorder ) {
			self::$process_recorder->closer->on_shutdown( error_get_last() );
		}
	}

	/**
	 * Takes the start of recording: when it started, the command line and the system user.
	 *
	 * @since 1.0.0
	 *
	 * Asks a drop-in that sends reads to replicas (HyperDB, LudicrousDB) to
	 * send them to the server that takes the writes, so that before-images
	 * and after-images are read where the writes happen.
	 *
	 * @param string $command_line The masked command line.
	 */
	public function begin( string $command_line ) {
		$this->entry->begin( $command_line );
		if ( method_exists( $this->database, 'send_reads_to_masters' ) ) {
			$this->database->send_reads_to_masters();
		}
	}

	/**
	 * Adds the `query` filter, the hook that notices wpdb::set_sql_mode(), and the hooks for the `wp db` commands.
	 *
	 * The filter has the last priority, so that it sees the statement after
	 * the filters added before it. A filter added later at the same priority
	 * runs after it; a statement it changes is noticed when the next
	 * statement arrives (see note_statement_changed_after_the_filter()).
	 *
	 * @since 1.0.0
	 */
	public function attach() {
		// What wpdb ran before recording started is not a statement a later filter changed.
		$this->sent->start( isset( $this->database->last_query ) ? $this->database->last_query : null );
		add_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		add_filter( 'incompatible_sql_modes', array( $this, 'mark_session_stale' ), PHP_INT_MAX );
		add_action( 'add_option_cron', array( $this, 'note_cron_value' ), PHP_INT_MAX, 2 );
		add_action( 'update_option_cron', array( $this, 'note_cron_value' ), PHP_INT_MAX, 2 );
		foreach ( self::BYPASS_COMMANDS as $bypass_command ) {
			WP_CLI::add_hook( 'before_invoke:' . $bypass_command, array( $this, 'mark_bypass_command' ) );
		}
	}

	/**
	 * Marks the session as changed. Hooked to `incompatible_sql_modes`, which wpdb::set_sql_mode() applies.
	 *
	 * The method wpdb::set_sql_mode() sends its SET with mysqli_query(),
	 * past the `query` filter; this filter is the one trace it leaves.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $incompatible_modes The modes, returned unchanged.
	 * @return mixed
	 */
	public function mark_session_stale( $incompatible_modes ) {
		// Every wpdb object applies this filter when it connects; only $wpdb's own call changes $wpdb's session.
		if ( $this->sent_by_own_connection() ) {
			$this->session->mark_stale();
			$this->row_recorder->note_sql_mode_set();
		}
		return $incompatible_modes;
	}

	/**
	 * Keeps the last value this process wrote to `cron`. Hooked to `add_option_cron` and `update_option_cron`.
	 *
	 * Both actions pass the new value second: `add_option_cron` passes the
	 * option name first, `update_option_cron` the old value.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $first_argument The option name or the old value, unused.
	 * @param mixed $value          The value written.
	 */
	public function note_cron_value( $first_argument, $value ) {
		if ( ! $this->entry->is_closed() ) {
			$this->row_recorder->note_cron_value( $value );
		}
	}

	/**
	 * Looks at one statement before it runs. Hooked to the `query` filter.
	 *
	 * Returns the query unchanged in every case. A read costs the prefix
	 * check in Statement::parse() and a few checks on properties.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The statement.
	 * @return string The same statement.
	 */
	public function filter_query( $query ) {
		if ( $this->queries->is_running() ) {
			$this->note_statement_during_own_query( $query );
			return $query;
		}
		if ( $this->entry->is_not_recorded() || ! is_string( $query ) ) {
			return $query;
		}

		try {
			$statement = Statement::parse( $query );
			$is_read   = Statement::READ === $statement->get_class();
			// Read before any package query, which would turn wpdb's check on again.
			$checked_by_wpdb = ! $is_read && Database_State::checks_text_before_sending( $this->database, $query );
			$this->session->begin_statement( $query, Statement_Router::is_recorded_row_by_row( $statement ), in_array( $statement->get_class(), Statement_Router::ROW_WRITES, true ), ! $checked_by_wpdb );
			$this->catch_up( $is_read ? $query : null );
			if ( $is_read ) {
				// Whether $wpdb sent it shows at the next filter call, without a look at the call stack.
				$this->sent->note_read( $query );
				return $query;
			}
			if ( ! $this->sent_by_own_connection() ) {
				$this->router->observe_other_connection( $statement );
				return $query;
			}
			$this->sent->note_statement( $query, $statement );
			if ( ! $this->entry->is_closed() && Transaction_State::may_open( $statement, $query ) ) {
				// Inside the transaction a journal write would wait or be rolled back with it; the held rows go now.
				$this->entry->write_open( true );
			}

			try {
				if ( $this->entry->is_closed() ) {
					$this->router->observe_late( $statement );
				} elseif ( ! $this->entry->is_stopped() ) {
					$this->router->observe( $statement );
				}
			} finally {
				// The statement runs after this filter returns; it is settled
				// at the next statement or in the closer.
				$this->pending->note( $statement, $query, $this->last_query(), $checked_by_wpdb ? Database_State::text_check_reads( $this->database, $query ) : array() );
			}
		} catch ( InvalidArgumentException $refused_identifier ) {
			// Statement::quote_identifier() refused a name for a package query.
			$this->output( 'debug', 'An identifier could not be quoted: partial (unsupported_statement).' );
			$this->entry->add_reasons( array( Statement::REASON_UNSUPPORTED_STATEMENT ) );
		} catch ( Throwable $recorder_error ) {
			// "When unsure it is open": the journal writes wait.
			$this->transactions->mark_unknown();
			$this->entry->fail( $recorder_error );
		} finally {
			$this->session->end_statement();
		}//end try

		return $query;
	}

	/**
	 * Marks the entry partial with `bypass_command`. Hooked to `before_invoke` of the `wp db` commands.
	 *
	 * Prints nothing and never blocks the command.
	 *
	 * @since 1.0.0
	 */
	public function mark_bypass_command() {
		if ( $this->entry->is_closed() || $this->entry->is_not_recorded() || $this->entry->is_stopped() ) {
			return;
		}

		try {
			$this->catch_up();
			if ( ! $this->router->ensure_checked() ) {
				return;
			}
			$this->output( 'debug', 'A wp db command that bypasses the recorder runs: partial (bypass_command).' );
			$this->entry->add_reasons( array( self::REASON_BYPASS_COMMAND ) );
		} catch ( InvalidArgumentException $refused_identifier ) {
			$this->entry->add_reasons( array( self::REASON_BYPASS_COMMAND, Statement::REASON_UNSUPPORTED_STATEMENT ) );
		} catch ( Throwable $recorder_error ) {
			$this->entry->fail( $recorder_error );
		}
	}

	/**
	 * Closes the entry and prints the "Recorded as" line. Never throws, never calls exit.
	 *
	 * @since 1.0.0
	 */
	public function close() {
		$this->closer->close();
	}

	/**
	 * Closes the entry at a normal end, when shutdown functions registered later may still commit.
	 *
	 * Called by the closer's second turn; public for tests of the two-step
	 * close. See Entry_Closer::close_at_normal_end().
	 *
	 * @since 1.0.0
	 */
	public function close_at_normal_end() {
		$this->closer->close_at_normal_end();
	}

	/**
	 * Writes the closed entry for the last time, at the end of the shutdown queue.
	 *
	 * See Entry_Closer::close_again().
	 *
	 * @since 1.0.0
	 */
	public function close_again() {
		$this->closer->close_again();
	}

	/**
	 * The reasons collected so far, in first-seen order.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function reasons(): array {
		return $this->entry->reasons();
	}

	/**
	 * The number of excluded statements so far.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function excluded_count(): int {
		return $this->entry->excluded_count();
	}

	/**
	 * The entry's id, once its row exists.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function entry_id() {
		return $this->entry->id();
	}

	/**
	 * Settles what ran since the filter last returned.
	 *
	 * Only a read may find the statement to settle not run yet: wpdb sends
	 * its own SHOW FULL COLUMNS before a statement that is not ASCII. A write
	 * and the closer always settle it, also after wpdb::flush() emptied
	 * `last_query`, so that no result check is lost.
	 *
	 * @param string|null $incoming_read The read the filter looks at now, or null.
	 */
	private function catch_up( $incoming_read = null ) {
		if ( null !== $incoming_read && $this->pending->has_not_run( $this->last_query(), $incoming_read ) ) {
			// The statement's results do not exist yet.
			return;
		}
		if ( $this->pending->was_refused( $this->last_query(), Database_State::last_query_was_refused( $this->database ) ) ) {
			// It never reached the server: no counts to check, no effect to apply; its rows are unchanged.
			$this->output( 'debug', 'wpdb refused the last statement after its text check; it did not run.' );
			$this->pending->forget();
			$this->row_recorder->forget_pending_check();
		}
		if ( $this->pending->is_pending() ) {
			// Before any package query: the next one would replace the counts.
			$this->row_recorder->read_counts();
		}
		$this->note_statement_changed_after_the_filter();
		if ( $this->pending->is_pending() ) {
			$this->settle();
		}
		if ( ! $this->entry->is_closed() ) {
			// Rows and reasons that waited for a moment when package queries may run.
			$this->entry->write_open();
		}
		if ( ! $this->entry->is_stopped() && ! $this->entry->is_not_recorded() ) {
			$this->row_recorder->run_waiting_checks();
		}
	}

	/**
	 * What wpdb's `last_query` holds now, '' for none.
	 *
	 * @return string
	 */
	private function last_query(): string {
		return isset( $this->database->last_query ) ? (string) $this->database->last_query : '';
	}

	/**
	 * Notices a statement that a filter running after this one changed, see Sent_Statements.
	 *
	 * A changed statement has run already, so its effect on transactions is
	 * applied first, then it is looked at after the fact.
	 */
	private function note_statement_changed_after_the_filter() {
		$changed = $this->sent->changed( isset( $this->database->last_query ) ? $this->database->last_query : null );
		if ( null === $changed ) {
			return;
		}
		$statement = $changed['statement'];
		if ( $changed['excluded'] ) {
			// The excluded statement did not run as seen.
			$this->entry->count_excluded( -1 );
		}
		if ( Statement::READ === $statement->get_class() ) {
			return;
		}

		// The statement the filter saw did not run as seen; this one did.
		$this->pending->forget();
		$this->row_recorder->forget_pending_check();
		$this->transactions->apply( $statement, Transaction_State::may_open_unseen( $changed['query'] ), Database_State::last_error_number( $this->database ) > 0 );
		if ( Statement::OTHER === $statement->get_class() || Statement::TRANSACTION === $statement->get_class() ) {
			$this->session->mark_stale();
		}
		if ( $this->entry->is_not_recorded() || $this->entry->is_stopped() ) {
			return;
		}

		$this->output( 'debug', sprintf( '%s: changed by a filter after the recorder.', Statement_Router::label( $statement ) ) );
		if ( $this->entry->is_closed() ) {
			$this->router->observe_late( $statement );
		} else {
			$this->router->observe( $statement, true );
		}
	}

	/**
	 * Notes a statement that reaches the filter while a package query runs.
	 *
	 * A package query ends with Journal::QUERY_MARKER. Anything else was sent
	 * by another `query` filter while a package query passed it, and the
	 * guard would hide it.
	 *
	 * @param mixed $query The statement.
	 */
	private function note_statement_during_own_query( $query ) {
		if ( ! is_string( $query ) || $this->queries->is_own( $query ) ) {
			return;
		}

		$statement = Statement::parse( $query );
		if ( Statement::READ === $statement->get_class() ) {
			return;
		}
		$this->queries->defer_reasons( Statement_Router::after_the_fact_reasons( $statement ) );
		if ( Statement::OTHER === $statement->get_class() || null !== $statement->get_transaction() ) {
			$this->transactions->mark_unknown();
		}
	}

	/**
	 * Whether the wpdb object whose query() applied the filter is `$wpdb`.
	 *
	 * The first object on the call stack above the filter, other than this
	 * recorder and WordPress's hook object, is the one that sent the
	 * statement. A direct apply_filters() with no wpdb object finds another
	 * object or none. Only statements that are not reads pay for this look.
	 *
	 * @return bool
	 */
	private function sent_by_own_connection(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, self::CALLER_FRAMES ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finds the wpdb object that sent the statement.
			if ( ! isset( $frame['object'] ) || $frame['object'] === $this || $frame['object'] instanceof \WP_Hook ) {
				continue;
			}
			return $frame['object'] === $this->database;
		}
		return false;
	}

	/**
	 * Settles the previous statement, which has run by now, and writes what waited for it.
	 */
	private function settle() {
		$this->apply_pending_statement();
		$this->row_recorder->settle();
		$this->entry->write_open();
	}

	/**
	 * Applies the effect of the previous statement on transactions and on the session.
	 */
	private function apply_pending_statement() {
		$taken = $this->pending->take();
		if ( null === $taken ) {
			return;
		}
		list( $statement, $may_open_unseen ) = $taken;

		$this->transactions->apply( $statement, $may_open_unseen, Database_State::last_error_number( $this->database ) > 0 );
		// Any SET, CALL or EXECUTE can change the session, also one that names autocommit.
		if ( Statement::OTHER === $statement->get_class() || Statement::TRANSACTION === $statement->get_class() ) {
			$this->session->mark_stale();
		}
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
