<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Command;
use Tannich\Undo_Command\Command_Line;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Statement;
use WP_CLI;
use WP_UnitTestCase;

/**
 * The recorder against the real wpdb on MySQL and MariaDB.
 *
 * The WordPress test case wraps every test in a transaction with autocommit
 * off. These tests are about transactions and about what another connection
 * can see, so set_up() commits and turns autocommit on, and tear_down()
 * removes everything a test wrote: the journal tables and the test option.
 */
final class Recorder_Test extends WP_UnitTestCase {

	const TEST_OPTION = 'undo_recorder_test_value';

	private $output = array();

	private $recorders = array();

	private $session_before;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		// WP_CLI::do_hook() describes callbacks through this file's helpers.
		require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
	}

	public function set_up() {
		parent::set_up();
		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$this->session_before = $wpdb->get_row( 'SELECT @@SESSION.sql_mode AS sql_mode', ARRAY_A );
		( new Journal( $wpdb ) )->install();
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::TEST_OPTION, 'before' ) );
		$this->output = array();
	}

	public function tear_down() {
		global $wpdb;

		foreach ( $this->recorders as $recorder ) {
			$recorder->close();
			remove_filter( 'query', array( $recorder, 'filter_query' ), PHP_INT_MAX );
		}
		$this->recorders = array();

		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $this->session_before['sql_mode'] ) );
		$wpdb->set_charset( $wpdb->dbh );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s)", self::TEST_OPTION, Command::ENABLED_OPTION, '_transient_undo_recorder_test' ) );
		wp_cache_delete( Command::ENABLED_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		putenv( 'WP_CLI_UNDO' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Clears what a test set.

		$journal = new Journal( $wpdb );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
		}
		parent::tear_down();
	}

	private function collector() {
		return function ( $kind, $message ) {
			$this->output[] = array( $kind, $message );
		};
	}

	private function output_of_kind( $kind ) {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( $kind === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	private function started_recorder( $command_line = 'eval ***' ) {
		global $wpdb;

		$recorder = new Recorder( $wpdb, new Journal( $wpdb ), $this->collector() );
		$recorder->begin( $command_line );
		$recorder->attach();
		$this->recorders[] = $recorder;

		return $recorder;
	}

	private function update_test_option( $value ) {
		global $wpdb;

		return $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $value, self::TEST_OPTION ) );
	}

	private function write_transient() {
		global $wpdb;

		return $wpdb->query( $wpdb->prepare( "INSERT INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", '_transient_undo_recorder_test', 'x' ) );
	}

	private function entries() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		return $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * A second connection, which sees only what is committed.
	 */
	private function second_connection() {
		$host   = DB_HOST;
		$port   = null;
		$socket = null;
		if ( preg_match( '/^(.*):(\d+)$/', $host, $matches ) ) {
			$host = $matches[1];
			$port = (int) $matches[2];
		} elseif ( preg_match( '/^(.*):(\/.+)$/', $host, $matches ) ) {
			$host   = $matches[1];
			$socket = $matches[2];
		}
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Needs a connection that is not wpdb's.
		$connection = new \mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket );
		$this->assertSame( 0, $connection->connect_errno, (string) $connection->connect_error );
		return $connection;
	}

	private function committed_value( $sql ) {
		$connection = $this->second_connection();
		$result     = $connection->query( $sql );
		$this->assertNotFalse( $result, $connection->error );
		$row = $result->fetch_row();
		$connection->close();
		return null === $row ? null : $row[0];
	}

	private function committed_entry_reasons() {
		global $wpdb;

		return $this->committed_value( 'SELECT GROUP_CONCAT(partial_reasons) FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) );
	}

	private function committed_test_option() {
		global $wpdb;

		return $this->committed_value( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '" . self::TEST_OPTION . "'" );
	}

	private static function recorder_filters_at_the_last_priority() {
		$filters = isset( $GLOBALS['wp_filter']['query'] ) ? $GLOBALS['wp_filter']['query']->callbacks : array();
		$found   = 0;
		foreach ( isset( $filters[ PHP_INT_MAX ] ) ? $filters[ PHP_INT_MAX ] : array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Recorder ) {
				++$found;
			}
		}
		return $found;
	}

	// Start.

	public function test_with_recording_off_no_recorder_starts_and_no_query_filter_exists() {
		global $wpdb;

		$recorder = Recorder::start_if_enabled( $wpdb, array( 'option', 'update', 'blogname', 'x' ), array(), array(), $this->collector() );

		$this->assertNull( $recorder );
		$this->assertSame( 0, self::recorder_filters_at_the_last_priority() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_with_recording_on_the_filter_is_added_with_the_last_priority() {
		global $wpdb;
		update_option( Command::ENABLED_OPTION, '1', false );

		$recorder          = Recorder::start_if_enabled( $wpdb, array( 'option', 'update', 'blogname', 'x' ), array(), array(), $this->collector() );
		$this->recorders[] = $recorder;

		$this->assertInstanceOf( Recorder::class, $recorder );
		$this->assertSame( PHP_INT_MAX, has_filter( 'query', array( $recorder, 'filter_query' ) ) );
	}

	public function test_wp_cli_undo_zero_in_the_environment_starts_nothing() {
		global $wpdb;
		update_option( Command::ENABLED_OPTION, '1', false );
		putenv( 'WP_CLI_UNDO=0' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The switch under test.

		$this->assertNull( Recorder::start_if_enabled( $wpdb, array( 'post', 'list' ), array(), array(), $this->collector() ) );
		$this->assertSame( 0, self::recorder_filters_at_the_last_priority() );
	}

	public function test_wp_cli_undo_zero_in_the_env_section_of_wp_cli_yml_starts_nothing() {
		global $wpdb;
		update_option( Command::ENABLED_OPTION, '1', false );

		$this->assertNull( Recorder::start_if_enabled( $wpdb, array( 'post', 'list' ), array(), array( 'env' => array( 'WP_CLI_UNDO' => 0 ) ), $this->collector() ) );
	}

	public function test_undo_enable_is_not_recorded() {
		global $wpdb;
		update_option( Command::ENABLED_OPTION, '1', false );

		$this->assertNull( Recorder::start_if_enabled( $wpdb, array( 'undo', 'enable' ), array(), array(), $this->collector() ) );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_a_connection_that_is_not_mysqli_prints_the_refusal_and_starts_nothing() {
		global $wpdb;
		update_option( Command::ENABLED_OPTION, '1', false );
		$not_mysqli      = clone $wpdb;
		$not_mysqli->dbh = new \stdClass();

		$this->assertNull( Recorder::start_if_enabled( $not_mysqli, array( 'post', 'list' ), array(), array(), $this->collector() ) );
		$this->assertSame(
			array( 'wp undo needs MySQL or MariaDB through a mysqli connection. This command is not recorded.' ),
			$this->output_of_kind( 'warning' )
		);
		$this->assertSame( 0, self::recorder_filters_at_the_last_priority() );
	}

	// The entry.

	public function test_the_entry_holds_the_designed_columns_and_closes_partial() {
		global $wpdb;
		wp_set_current_user( 1 );
		$before = gmdate( 'Y-m-d H:i:s', time() - 1 );

		$recorder = $this->started_recorder( Command_Line::mask( array( 'option', 'update', self::TEST_OPTION, 'after' ), array() ) );
		$this->write_transient();
		$this->update_test_option( 'after' );
		$recorder->close();
		$after = gmdate( 'Y-m-d H:i:s', time() + 1 );

		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame( '1', $entry['blog_id'] );
		$this->assertSame( '1', $entry['wp_user'] );
		$this->assertSame( 'option update ' . self::TEST_OPTION . ' after', $entry['command'] );
		$this->assertSame( posix_getpwuid( posix_geteuid() )['name'], $entry['system_user'] );
		$this->assertGreaterThanOrEqual( $before, $entry['started_at'] );
		$this->assertLessThanOrEqual( $entry['finished_at'], $entry['started_at'] );
		$this->assertLessThanOrEqual( $after, $entry['finished_at'] );
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertSame( '["unsupported_statement"]', $entry['partial_reasons'] );
		$this->assertSame( '1', $entry['excluded_count'] );
		$this->assertSame( '0', $entry['row_count'] );
		$this->assertNull( $entry['undone_by'] );
		$this->assertSame( array( sprintf( 'Recorded as undo entry %d (partial: unsupported_statement).', $entry['id'] ) ), $this->output_of_kind( 'log' ) );
		$this->assertSame( 'after', get_option( self::TEST_OPTION ), 'The command must run as without the package.' );
	}

	public function test_the_stored_command_holds_the_mask_and_not_the_secret() {
		$this->started_recorder( Command_Line::mask( array( 'user', 'update', '1' ), array( 'user_pass' => 'correct-horse-battery' ) ) )->filter_query( 'ALTER TABLE x ADD y int' );
		$this->recorders[0]->close();

		$entries = $this->entries();
		$this->assertSame( 'user update 1 --user_pass=***', $entries[0]['command'] );
		$this->assertStringNotContainsString( 'correct-horse-battery', implode( '|', $entries[0] ) );
	}

	public function test_a_command_whose_only_write_is_a_transient_creates_no_entry() {
		$recorder = $this->started_recorder();
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array(), $this->entries() );
		$this->assertSame( 1, $recorder->excluded_count() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_the_package_queries_are_not_looked_at() {
		$recorder = $this->started_recorder();
		$this->update_test_option( 'a' );
		$this->write_transient();
		$recorder->close();

		$this->assertCount( 2, $this->output_of_kind( 'debug' ), implode( "\n", $this->output_of_kind( 'debug' ) ) );
		$this->assertSame( 1, $recorder->excluded_count() );
	}

	public function test_a_package_query_inside_the_filter_does_not_change_how_wpdb_runs_the_command_statement() {
		global $wpdb;
		$this->started_recorder();
		$seen_check_current_query = array();
		$probe                    = static function ( $query ) use ( $wpdb, &$seen_check_current_query ) {
			if ( false !== strpos( $query, 'Grüße' ) ) {
				$seen_check_current_query[] = $wpdb->check_current_query;
			}
			return $query;
		};
		add_filter( 'query', $probe, PHP_INT_MAX );

		$inserted  = $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'undo_recorder_test_insert',
				'option_value' => 'Grüße',
				'autoload'     => 'off',
			)
		);
		$insert_id = $wpdb->insert_id;
		remove_filter( 'query', $probe, PHP_INT_MAX );
		delete_option( 'undo_recorder_test_insert' );

		$this->assertSame( 1, $inserted );
		$this->assertSame( array( false ), $seen_check_current_query, 'wpdb::insert() checked the values; the package query must not make wpdb check them again.' );
		$this->assertGreaterThan( 0, $insert_id );
		$this->assertCount( 1, $this->entries(), 'The entry was created inside the filter of that insert.' );
	}

	// Lazy checks.

	public function test_a_missing_journal_table_warns_once_records_nothing_and_creates_no_table() {
		global $wpdb;
		$journal = new Journal( $wpdb );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $journal->rows_table() ) );

		$recorder = $this->started_recorder();
		$this->update_test_option( 'a' );
		$this->update_test_option( 'b' );
		$recorder->close();

		$this->assertSame(
			array( sprintf( "Recording is on, but the journal table %s is missing. This command is not recorded. Run 'wp undo enable' to recreate it.", $journal->rows_table() ) ),
			$this->output_of_kind( 'warning' )
		);
		$this->assertSame( array( $journal->rows_table() ), $journal->missing_tables() );
		$this->assertSame( array(), $this->entries() );
		$this->assertSame( 'b', get_option( self::TEST_OPTION ) );
	}

	public function test_a_session_sql_mode_with_ansi_quotes_makes_writes_partial_and_excludes_nothing() {
		global $wpdb;
		$wpdb->query( "SET SESSION sql_mode = 'ANSI_QUOTES'" );

		$recorder = $this->started_recorder();
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count() );
		$this->assertSame( '["sql_mode"]', $this->entries()[0]['partial_reasons'] );
	}

	public function test_set_session_sql_mode_during_the_command_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();
		$wpdb->query( "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'" );
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Recorder::REASON_SQL_MODE ), $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count() );
		$this->assertSame( 'x', get_transient( 'undo_recorder_test' ) );
	}

	public function test_set_names_gbk_during_the_command_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();
		$wpdb->query( 'SET NAMES gbk' );
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Recorder::REASON_CHARSET ), $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count() );
		$this->assertCount( 1, $this->entries() );
	}

	public function test_the_entry_row_is_written_intact_after_set_names_gbk_with_a_quote_after_a_multibyte_character() {
		global $wpdb;
		// In gbk, the UTF-8 bytes of 中 end in 0xAD, and 0xAD 0x5C is one gbk
		// character: a backslash that escapes the quote after it would be eaten.
		$command_line = Command_Line::mask( array( 'option', 'update', self::TEST_OPTION, "中'" ), array() );
		$wpdb->query( 'SET NAMES gbk' );

		$recorder = $this->started_recorder( $command_line );
		$this->update_test_option( 'after' );
		$recorder->close();
		$wpdb->set_charset( $wpdb->dbh );

		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( $command_line, $entries[0]['command'] );
		$this->assertSame( '["charset"]', $entries[0]['partial_reasons'] );
	}

	public function test_mariadb_oracle_mode_makes_writes_partial() {
		global $wpdb;
		if ( false === stripos( (string) $wpdb->db_server_info(), 'MariaDB' ) ) {
			$this->markTestSkipped( 'sql_mode ORACLE exists on MariaDB only.' );
		}
		$wpdb->query( "SET SESSION sql_mode = 'ORACLE'" );

		$recorder = $this->started_recorder();
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $recorder->reasons() );
		$this->assertCount( 1, $this->entries() );
	}

	// Transactions.

	public function test_start_transaction_update_commit_writes_the_waiting_reasons_after_the_commit() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'START TRANSACTION' );
		$this->assertSame( '["transaction"]', $this->committed_entry_reasons(), 'The entry is created before the transaction starts.' );

		$this->update_test_option( 'inside' );
		$this->assertSame( '["transaction"]', $this->committed_entry_reasons(), 'Nothing is written while the transaction is open.' );

		$wpdb->query( 'COMMIT' );
		$this->assertSame( '["transaction"]', $this->committed_entry_reasons(), 'The reasons wait until the COMMIT has run.' );

		$recorder->close();

		$this->assertSame( '["transaction","unsupported_statement"]', $this->committed_entry_reasons() );
		$this->assertSame( 'partial', $this->committed_value( 'SELECT status FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) ) );
		$this->assertSame( 'inside', $this->committed_test_option() );
	}

	public function test_reasons_written_after_the_command_rolled_back_its_own_transaction_survive() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'START TRANSACTION' );
		$this->update_test_option( 'inside' );
		$wpdb->query( 'ROLLBACK' );
		$wpdb->get_var( 'SELECT 1' );

		$this->assertSame( '["transaction","unsupported_statement"]', $this->committed_entry_reasons() );
		$this->assertSame( 'before', $this->committed_test_option() );
		$recorder->close();
	}

	public function test_the_closer_rolls_back_an_open_transaction_and_commits_the_entry() {
		$recorder = $this->started_recorder();
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );
		$this->update_test_option( 'inside' );
		$recorder->close();

		$this->assertSame( 'before', $this->committed_test_option(), 'The user\'s update is rolled back, as when the connection closes.' );
		$this->assertSame( '["transaction","unsupported_statement"]', $this->committed_entry_reasons() );
		$this->assertSame( 'partial', $this->entries()[0]['status'] );
	}

	public function test_the_closer_commits_the_entry_after_set_autocommit_zero() {
		$recorder = $this->started_recorder();
		global $wpdb;

		$wpdb->query( 'SET autocommit = 0' );
		$this->update_test_option( 'inside' );
		$recorder->close();

		$this->assertSame( 'before', $this->committed_test_option() );
		$this->assertSame( '["transaction","unsupported_statement"]', $this->committed_entry_reasons() );
		$this->assertNotNull( $this->committed_value( 'SELECT finished_at FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) ) );
	}

	// Failures.

	public function test_a_failed_entry_insert_warns_that_the_command_was_not_recorded_and_the_command_runs_on() {
		global $wpdb;
		$entries_table = ( new Journal( $wpdb ) )->entries_table();
		$breaker       = static function ( $query ) use ( $entries_table ) {
			return 0 === strpos( $query, 'INSERT INTO `' . $entries_table . '`' ) ? 'INSERT INTO no_such_table_for_qa VALUES (1)' : $query;
		};
		add_filter( 'query', $breaker, 10 );

		$recorder = $this->started_recorder();
		$this->update_test_option( 'after' );
		$recorder->close();
		remove_filter( 'query', $breaker, 10 );

		$warnings = $this->output_of_kind( 'warning' );
		$this->assertCount( 1, $warnings );
		$this->assertStringStartsWith( 'wp undo could not record this command: ', $warnings[0] );
		$this->assertStringContainsString( 'no_such_table_for_qa', $warnings[0] );
		$this->assertSame( array(), $this->entries() );
		$this->assertSame( 'after', get_option( self::TEST_OPTION ) );
	}

	public function test_a_failed_journal_write_marks_the_entry_with_recording_error_and_warns_once() {
		global $wpdb;
		$entries_table = ( new Journal( $wpdb ) )->entries_table();
		$broken_once   = false;
		$breaker       = static function ( $query ) use ( $entries_table, &$broken_once ) {
			if ( ! $broken_once && 0 === strpos( $query, 'UPDATE `' . $entries_table . '`' ) ) {
				$broken_once = true;
				return 'UPDATE no_such_table_for_qa SET x = 1';
			}
			return $query;
		};
		add_filter( 'query', $breaker, 10 );

		$recorder = $this->started_recorder();
		$this->update_test_option( 'after' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'again', self::TEST_OPTION ) );
		$recorder->close();
		remove_filter( 'query', $breaker, 10 );

		$warnings = $this->output_of_kind( 'warning' );
		$this->assertCount( 1, $warnings );
		$this->assertStringStartsWith( 'wp undo stopped recording this command: ', $warnings[0] );
		$this->assertStringEndsWith( '. The entry is marked partial.', $warnings[0] );
		$this->assertSame( '["unsupported_statement","limit","recording_error"]', $this->entries()[0]['partial_reasons'] );
		$this->assertSame( 'partial', $this->entries()[0]['status'] );
		$this->assertSame( 'again', get_option( self::TEST_OPTION ) );
	}


	public function test_two_late_writes_in_the_same_second_close_the_entry_twice_without_a_warning() {
		$recorder = $this->started_recorder();
		$this->update_test_option( 'during' );
		$recorder->close();

		$this->update_test_option( 'late one' );
		$this->update_test_option( 'late two' );

		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertSame( '["unsupported_statement","recording_error"]', $this->entries()[0]['partial_reasons'] );
		$this->assertSame( 'partial', $this->entries()[0]['status'] );
	}

	public function test_a_statement_a_later_filter_rewrote_into_start_transaction_is_applied_before_the_next_journal_write() {
		global $wpdb;
		$recorder = $this->started_recorder();
		$rewrite  = static function ( $query ) {
			return 'SELECT 43' === $query ? 'START TRANSACTION' : $query;
		};
		add_filter( 'query', $rewrite, PHP_INT_MAX );

		$wpdb->query( 'SELECT 43' );
		$this->update_test_option( 'inside' );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();
		remove_filter( 'query', $rewrite, PHP_INT_MAX );

		$this->assertSame( 'before', $this->committed_test_option(), 'Precondition: the rewritten START TRANSACTION ran and the ROLLBACK undid the update.' );
		$this->assertSame( '["transaction","unsupported_statement"]', $this->committed_entry_reasons(), 'The entry must not be written into the transaction that the ROLLBACK removed.' );
	}

	public function test_autocommit_off_before_recording_started_holds_the_journal_writes() {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 0' );
		$recorder = $this->started_recorder();

		$this->update_test_option( 'inside' );
		$this->assertNull( $this->committed_entry_reasons(), 'The entry INSERT would have joined the command\'s transaction.' );

		$recorder->close();
		$this->assertSame( '["unsupported_statement"]', $this->committed_entry_reasons() );
	}

	public function test_autocommit_off_before_recording_a_write_without_commit_and_a_normal_end_leave_an_entry_without_a_warning() {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 0' );
		$recorder = $this->started_recorder();
		$this->update_test_option( 'never committed' );

		// The closer's second turn writes into the open transaction ...
		$recorder->close_at_normal_end();
		// ... and the final step at the end of the shutdown queue rolls it back, writes and commits.
		$recorder->close_again();

		$this->assertSame( 'before', $this->committed_test_option() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertSame( '["unsupported_statement"]', $this->committed_entry_reasons() );
		$this->assertSame( 'partial', $this->committed_value( 'SELECT status FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) ) );
		$this->assertSame( '1', $this->committed_value( 'SELECT COUNT(*) FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) ) );
	}

	public function test_set_completion_type_counts_as_a_possibly_open_transaction() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( "SET completion_type = 'CHAIN'" );
		$this->update_test_option( 'inside' );
		$wpdb->query( 'COMMIT' );
		$this->update_test_option( 'second' );
		$recorder->close();
		$wpdb->query( "SET completion_type = 'NO_CHAIN'" );

		$this->assertSame( 'partial', $this->committed_value( 'SELECT status FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) ) );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	// bypass_command.

	public function test_a_wp_db_command_inside_a_recorded_process_marks_the_entry_partial_and_prints_nothing() {
		$recorder = $this->started_recorder();

		WP_CLI::do_hook( 'before_invoke:db query' );
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_BYPASS_COMMAND ), $recorder->reasons() );
		$this->assertSame( '["bypass_command"]', $this->entries()[0]['partial_reasons'] );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}
}
