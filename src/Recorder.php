<?php
/**
 * Recording of one WP-CLI command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;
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
 * This version records no rows. Every write that is not excluded makes the
 * entry partial, so no entry is `ready` yet.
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
	 * The `wp db` commands that send SQL without the recorder seeing all of it.
	 *
	 * @since 1.0.0
	 */
	const BYPASS_COMMANDS = array( 'db query', 'db import', 'db reset', 'db drop', 'db clean', 'db cli' );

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
	 * Statement classes that write rows.
	 */
	private const ROW_WRITES = array( Statement::UPDATE, Statement::DELETE, Statement::INSERT, Statement::UPSERT );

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
	 * Whether the closer ran. A write after it is a late write.
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * Whether a late write asked for one more closing write at the end of the shutdown queue.
	 *
	 * @var bool
	 */
	private $final_close_registered = false;

	/**
	 * Whether the "Recorded as" line was printed.
	 *
	 * @var bool
	 */
	private $reported = false;

	/**
	 * Whether the session and table checks of the first write have run.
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
	private $session_reasons = array();

	/**
	 * Whether the session may have changed since it was read.
	 *
	 * @var bool
	 */
	private $session_stale = false;

	/**
	 * The connection's character set and identity when the session was read,
	 * to notice wpdb::set_charset() and reconnects, which pass no filter.
	 *
	 * @var string
	 */
	private $connection_fingerprint = '';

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
	 * Excluded statements.
	 *
	 * @var int
	 */
	private $excluded_count = 0;

	/**
	 * The entry's id once its row exists.
	 *
	 * @var int|null
	 */
	private $entry_id = null;

	/**
	 * What is known about the command's transactions.
	 *
	 * @var Transaction_State
	 */
	private $transactions;

	/**
	 * Whether the last statement that was not a read still has to be settled.
	 *
	 * @var bool
	 */
	private $settle_pending = false;

	/**
	 * The statement to settle.
	 *
	 * @var Statement|null
	 */
	private $pending_statement = null;

	/**
	 * Whether the statement to settle could open a transaction unseen, see Transaction_State::may_open_unseen().
	 *
	 * @var bool
	 */
	private $pending_may_open_unseen = false;

	/**
	 * The last statement the filter let through, to notice a filter that ran
	 * after this one and changed it.
	 *
	 * @var string|null
	 */
	private $last_seen_query = null;

	/**
	 * Whether the statement in $last_seen_query was excluded.
	 *
	 * @var bool
	 */
	private $last_seen_excluded = false;

	/**
	 * Whether the entry row was created inside a transaction that may still be rolled back.
	 *
	 * @var bool
	 */
	private $entry_created_in_transaction = false;

	/**
	 * Whether the final closing write ran.
	 *
	 * @var bool
	 */
	private $finished = false;

	/**
	 * The classified form of $last_seen_query when it was not a read.
	 *
	 * @var Statement|null
	 */
	private $last_seen_statement = null;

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
	 * Exact texts of the package queries sent during the current package query, as keys.
	 *
	 * @var bool[]
	 */
	private $own_query_texts = array();

	/**
	 * Re-entrancy guard: true while the package sends its own queries.
	 *
	 * @var bool
	 */
	private $in_own_query = false;

	/**
	 * Reasons of statements that reached the filter during a package query without being one.
	 *
	 * @var string[]
	 */
	private $reasons_seen_during_own_query = array();

	/**
	 * Warnings already printed, by kind.
	 *
	 * @var bool[]
	 */
	private $warned = array();

	/**
	 * Creates a recorder that has not started yet.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb         $database The database connection.
	 * @param Journal       $journal  The journal on the same connection.
	 * @param callable|null $output   Receives `warning`, `log` or `debug` and a message. WP-CLI's output when null.
	 */
	public function __construct( $database, Journal $journal, $output = null ) {
		$this->database     = $database;
		$this->journal      = $journal;
		$this->output       = null === $output ? Output::wp_cli() : $output;
		$this->transactions = new Transaction_State();
		$this->journal->announce_queries_to(
			function ( string $query ) {
				$this->own_query_texts[ $query ] = true;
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
			WP_CLI::warning( sprintf( 'wp undo could not record this command: %s.', self::error_text( $start_error ) ) );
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

		$decision = self::check_start(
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
	 * The checks on every run, in the order of docs/design.md, without any query.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed        $option_value      The stored value of the option, false when it does not exist.
	 * @param string|false $environment_value WP_CLI_UNDO from the environment, false when not set.
	 * @param mixed        $config_value      WP_CLI_UNDO from the `env` section of wp-cli.yml, null when not set.
	 * @param array        $arguments         The positional arguments of the outer command.
	 * @param callable     $refusal_reason    Returns Command::refusal_reason() for the site. Only called when
	 *                                        every other check passed.
	 * @return array `record` (bool), `warning` ('' for none) and `debug` (why).
	 */
	public static function check_start( $option_value, $environment_value, $config_value, array $arguments, callable $refusal_reason ): array {
		$not_recorded = static function ( string $why, string $warning = '' ): array {
			return array(
				'record'  => false,
				'warning' => $warning,
				'debug'   => $why,
			);
		};

		if ( '1' !== $option_value ) {
			return $not_recorded( 'Recording is off for this site.' );
		}

		// As WP-CLI does for WP_CLI_AUTOCORRECT: the environment wins, the config file counts only when it is not set.
		$switch_value = false !== $environment_value ? $environment_value : $config_value;
		if ( null !== $switch_value && ! is_bool( $switch_value ) && '0' === trim( (string) $switch_value ) ) {
			return $not_recorded( 'Recording is skipped: WP_CLI_UNDO is 0.' );
		}

		if ( isset( $arguments[0], $arguments[1] ) && 'undo' === $arguments[0] && in_array( $arguments[1], array( 'enable', 'disable' ), true ) ) {
			return $not_recorded( sprintf( 'wp undo %s is not recorded.', $arguments[1] ) );
		}

		$refusal = (string) $refusal_reason();
		if ( '' !== $refusal ) {
			$suffix = ' Nothing was changed.';
			if ( substr( $refusal, -strlen( $suffix ) ) === $suffix ) {
				$refusal = substr( $refusal, 0, -strlen( $suffix ) );
			}
			return $not_recorded( 'Recording is refused on this site.', $refusal . ' This command is not recorded.' );
		}

		return array(
			'record'  => true,
			'warning' => '',
			'debug'   => 'Recording started.',
		);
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
	public static function session_reasons( string $sql_mode, string $client_charset, string $connection_charset ): array {
		$reasons = array();

		$modes = array_map( 'trim', explode( ',', strtoupper( $sql_mode ) ) );
		if ( array() !== array_intersect( self::REFUSED_SQL_MODES, $modes ) ) {
			$reasons[] = self::REASON_SQL_MODE;
		}

		foreach ( array( $client_charset, $connection_charset ) as $character_set ) {
			if ( ! in_array( strtolower( $character_set ), self::ACCEPTED_CHARACTER_SETS, true ) ) {
				$reasons[] = self::REASON_CHARSET;
				break;
			}
		}

		return $reasons;
	}

	/**
	 * Whether a statement is excluded by its text, and why. See Excluded_Writes::of_statement().
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement              The classified statement.
	 * @param string    $options_table          The options table of the site.
	 * @param string[]  $journal_tables         Both journal table names.
	 * @param int       $lower_case_table_names The server's lower_case_table_names.
	 * @return string `journal table`, `transient`, `option undo_command_enabled`, or '' when not excluded.
	 */
	public static function statement_exclusion( Statement $statement, string $options_table, array $journal_tables, int $lower_case_table_names ): string {
		return Excluded_Writes::of_statement( $statement, $options_table, $journal_tables, $lower_case_table_names );
	}

	/**
	 * The reasons a statement gives the entry in this version.
	 *
	 * An update, delete, insert or upsert without reasons of its own gets
	 * `unsupported_statement`: this version records no rows, and an entry
	 * without them must never look complete.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement A statement that is not a read.
	 * @return string[]
	 */
	public static function statement_reasons( Statement $statement ): array {
		$reasons = $statement->get_reasons();
		if ( array() === $reasons && in_array( $statement->get_class(), self::ROW_WRITES, true ) ) {
			return array( Statement::REASON_UNSUPPORTED_STATEMENT );
		}

		return $reasons;
	}

	/**
	 * Closes the entry when PHP shuts down. Registered when the package file loads.
	 *
	 * After a fatal error it closes at once, before WordPress's handler ends
	 * the process with `exit`. Otherwise it registers itself again, which puts
	 * it after WordPress's `shutdown` action, so writes made there are seen.
	 *
	 * @since 1.0.0
	 */
	public static function close_on_shutdown() {
		if ( null === self::$process_recorder ) {
			return;
		}

		$last_error = error_get_last();
		if ( is_array( $last_error ) && 0 !== ( (int) $last_error['type'] & self::FATAL_ERROR_TYPES ) ) {
			self::$process_recorder->close_with_memory_margin();
			return;
		}

		register_shutdown_function( array( self::class, 'close_after_shutdown_actions' ) );
	}

	/**
	 * Closes the entry at the end of the shutdown queue.
	 *
	 * @since 1.0.0
	 */
	public static function close_after_shutdown_actions() {
		if ( null !== self::$process_recorder ) {
			self::$process_recorder->close_with_memory_margin( true );
		}
	}

	/**
	 * Takes the start of recording: when it started, the command line and the system user.
	 *
	 * @since 1.0.0
	 *
	 * @param string $command_line The masked command line.
	 */
	public function begin( string $command_line ) {
		$this->command_line = $command_line;
		$this->started_at   = gmdate( 'Y-m-d H:i:s' );
		$this->system_user  = self::system_user();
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
		add_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		add_filter( 'incompatible_sql_modes', array( $this, 'mark_session_stale' ), PHP_INT_MAX );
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
		$this->session_stale = true;
		return $incompatible_modes;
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
		if ( $this->in_own_query ) {
			$this->note_statement_during_own_query( $query );
			return $query;
		}
		if ( $this->not_recorded || ! is_string( $query ) ) {
			return $query;
		}

		$this->current_query               = $query;
		$this->current_query_reads_results = null;
		try {
			$this->catch_up();
			$this->last_seen_query     = $query;
			$this->last_seen_statement = null;
			$this->last_seen_excluded  = false;

			$statement = Statement::parse( $query );
			if ( Statement::READ === $statement->get_class() ) {
				return $query;
			}
			$this->last_seen_statement = $statement;

			try {
				if ( $this->closed ) {
					$this->observe_late( $statement );
				} elseif ( ! $this->stopped ) {
					$this->observe( $statement );
				}
			} finally {
				// The statement runs after this filter returns; it is settled
				// at the next statement or in the closer.
				$this->pending_statement       = $statement;
				$this->pending_may_open_unseen = Transaction_State::may_open_unseen( $query );
				$this->settle_pending          = true;
			}
		} catch ( InvalidArgumentException $refused_identifier ) {
			// Statement::quote_identifier() refused a name for a package query.
			$this->output( 'debug', 'An identifier could not be quoted: partial (unsupported_statement).' );
			$this->add_reasons( array( Statement::REASON_UNSUPPORTED_STATEMENT ) );
		} catch ( Throwable $recorder_error ) {
			// "When unsure it is open": the journal writes wait.
			$this->transactions->mark_unknown();
			$this->fail( $recorder_error );
		} finally {
			$this->current_query = null;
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
		if ( $this->closed || $this->not_recorded || $this->stopped ) {
			return;
		}

		try {
			$this->catch_up();
			if ( ! $this->ensure_checked() ) {
				return;
			}
			$this->output( 'debug', 'A wp db command that bypasses the recorder runs: partial (bypass_command).' );
			$this->add_reasons( array( self::REASON_BYPASS_COMMAND ) );
		} catch ( InvalidArgumentException $refused_identifier ) {
			$this->add_reasons( array( self::REASON_BYPASS_COMMAND, Statement::REASON_UNSUPPORTED_STATEMENT ) );
		} catch ( Throwable $recorder_error ) {
			$this->fail( $recorder_error );
		}
	}

	/**
	 * Closes the entry and prints the "Recorded as" line. Never throws, never calls exit.
	 *
	 * @since 1.0.0
	 */
	public function close() {
		if ( $this->closed ) {
			return;
		}
		try {
			$this->catch_up();
		} catch ( Throwable $settle_error ) {
			$this->transactions->mark_unknown();
			$this->fail( $settle_error );
		}

		// The filter stays added; a write that still arrives is a late write.
		$this->closed = true;
		$this->write_closed_entry();
	}

	/**
	 * Closes the entry at a normal end, when shutdown functions registered later may still commit.
	 *
	 * Called by the closer's second turn; public for tests of the two-step close.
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
		if ( $this->closed ) {
			return;
		}
		try {
			$this->catch_up();
		} catch ( Throwable $settle_error ) {
			$this->transactions->mark_unknown();
			$this->fail( $settle_error );
		}

		if ( $this->not_recorded || array() === $this->reasons || ! ( $this->transactions->may_be_open() || $this->autocommit_is_off() ) ) {
			$this->close();
			return;
		}

		$this->closed = true;
		$this->output( 'debug', 'A transaction may be open: the entry is written into it and closed again at the end of the shutdown queue.' );
		$created_now = null === $this->entry_id;
		if ( ! $created_now || $this->create_entry() ) {
			// The final ROLLBACK removes a row created here unless the command commits first.
			$this->entry_created_in_transaction = $created_now;
			try {
				$this->run_own(
					function () {
						$this->journal->close_entry( $this->entry_id, gmdate( 'Y-m-d H:i:s' ), Journal::STATUS_PARTIAL, $this->reasons, $this->excluded_count );
					}
				);
			} catch ( Throwable $close_error ) {
				// close_again() tries once more and warns if it fails too.
				$this->output( 'debug', 'The closing write inside the transaction failed: ' . self::error_text( $close_error ) );
			}
		}
		if ( ! $this->final_close_registered ) {
			$this->final_close_registered = true;
			register_shutdown_function( array( $this, 'close_again' ) );
		}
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
			$this->catch_up();
		} catch ( Throwable $settle_error ) {
			$this->transactions->mark_unknown();
		}
		$this->write_closed_entry();
	}

	/**
	 * The reasons collected so far, in first-seen order.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function reasons(): array {
		return $this->reasons;
	}

	/**
	 * The number of excluded statements so far.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function excluded_count(): int {
		return $this->excluded_count;
	}

	/**
	 * The entry's id, once its row exists.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function entry_id() {
		return $this->entry_id;
	}

	/**
	 * Settles what ran since the filter last returned.
	 */
	private function catch_up() {
		$this->note_statement_changed_after_the_filter();
		if ( $this->settle_pending ) {
			$this->settle();
		}
	}

	/**
	 * Notices a statement that a filter running after this one changed.
	 *
	 * The property `last_query` of wpdb holds the statement it really sent.
	 * It counts as changed only when it classifies differently: another
	 * class, table, `WHERE`, `SET` columns and which of them keep `VALUES()`,
	 * insert columns or values, reasons or transaction effect.
	 * An appended comment is no change. A changed statement has run
	 * already, so its effect on transactions is applied first, then it is
	 * looked at.
	 */
	private function note_statement_changed_after_the_filter() {
		if ( null === $this->last_seen_query ) {
			return;
		}
		// One property read per statement; the same string compares by identity first.
		$last_query = isset( $this->database->last_query ) ? $this->database->last_query : null;
		if ( ! is_string( $last_query ) || $last_query === $this->last_seen_query ) {
			return;
		}

		$seen_statement            = $this->last_seen_statement;
		$seen_excluded             = $this->last_seen_excluded;
		$this->last_seen_query     = $last_query;
		$this->last_seen_statement = null;
		$this->last_seen_excluded  = false;
		$statement                 = Statement::parse( $last_query );
		if ( null !== $seen_statement && self::same_shape( $seen_statement, $statement ) ) {
			return;
		}
		if ( $seen_excluded ) {
			// The excluded statement did not run as seen.
			--$this->excluded_count;
		}
		if ( Statement::READ === $statement->get_class() ) {
			return;
		}

		// The statement the filter saw did not run as seen; this one did.
		$this->settle_pending    = false;
		$this->pending_statement = null;
		$this->transactions->apply( $statement, Transaction_State::may_open_unseen( $last_query ), 0 !== $this->last_error_number() );
		if ( Statement::OTHER === $statement->get_class() || Statement::TRANSACTION === $statement->get_class() ) {
			$this->session_stale = true;
		}
		if ( $this->not_recorded || $this->stopped ) {
			return;
		}

		$this->output( 'debug', sprintf( '%s: changed by a filter after the recorder.', self::label( $statement ) ) );
		if ( $this->closed ) {
			$this->observe_late( $statement );
		} else {
			$this->observe( $statement );
		}
	}

	/**
	 * Whether two statements classify the same way.
	 *
	 * @param Statement $first  A statement.
	 * @param Statement $second Another statement.
	 * @return bool
	 */
	private static function same_shape( Statement $first, Statement $second ): bool {
		return $first->get_class() === $second->get_class()
			&& $first->get_table() === $second->get_table()
			&& $first->get_where() === $second->get_where()
			&& $first->get_set_columns() === $second->get_set_columns()
			&& $first->get_set_columns_from_values() === $second->get_set_columns_from_values()
			&& $first->get_columns() === $second->get_columns()
			&& $first->get_values() === $second->get_values()
			&& $first->get_reasons() === $second->get_reasons()
			&& $first->get_transaction() === $second->get_transaction();
	}

	/**
	 * Whether the package may send queries now.
	 *
	 * Not in the filter of a statement that reads FOUND_ROWS(), ROW_COUNT()
	 * or LAST_INSERT_ID(): a package query would replace what it reads. The
	 * text is searched as written, so a name inside a literal also counts,
	 * which only postpones the package's work to the next statement.
	 *
	 * @return bool
	 */
	private function package_queries_allowed(): bool {
		if ( null === $this->current_query ) {
			return true;
		}
		if ( null === $this->current_query_reads_results ) {
			$this->current_query_reads_results = false !== stripos( $this->current_query, 'FOUND_ROWS' )
				|| false !== stripos( $this->current_query, 'ROW_COUNT' )
				|| false !== stripos( $this->current_query, 'LAST_INSERT_ID' );
		}

		return ! $this->current_query_reads_results;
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
		if ( ! is_string( $query ) ) {
			return;
		}
		if ( $this->is_own_query( $query ) ) {
			return;
		}

		$statement = Statement::parse( $query );
		if ( Statement::READ === $statement->get_class() ) {
			return;
		}
		$this->reasons_seen_during_own_query = array_merge( $this->reasons_seen_during_own_query, self::statement_reasons( $statement ) );
		if ( Statement::OTHER === $statement->get_class() || null !== $statement->get_transaction() ) {
			$this->transactions->mark_unknown();
		}
	}

	/**
	 * Whether a query is one the package sent: its exact text, or that text
	 * with something appended, as a tracing filter does. A query that only
	 * contains the text, such as a logger's INSERT of it, is not.
	 *
	 * @param string $query The query that reached the filter.
	 * @return bool
	 */
	private function is_own_query( string $query ): bool {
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

	/**
	 * Decides what one statement that is not a read means for the entry.
	 *
	 * @param Statement $statement The statement, before it runs.
	 */
	private function observe( Statement $statement ) {
		$label = self::label( $statement );

		if ( ! $this->package_queries_allowed() ) {
			$this->notice_connection_change();
			if ( ! $this->checked || $this->session_stale ) {
				// The session cannot be checked now, so nothing is excluded by text.
				$reasons = self::statement_reasons( $statement );
				$this->output( 'debug', sprintf( '%s: partial (%s), the session check waits for the next statement.', $label, implode( ', ', $reasons ) ) );
				$this->add_reasons( $reasons );
				return;
			}
		} else {
			if ( ! $this->ensure_checked() ) {
				return;
			}
			$this->notice_connection_change();
			if ( $this->session_stale ) {
				$this->read_session();
			}
		}

		if ( array() !== $this->session_reasons ) {
			// The masking cannot be trusted, so the statement text decides nothing.
			$this->output( 'debug', sprintf( '%s: partial (%s), statement text is not read in this session.', $label, implode( ', ', $this->session_reasons ) ) );
			$this->add_reasons( $this->session_reasons );
			return;
		}

		$exclusion = Excluded_Writes::of_statement(
			$statement,
			(string) $this->database->options,
			array( $this->journal->entries_table(), $this->journal->rows_table() ),
			$this->lower_case_table_names
		);
		if ( '' !== $exclusion ) {
			++$this->excluded_count;
			$this->last_seen_excluded = true;
			$this->output( 'debug', sprintf( '%s: excluded (%s).', $label, $exclusion ) );
			return;
		}

		$reasons = self::statement_reasons( $statement );
		$this->output(
			'debug',
			sprintf(
				'%s: partial (%s)%s.',
				$label,
				implode( ', ', $reasons ),
				array() === $statement->get_reasons() ? ', not recorded by this version' : ''
			)
		);
		$this->add_reasons( $reasons );
	}

	/**
	 * Handles a write that arrives after the closer ran.
	 *
	 * Such a write comes from a shutdown function registered while the
	 * shutdown queue ran, after the closer. The entry is written again with `recording_error`. Inside an open
	 * transaction that would cost the command its transaction, so the
	 * write waits for one more shutdown function at the end of the queue.
	 *
	 * @param Statement $statement The statement, before it runs.
	 */
	private function observe_late( Statement $statement ) {
		if ( Statement::TRANSACTION === $statement->get_class() ) {
			// It changes no row; its effect is applied when it is settled.
			return;
		}
		$excluded_before = $this->excluded_count;
		$reasons_before  = count( $this->reasons );
		if ( ! $this->stopped ) {
			$this->observe( $statement );
		}
		if ( $this->not_recorded || ( $this->excluded_count > $excluded_before && count( $this->reasons ) === $reasons_before ) ) {
			return;
		}

		$this->output( 'debug', sprintf( '%s: ran after the entry was closed: partial (recording_error).', self::label( $statement ) ) );
		// No warning: the command's output is complete by now; the entry says it.
		$this->add_reasons( array_merge( self::statement_reasons( $statement ), array( self::REASON_RECORDING_ERROR ) ) );

		if ( $this->transactions->may_be_open() || ! $this->package_queries_allowed() ) {
			if ( ! $this->final_close_registered || $this->finished ) {
				$this->final_close_registered = true;
				$this->finished               = false;
				register_shutdown_function( array( $this, 'close_again' ) );
			}
			return;
		}
		$this->write_closed_entry();
	}

	/**
	 * Notices wpdb::set_charset() and reconnects, which send their statements past the filter.
	 */
	private function notice_connection_change() {
		if ( $this->connection_fingerprint !== $this->connection_fingerprint() ) {
			$this->session_stale = true;
		}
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

	/**
	 * Runs the checks of the first write once: the session, then both journal tables.
	 *
	 * @throws RuntimeException When a query fails.
	 * @return bool Whether this command is recorded.
	 */
	private function ensure_checked(): bool {
		if ( ! $this->checked ) {
			$this->read_session();
			$missing_tables = $this->run_own(
				function () {
					return $this->journal->missing_tables_for( $this->lower_case_table_names );
				}
			);
			$this->checked  = true;

			if ( array() !== $missing_tables ) {
				// enable creates journal tables; a CREATE TABLE in the middle of a command would commit its transaction.
				$this->not_recorded = true;
				$this->warn_missing_table( $missing_tables[0] );
			}
		}

		return ! $this->not_recorded;
	}

	/**
	 * Reads the session variables that decide whether statement text can be trusted.
	 *
	 * @throws RuntimeException With the session query's own error when it fails.
	 */
	private function read_session() {
		$session = $this->run_own(
			function () {
				$this->database->flush();
				$row = $this->database->get_row(
					$this->own_text( 'SELECT @@SESSION.sql_mode AS sql_mode, @@SESSION.character_set_client AS character_set_client, @@SESSION.character_set_connection AS character_set_connection, @@lower_case_table_names AS lower_case_table_names, @@SESSION.autocommit AS autocommit' . Journal::QUERY_MARKER ),
					'ARRAY_A'
				);
				if ( ! is_array( $row ) ) {
					// Read here: run_own() puts back the command's last_error afterwards.
					$database_error = rtrim( trim( (string) $this->database->last_error ), '.' );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
					throw new RuntimeException( '' === $database_error ? 'the session check returned no row' : $database_error );
				}
				return $row;
			}
		);

		$this->session_reasons        = self::session_reasons( (string) $session['sql_mode'], (string) $session['character_set_client'], (string) $session['character_set_connection'] );
		$this->lower_case_table_names = (int) $session['lower_case_table_names'];
		$this->session_stale          = false;
		// Autocommit can be off before recording started, set by a plugin or the connection.
		$this->transactions->note_server_autocommit( ! isset( $session['autocommit'] ) || '0' !== (string) $session['autocommit'] );
		$this->connection_fingerprint = $this->connection_fingerprint();
		if ( array() !== $this->session_reasons ) {
			$this->output( 'debug', sprintf( 'The session does not allow reading statement text (%s).', implode( ', ', $this->session_reasons ) ) );
		}
	}

	/**
	 * Settles the previous statement, which has run by now, and writes what waited for it.
	 */
	private function settle() {
		$this->settle_pending = false;
		$this->apply_pending_statement();
		$this->write_open_entry();
	}

	/**
	 * Applies the effect of the previous statement on transactions and on the session.
	 */
	private function apply_pending_statement() {
		$statement = $this->pending_statement;
		if ( null === $statement ) {
			return;
		}
		$this->pending_statement = null;

		$this->transactions->apply( $statement, $this->pending_may_open_unseen, 0 !== $this->last_error_number() );
		// Any SET, CALL or EXECUTE can change the session, also one that names autocommit.
		if ( Statement::OTHER === $statement->get_class() || Statement::TRANSACTION === $statement->get_class() ) {
			$this->session_stale = true;
		}
	}

	/**
	 * The error number of the last statement on the connection.
	 *
	 * @return int
	 */
	private function last_error_number(): int {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the result of the command's own statement, opens no connection.
		if ( ! ( $this->database->dbh instanceof \mysqli ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb has cleared its own copy by the time the next statement reaches the filter.
		return (int) mysqli_errno( $this->database->dbh );
	}

	/**
	 * Adds reasons once each, in first-seen order, and writes new ones to the journal.
	 *
	 * @param string[] $reasons Reason names.
	 */
	private function add_reasons( array $reasons ) {
		$added = false;
		foreach ( $reasons as $reason ) {
			if ( ! in_array( $reason, $this->reasons, true ) ) {
				$this->reasons[] = $reason;
				$added           = true;
			}
		}

		if ( $added && ! $this->closed ) {
			$this->write_open_entry();
		}
	}

	/**
	 * Creates the entry row, or stores new reasons, unless a transaction may be open.
	 *
	 * Never throws: a failure becomes a warning.
	 */
	private function write_open_entry() {
		if ( $this->transactions->may_be_open() || $this->not_recorded || array() === $this->reasons || ! $this->package_queries_allowed() ) {
			return;
		}

		if ( null === $this->entry_id ) {
			$this->create_entry();
			return;
		}

		if ( count( $this->reasons ) > $this->stored_reason_count ) {
			$reasons = $this->reasons;
			try {
				$this->run_own(
					function () use ( $reasons ) {
						$this->journal->update_entry_reasons( $this->entry_id, $reasons );
					}
				);
				$this->stored_reason_count = count( $reasons );
			} catch ( Throwable $journal_error ) {
				if ( ! $this->tables_went_missing() ) {
					$this->fail( $journal_error );
				}
			}
		}
	}

	/**
	 * Writes the entry row with status `recording`.
	 *
	 * @return bool Whether the row exists now.
	 */
	private function create_entry(): bool {
		$reasons = $this->reasons;
		try {
			$this->entry_id            = $this->run_own(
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
			$restore_error             = $this->journal->insert_id_restore_error();
			if ( '' !== $restore_error ) {
				$this->fail( new RuntimeException( $restore_error ) );
			}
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
	 * Writes the entry as closed, and prints the "Recorded as" line once its write is committed.
	 *
	 * When a transaction may be open, it is rolled back first, so that the
	 * journal writes are not part of it; MySQL would roll it back when the
	 * connection closes anyway. The journal writes are committed afterwards,
	 * because `SET autocommit = 0` outlives the ROLLBACK. If the ROLLBACK
	 * fails, nothing is written: the entry keeps status `recording`.
	 */
	private function write_closed_entry() {
		if ( $this->not_recorded || array() === $this->reasons ) {
			return;
		}

		try {
			$roll_back = $this->transactions->may_be_open() || $this->autocommit_is_off();
			if ( $roll_back ) {
				$this->run_own_query( 'ROLLBACK' );
				$this->transactions->note_rollback();
				if ( $this->entry_created_in_transaction && ! $this->run_own(
					function () {
						return $this->journal->entry_exists( $this->entry_id );
					}
				) ) {
					// The row was created inside the transaction the ROLLBACK removed.
					$this->entry_id = null;
				}
				$this->entry_created_in_transaction = false;
			}
		} catch ( Throwable $rollback_error ) {
			$this->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', self::error_text( $rollback_error ) ) );
			return;
		}

		if ( null === $this->entry_id && ! $this->create_entry() ) {
			return;
		}

		try {
			$this->run_own(
				function () {
					$this->journal->close_entry( $this->entry_id, gmdate( 'Y-m-d H:i:s' ), Journal::STATUS_PARTIAL, $this->reasons, $this->excluded_count );
				}
			);
			$this->stored_reason_count = count( $this->reasons );
			if ( $roll_back ) {
				$this->run_own_query( 'COMMIT' );
			}
		} catch ( Throwable $close_error ) {
			if ( ! $this->tables_went_missing() ) {
				// The entry keeps status `recording` and is never restored.
				$this->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', self::error_text( $close_error ) ) );
			}
			return;
		}

		if ( ! $this->reported ) {
			$this->reported = true;
			$this->output( 'log', sprintf( 'Recorded as undo entry %d (partial: %s).', $this->entry_id, implode( ', ', $this->reasons ) ) );
		}
	}

	/**
	 * Whether the server says autocommit is off, which a statement the recorder could not follow may have done.
	 *
	 * @return bool True also when the question fails: a ROLLBACK outside a transaction changes nothing.
	 */
	private function autocommit_is_off(): bool {
		try {
			$autocommit = $this->run_own(
				function () {
					return $this->database->get_var( $this->own_text( 'SELECT @@SESSION.autocommit' . Journal::QUERY_MARKER ) );
				}
			);
		} catch ( Throwable $read_error ) {
			return true;
		}

		return '1' !== (string) $autocommit;
	}

	/**
	 * After a failed journal write: whether a journal table is gone.
	 *
	 * That happens with `wp db clean`. If so, the missing-table warning says so.
	 *
	 * @return bool
	 */
	private function tables_went_missing(): bool {
		try {
			$missing_tables = $this->run_own(
				function () {
					return $this->journal->missing_tables_for( $this->lower_case_table_names );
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
	 * @param string $table_name The missing table.
	 */
	private function warn_missing_table( string $table_name ) {
		$this->warn_once( 'missing_table', sprintf( "Recording is on, but the journal table %s is missing. This command is not recorded. Run 'wp undo enable' to recreate it.", $table_name ) );
	}

	/**
	 * Stops recording after an error and marks the entry with `recording_error`.
	 *
	 * Runs once; the warning prints once. When the entry row itself cannot
	 * be written, the "could not record" warning prints instead.
	 *
	 * @param Throwable $error What went wrong.
	 */
	private function fail( Throwable $error ) {
		if ( $this->stopped ) {
			return;
		}
		$this->stopped = true;

		$this->output( 'debug', 'Recording stopped after an error: partial (recording_error).' );
		$this->add_reasons( array( self::REASON_RECORDING_ERROR ) );
		if ( ! $this->not_recorded ) {
			$this->warn_once( 'recording_error', sprintf( 'wp undo stopped recording this command: %s. The entry is marked partial.', self::error_text( $error ) ) );
		}
	}

	/**
	 * Closes the entry with room to work after memory ran out, and puts the limit back.
	 *
	 * Without the reset, WP-CLI 2.12 changed the exit code after memory
	 * exhaustion from 255 to 1.
	 *
	 * @param bool $normal_end Whether the command ended without a fatal error, so that shutdown functions
	 *                         registered later may still commit its transaction.
	 */
	private function close_with_memory_margin( bool $normal_end = false ) {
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
			$this->warn_once( 'not_recorded', sprintf( 'wp undo could not record this command: %s.', self::error_text( $close_error ) ) );
		} finally {
			if ( $raised ) {
				// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Sets back the value the command had.
				ini_set( 'memory_limit', $original_limit );
			}
		}
	}

	/**
	 * Sends one fixed statement of the package itself.
	 *
	 * @param string $statement ROLLBACK or COMMIT.
	 * @throws RuntimeException When the statement fails.
	 */
	private function run_own_query( string $statement ) {
		$this->run_own(
			function () use ( $statement ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- A fixed statement without values.
				if ( false === $this->database->query( $this->own_text( $statement . Journal::QUERY_MARKER ) ) ) {
					$database_error = rtrim( trim( (string) $this->database->last_error ), '.' );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
					throw new RuntimeException( sprintf( '%s failed: %s', $statement, '' === $database_error ? 'the database gave no reason' : $database_error ) );
				}
			}
		);
	}

	/**
	 * Runs package queries, quietly, and leaves wpdb's state as the command left it.
	 *
	 * Statements that another filter sends while a package query passes
	 * reach the filter during the guard; their reasons are added afterwards.
	 *
	 * @param callable $package_queries Sends the queries and returns a result.
	 * @return mixed The result.
	 */
	private function run_own( callable $package_queries ) {
		$was_in_own_query   = $this->in_own_query;
		$this->in_own_query = true;
		$saved_state        = Database_State::save( $this->database );
		$were_suppressed    = $this->database->suppress_errors( true );
		try {
			return $package_queries();
		} finally {
			$this->database->suppress_errors( $were_suppressed );
			Database_State::restore( $this->database, $saved_state );
			$this->in_own_query = $was_in_own_query;
			if ( ! $was_in_own_query ) {
				$this->own_query_texts = array();
			}

			if ( ! $was_in_own_query && array() !== $this->reasons_seen_during_own_query ) {
				$reasons                             = $this->reasons_seen_during_own_query;
				$this->reasons_seen_during_own_query = array();
				$this->output( 'debug', sprintf( 'A statement ran inside a package query: partial (%s).', implode( ', ', $reasons ) ) );
				$this->add_reasons( $reasons );
			}
		}
	}

	/**
	 * Prints a warning once per kind.
	 *
	 * @param string $kind    Kind of warning.
	 * @param string $message The text.
	 */
	private function warn_once( string $kind, string $message ) {
		if ( isset( $this->warned[ $kind ] ) ) {
			return;
		}
		$this->warned[ $kind ] = true;
		$this->output( 'warning', $message );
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

	/**
	 * Names a statement for debug output by class and table, never by its text.
	 *
	 * @param Statement $statement The statement.
	 * @return string
	 */
	private static function label( Statement $statement ): string {
		return $statement->get_class() . ( null === $statement->get_table() ? '' : ' on ' . $statement->get_table() );
	}

	/**
	 * Notes the exact text of a package query before it is sent and returns it.
	 *
	 * @param string $query The query.
	 * @return string
	 */
	private function own_text( string $query ): string {
		$this->own_query_texts[ $query ] = true;
		return $query;
	}

	/**
	 * The operating system user that runs WP-CLI, at most 64 bytes of valid UTF-8.
	 *
	 * @return string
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

	/**
	 * A memory_limit value in bytes, or 0 for no limit or a value that cannot be read.
	 *
	 * @param string $memory_limit The ini value, such as `128M`.
	 * @return int
	 */
	private static function bytes( string $memory_limit ): int {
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
	 * The message of an error for a warning, without a final full stop.
	 *
	 * @param Throwable $error The error.
	 * @return string
	 */
	private static function error_text( Throwable $error ): string {
		$message = rtrim( trim( $error->getMessage() ), '.' );
		return '' === $message ? get_class( $error ) : $message;
	}
}
