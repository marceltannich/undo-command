<?php

namespace Tannich\Undo_Command\Tests\Integration;

use ReflectionProperty;
use Tannich\Undo_Command\Command;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Statement;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;
use WP_UnitTestCase;

/**
 * Runs the subcommands inside the WordPress test suite. WP-CLI's Execution
 * logger collects the output, and capture_exit turns WP_CLI::error() into an
 * ExitException, as WP_CLI::runcommand() does. Like Journal_Schema_Test, the
 * tables are real and removed in tear_down().
 */
final class Command_Test extends WP_UnitTestCase {

	private $logger;

	private $original_wpdb;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		// WP_CLI::confirm() reads the --yes flag through this file's helpers.
		require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
	}

	public function set_up() {
		parent::set_up();
		$this->original_wpdb = $GLOBALS['wpdb'];
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->logger = new Execution();
		WP_CLI::set_logger( $this->logger );
		$this->set_capture_exit( true );
	}

	public function tear_down() {
		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the connection a test swapped.
		global $wpdb;

		$this->set_capture_exit( false );
		WP_CLI::set_logger( null );

		delete_option( Command::ENABLED_OPTION );
		$journal = new Journal( $wpdb );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
		}
		parent::tear_down();
	}

	private function set_capture_exit( $capture_exit ) {
		$property = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		// Needed before PHP 8.1; deprecated in 8.5.
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( null, $capture_exit );
	}

	private function run_enable() {
		try {
			( new Command() )->enable();
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		}
		return 0;
	}

	private function run_disable( array $assoc_args ) {
		try {
			( new Command() )->disable( array(), $assoc_args );
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		}
		return 0;
	}

	private function show_create_table( $table_name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		return $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $table_name ), ARRAY_N )[1];
	}

	/**
	 * SHOW CREATE TABLE of the rows table as install() creates it, which
	 * is how the running server spells the design. The table is dropped again.
	 */
	private function fresh_rows_definition() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$definition = $this->show_create_table( $journal->rows_table() );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $table_name ) );
		}
		return $definition;
	}

	private function stored_option_row() {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Command::ENABLED_OPTION ),
			ARRAY_A
		);
	}

	private function show_create_tables() {
		global $wpdb;

		$journal     = new Journal( $wpdb );
		$definitions = array();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$definitions[] = $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $table_name ), ARRAY_N )[1];
		}

		return $definitions;
	}

	public function test_the_real_wpdb_passes_the_database_check() {
		global $wpdb;

		$this->assertSame(
			'',
			Command::refusal_reason(
				$wpdb,
				is_multisite(),
				array(
					'DATABASE_TYPE' => defined( 'DATABASE_TYPE' ) ? constant( 'DATABASE_TYPE' ) : null,
					'DB_ENGINE'     => defined( 'DB_ENGINE' ) ? constant( 'DB_ENGINE' ) : null,
				)
			)
		);
	}

	public function test_enable_creates_the_tables_and_stores_the_option_without_autoload() {
		global $wpdb;

		( new Command() )->enable();

		$this->assertSame( array(), ( new Journal_Schema( $wpdb ) )->missing_tables() );
		$option_row = $this->stored_option_row();
		$this->assertSame( '1', $option_row['option_value'] );
		// WordPress 6.0 to 6.5 write `no`, 6.6 and later `off`.
		$this->assertContains( $option_row['autoload'], array( 'no', 'off' ) );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( "Warning: This version cannot undo anything yet.\n", $this->logger->stderr );
	}

	public function test_enable_twice_reports_already_on_and_changes_no_table_and_no_row() {
		global $wpdb;

		$command = new Command();
		$command->enable();
		$journal = new Journal( $wpdb );
		// A plain INSERT: wpdb::insert() would cache the column lengths of
		// this table name for the rest of the process, and a later test that
		// creates a table with the same name and other columns would fail.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Statement::quote_identifier( $journal->entries_table() ) . ' (command, started_at, status) VALUES (%s, %s, %s)', 'wp option update blogname Example', '2026-01-01 00:00:00', 'ready' ) );
		$definitions_before = $this->show_create_tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$entries_before       = $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $journal->entries_table() ), ARRAY_A );
		$option_before        = $this->stored_option_row();
		$this->logger->stdout = '';

		$command->enable();

		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertSame( $definitions_before, $this->show_create_tables() );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$this->assertSame( $entries_before, $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $journal->entries_table() ), ARRAY_A ) );
		$this->assertSame( $option_before, $this->stored_option_row() );
	}

	public function test_enable_replaces_a_hand_set_value_and_turns_autoload_off() {
		add_option( Command::ENABLED_OPTION, 'yes', '', true );

		( new Command() )->enable();

		$option_row = $this->stored_option_row();
		$this->assertSame( '1', $option_row['option_value'] );
		$this->assertContains( $option_row['autoload'], array( 'no', 'off' ) );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
	}

	public function test_enable_stores_no_option_when_a_table_cannot_be_created() {
		global $wpdb;

		$break_rows_table = static function ( $query ) {
			return str_replace( 'operation char(1)', 'operation no_such_type', $query );
		};
		add_filter( 'query', $break_rows_table );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = null;
		try {
			( new Command() )->enable();
		} catch ( ExitException $exit ) {
			$exit_code = $exit->getCode();
		}

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_rows_table );

		$this->assertSame( 1, $exit_code );
		$this->assertNull( $this->stored_option_row() );
		$this->assertStringStartsWith( 'Error: Could not create the journal tables: ', $this->logger->stderr );
		$this->assertStringContainsString( 'no_such_type', $this->logger->stderr );
		$this->assertStringEndsWith( ". The recording setting was left as it was.\n", $this->logger->stderr );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function test_disable_deletes_the_option_and_keeps_the_tables_and_their_rows() {
		global $wpdb;

		$command = new Command();
		$command->enable();
		$journal = new Journal_Schema( $wpdb );
		// A plain INSERT: wpdb::insert() would cache the column lengths of
		// this table name for the rest of the process, and a later test that
		// creates a table with the same name and other columns would fail.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Statement::quote_identifier( $journal->entries_table() ) . ' (command, started_at, status) VALUES (%s, %s, %s)', 'wp option update blogname Example', '2026-01-01 00:00:00', 'ready' ) );
		$this->logger->stdout = '';

		$command->disable( array(), array( 'yes' => true ) );

		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array(), $journal->missing_tables() );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Statement::quote_identifier( $journal->entries_table() ) ) );
		$this->assertSame( "Success: Recording is off for this site. The journal was kept.\n", $this->logger->stdout );
	}

	public function test_disable_when_off_says_so_and_leaves_a_hand_set_value_alone() {
		add_option( Command::ENABLED_OPTION, '0', '', false );

		( new Command() )->disable( array(), array() );

		$this->assertSame( '0', $this->stored_option_row()['option_value'] );
		$this->assertSame( "Success: Recording was already off for this site.\n", $this->logger->stdout );
	}

	public function data_rows_tables_that_differ_from_the_design() {
		return array(
			'column type'       => array(
				static function ( $definition ) {
					return str_replace( '`pk_json` varbinary(255)', '`pk_json` varbinary(20)', $definition );
				},
				'column pk_json is varbinary(20), expected varbinary(255)',
			),
			'engine'            => array(
				static function ( $definition ) {
					return str_replace( 'ENGINE=InnoDB', 'ENGINE=MyISAM', $definition );
				},
				'engine is MyISAM, expected InnoDB',
			),
			'no AUTO_INCREMENT' => array(
				static function ( $definition ) {
					return preg_replace( '/(`id` [^,]*?) AUTO_INCREMENT/', '$1', $definition );
				},
				'column id has no AUTO_INCREMENT',
			),
			'primary key'       => array(
				static function ( $definition ) {
					return str_replace( 'PRIMARY KEY (`id`)', 'PRIMARY KEY (`id`,`entry_id`)', $definition );
				},
				'primary key is (id, entry_id), expected (id)',
			),
			'unexpected column' => array(
				static function ( $definition ) {
					return str_replace( '  PRIMARY KEY', "  `extra` int DEFAULT NULL,\n  PRIMARY KEY", $definition );
				},
				'unexpected column extra',
			),
			'missing key'       => array(
				static function ( $definition ) {
					return preg_replace( '/,\s*KEY `entry_seq` \(`entry_id`,`seq`\)/', '', $definition );
				},
				'missing key entry_seq',
			),
			'view'              => array(
				static function () {
					return 'CREATE VIEW {TABLE} AS SELECT 1 AS id';
				},
				'it is a view',
			),
		);
	}

	/**
	 * @dataProvider data_rows_tables_that_differ_from_the_design
	 */
	public function test_enable_refuses_a_rows_table_that_differs_and_creates_nothing( $make_definition, $expected_difference ) {
		global $wpdb;

		$journal    = new Journal_Schema( $wpdb );
		$rows_table = $journal->rows_table();
		$definition = call_user_func( $make_definition, $this->fresh_rows_definition() );
		$definition = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE {TABLE}', $definition );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$this->assertNotFalse( $wpdb->query( str_replace( '{TABLE}', Statement::quote_identifier( $rows_table ), $definition ) ), $wpdb->last_error );
		$definition_before = $this->show_create_table( $rows_table );

		$exit_code        = $this->run_enable();
		$definition_after = $this->show_create_table( $rows_table );
		$missing_tables   = $journal->missing_tables();
		if ( 0 === strpos( $definition, 'CREATE VIEW' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$wpdb->query( 'DROP VIEW ' . Statement::quote_identifier( $rows_table ) );
		}

		$this->assertSame( 1, $exit_code );
		$this->assertSame(
			"Error: Table {$rows_table} exists but does not match the journal definition: {$expected_difference}. Nothing was changed. Rename the table, then run 'wp undo enable' again.\n",
			$this->logger->stderr
		);
		$this->assertSame( '', $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array( $journal->entries_table() ), $missing_tables, 'The entries table was created although the rows table differs.' );
		$this->assertSame( $definition_before, $definition_after );
	}

	public function test_enable_keeps_a_created_table_that_fails_verification_and_stores_no_option() {
		global $wpdb;

		$journal    = new Journal_Schema( $wpdb );
		$rows_table = $journal->rows_table();
		// A server that substitutes another engine for InnoDB.
		$substitute_engine = static function ( $query ) use ( $rows_table ) {
			if ( 0 === strpos( $query, 'CREATE TABLE IF NOT EXISTS ' . Statement::quote_identifier( $rows_table ) ) ) {
				return str_replace( 'ENGINE=InnoDB', 'ENGINE=MyISAM', $query );
			}
			return $query;
		};
		add_filter( 'query', $substitute_engine );

		$exit_code = $this->run_enable();
		remove_filter( 'query', $substitute_engine );

		$this->assertSame( 1, $exit_code );
		$this->assertSame(
			"Error: Could not create the journal tables: table {$rows_table} does not match the journal definition: engine is MyISAM, expected InnoDB. The recording setting was left as it was.\n",
			$this->logger->stderr
		);
		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array(), $journal->missing_tables(), 'A table that enable created was dropped.' );
	}

	public function test_enable_when_already_on_and_a_missing_table_cannot_be_created_leaves_recording_on() {
		global $wpdb;

		$this->assertSame( 0, $this->run_enable() );
		$journal = new Journal( $wpdb );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $journal->rows_table() ) );
		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$break_rows_table     = static function ( $query ) {
			return str_replace( 'operation char(1)', 'operation no_such_type', $query );
		};
		add_filter( 'query', $break_rows_table );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = $this->run_enable();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_rows_table );

		$this->assertSame( 1, $exit_code );
		$this->assertStringStartsWith( 'Error: Could not create the journal tables: ', $this->logger->stderr );
		$this->assertStringContainsString( 'no_such_type', $this->logger->stderr );
		$this->assertStringEndsWith( ". The recording setting was left as it was.\n", $this->logger->stderr );
		$this->assertSame( '1', $this->stored_option_row()['option_value'] );
	}

	public function test_enable_names_the_database_error_when_the_option_cannot_be_stored() {
		global $wpdb;

		$options_table = $wpdb->options;
		$break_insert  = static function ( $query ) use ( $options_table ) {
			if ( 0 === strpos( $query, "INSERT INTO `{$options_table}`" ) && false !== strpos( $query, Command::ENABLED_OPTION ) ) {
				return str_replace( "INSERT INTO `{$options_table}`", 'INSERT INTO `no_such_options_table`', $query );
			}
			return $query;
		};
		add_filter( 'query', $break_insert );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = $this->run_enable();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_insert );

		$this->assertSame( 1, $exit_code );
		$this->assertStringStartsWith( 'Error: Could not store the option undo_command_enabled: ', $this->logger->stderr );
		$this->assertStringContainsString( 'no_such_options_table', $this->logger->stderr );
		$this->assertStringEndsWith( ". Recording was not turned on.\n", $this->logger->stderr );
		$this->assertNull( $this->stored_option_row() );
	}

	public function test_enable_does_not_print_a_database_error_that_no_query_of_the_option_call_set() {
		global $wpdb;

		// Leaves an error in wpdb without a query, as an earlier failure or a
		// plugin would, and keeps the old value, so that update_option()
		// returns false without sending a query.
		$leave_error_and_keep_old_value = static function ( $value, $old_value ) use ( $wpdb ) {
			$wpdb->last_error = 'An error from an earlier query';
			return $old_value;
		};
		add_filter( 'pre_update_option_' . Command::ENABLED_OPTION, $leave_error_and_keep_old_value, 10, 2 );

		$exit_code = $this->run_enable();

		remove_filter( 'pre_update_option_' . Command::ENABLED_OPTION, $leave_error_and_keep_old_value, 10 );
		$wpdb->last_error = '';

		$this->assertSame( 1, $exit_code );
		$this->assertSame(
			"Error: Could not store the option undo_command_enabled: the database gave no reason. Recording was not turned on.\n",
			$this->logger->stderr
		);
		$this->assertNull( $this->stored_option_row() );
	}

	public function test_disable_names_the_database_error_when_the_option_cannot_be_deleted() {
		global $wpdb;

		$this->assertSame( 0, $this->run_enable() );
		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$options_table        = $wpdb->options;
		$break_delete         = static function ( $query ) use ( $options_table ) {
			if ( 0 === strpos( $query, "DELETE FROM `{$options_table}`" ) && false !== strpos( $query, Command::ENABLED_OPTION ) ) {
				return str_replace( "DELETE FROM `{$options_table}`", 'DELETE FROM `no_such_options_table`', $query );
			}
			return $query;
		};
		add_filter( 'query', $break_delete );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = $this->run_disable( array( 'yes' => true ) );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_delete );

		$this->assertSame( 1, $exit_code );
		$this->assertStringStartsWith( 'Error: Could not delete the option undo_command_enabled: ', $this->logger->stderr );
		$this->assertStringContainsString( 'no_such_options_table', $this->logger->stderr );
		$this->assertStringEndsWith( ". Recording is still on.\n", $this->logger->stderr );
		$this->assertSame( '1', $this->stored_option_row()['option_value'] );
	}

	public function test_enable_refuses_a_connection_that_is_not_mysqli_and_changes_nothing() {
		global $wpdb;

		$other_connection = clone $wpdb;
		$connection       = new ReflectionProperty( \wpdb::class, 'dbh' );
		if ( PHP_VERSION_ID < 80100 ) {
			$connection->setAccessible( true );
		}
		$connection->setValue( $other_connection, new \stdClass() );
		$GLOBALS['wpdb'] = $other_connection; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().

		$exit_code = $this->run_enable();

		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The checks below need the real connection.
		$this->assertSame( 1, $exit_code );
		$this->assertSame( "Error: wp undo needs MySQL or MariaDB through a mysqli connection. Nothing was changed.\n", $this->logger->stderr );
		$this->assertNull( $this->stored_option_row() );
		$journal = new Journal_Schema( $this->original_wpdb );
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $journal->missing_tables() );
	}

	public function test_enable_that_loses_the_create_race_to_another_process_succeeds_quietly() {
		global $wpdb;

		$rows_definition = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE {TABLE}', $this->fresh_rows_definition() );
		$journal         = new Journal( $wpdb );
		$rows_table      = $journal->rows_table();
		$other_process   = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$raced           = false;
		$create_first    = static function ( $query ) use ( &$create_first, &$raced, $rows_table, $other_process, $rows_definition ) {
			if ( 0 === strpos( $query, 'CREATE TABLE IF NOT EXISTS ' . Statement::quote_identifier( $rows_table ) ) ) {
				remove_filter( 'query', $create_first );
				$raced = true;
				// Two real processes run with autocommit; the test case does
				// not, and its open transaction would hold a metadata lock.
				$GLOBALS['wpdb']->query( 'COMMIT' );
				$other_process->query( 'SET SESSION lock_wait_timeout = 5' );
				$other_process->query( str_replace( '{TABLE}', Statement::quote_identifier( $rows_table ), $rows_definition ) );
			}
			return $query;
		};
		add_filter( 'query', $create_first );

		$exit_code = $this->run_enable();
		remove_filter( 'query', $create_first );
		$other_process->close();

		$this->assertSame( 0, $exit_code );
		$this->assertTrue( $raced, 'enable sent no CREATE TABLE for the rows table, so nothing raced.' );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( "Warning: This version cannot undo anything yet.\n", $this->logger->stderr );
		$this->assertSame( '1', $this->stored_option_row()['option_value'] );
	}

	public function test_enable_refuses_a_table_prefix_too_long_for_the_journal_names() {
		global $wpdb;

		$long_prefix                   = str_repeat( 'p', 60 ) . '_';
		$long_prefix_wpdb              = clone $wpdb;
		$long_prefix_wpdb->base_prefix = $long_prefix;
		$GLOBALS['wpdb']               = $long_prefix_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().

		$exit_code = $this->run_enable();

		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The checks below need the real connection.
		$this->assertSame( 1, $exit_code );
		$this->assertSame(
			"Error: The journal table name {$long_prefix}undo_entries cannot be used: an identifier cannot be longer than 64 characters. Nothing was changed.\n",
			$this->logger->stderr
		);
		$this->assertSame( '', $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array(), $this->original_wpdb->get_col( $this->original_wpdb->prepare( 'SHOW TABLES LIKE %s', $this->original_wpdb->esc_like( $long_prefix ) . '%' ) ) );
	}

	public function test_enable_turns_autoload_off_in_place_and_never_removes_the_option() {
		global $wpdb;

		$this->assertSame( 0, $this->run_enable() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Sets up an autoloaded value as `wp option update` leaves it.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = %s WHERE option_name = %s", 'yes', Command::ENABLED_OPTION ) );
		wp_cache_flush();
		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$option_writes        = array();
		$record_option_writes = static function ( $query ) use ( &$option_writes ) {
			if ( false !== strpos( $query, Command::ENABLED_OPTION ) && 1 === preg_match( '/^\s*(INSERT|DELETE|UPDATE|REPLACE)\b/i', $query, $statement ) ) {
				$option_writes[] = strtoupper( $statement[1] );
			}
			return $query;
		};
		add_filter( 'query', $record_option_writes );

		$exit_code = $this->run_enable();
		remove_filter( 'query', $record_option_writes );

		$this->assertSame( 0, $exit_code );
		$this->assertSame( array( 'UPDATE' ), $option_writes );
		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$option_row = $this->stored_option_row();
		$this->assertSame( '1', $option_row['option_value'] );
		$this->assertContains( $option_row['autoload'], array( 'no', 'off' ) );
		$this->assertSame( '1', get_option( Command::ENABLED_OPTION ), 'The option cache still holds the old row.' );
	}

	public function data_journal_tables_with_behaviour_of_their_own() {
		return array(
			'generated column' => array(
				'rows',
				array( 'ALTER TABLE {TABLE} DROP COLUMN after_hash, ADD COLUMN after_hash binary(20) GENERATED ALWAYS AS (UNHEX(SHA1(pk_json))) VIRTUAL AFTER before_data' ),
				'column after_hash is generated',
			),
			'ON UPDATE'        => array(
				'entries',
				array( 'ALTER TABLE {TABLE} MODIFY finished_at datetime NULL ON UPDATE CURRENT_TIMESTAMP' ),
				'column finished_at has ON UPDATE CURRENT_TIMESTAMP',
			),
			'CHECK constraint' => array(
				'rows',
				array( "ALTER TABLE {TABLE} ADD CONSTRAINT impl_operation_check CHECK (operation IN ('U', 'D', 'I'))" ),
				'it has a CHECK constraint impl_operation_check',
			),
			'trigger'          => array(
				'rows',
				array( 'CREATE TRIGGER impl_rows_trigger BEFORE INSERT ON {TABLE} FOR EACH ROW SET NEW.seq = NEW.seq' ),
				'it has a trigger impl_rows_trigger',
			),
			'foreign key to'   => array(
				'rows',
				array( 'CREATE TABLE {OTHER} (rows_id bigint unsigned NOT NULL, CONSTRAINT impl_child_fk FOREIGN KEY (rows_id) REFERENCES {TABLE} (id)) ENGINE=InnoDB' ),
				'it is referenced by the foreign key impl_child_fk of table {OTHER_NAME}',
			),
		);
	}

	/**
	 * @dataProvider data_journal_tables_with_behaviour_of_their_own
	 */
	public function test_enable_names_what_changes_how_a_journal_table_behaves( $journal_table, $statements, $expected_difference ) {
		global $wpdb;

		$journal    = new Journal_Schema( $wpdb );
		$table_name = 'rows' === $journal_table ? $journal->rows_table() : $journal->entries_table();
		$other_name = $wpdb->base_prefix . 'impl_child';
		$journal->install();
		foreach ( $statements as $statement ) {
			$statement = str_replace( array( '{TABLE}', '{OTHER}' ), array( Statement::quote_identifier( $table_name ), Statement::quote_identifier( $other_name ) ), $statement );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed test statements with quoted identifiers.
			$this->assertNotFalse( $wpdb->query( $statement ), $wpdb->last_error );
		}

		$exit_code = $this->run_enable();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $other_name ) );

		$this->assertSame( 1, $exit_code );
		$this->assertSame(
			"Error: Table {$table_name} exists but does not match the journal definition: " . str_replace( '{OTHER_NAME}', $other_name, $expected_difference ) . ". Nothing was changed. Rename the table, then run 'wp undo enable' again.\n",
			$this->logger->stderr
		);
		$this->assertNull( $this->stored_option_row() );
	}

	public function test_enable_refuses_when_the_journal_tables_cannot_be_checked_and_creates_nothing() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		// The table lookup fails, as it would for a user without access to
		// information_schema or on a server error.
		$break_table_lookup = static function ( $query ) {
			return str_replace( 'FROM information_schema.TABLES', 'FROM information_schema.NO_SUCH_VIEW', $query );
		};
		add_filter( 'query', $break_table_lookup );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = $this->run_enable();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_table_lookup );

		$this->assertSame( 1, $exit_code );
		$this->assertStringStartsWith( 'Error: Table ' . $journal->entries_table() . ' could not be checked: ', $this->logger->stderr );
		$this->assertStringContainsStringIgnoringCase( 'NO_SUCH_VIEW', $this->logger->stderr );
		$this->assertStringEndsWith( ". Nothing was changed.\n", $this->logger->stderr );
		$this->assertSame( '', $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $journal->missing_tables() );
	}

	public function test_enable_stores_no_option_when_a_created_table_cannot_be_checked() {
		global $wpdb;

		$journal = new Journal( $wpdb );
		$created = false;
		// Breaks the key lookup only after enable has created a table, so
		// that step 3 is the one that fails.
		$break_key_lookup_after_create = static function ( $query ) use ( &$created ) {
			if ( 0 === strpos( $query, 'CREATE TABLE IF NOT EXISTS' ) ) {
				$created = true;
			}
			return $created ? str_replace( 'FROM information_schema.STATISTICS', 'FROM information_schema.NO_SUCH_VIEW', $query ) : $query;
		};
		add_filter( 'query', $break_key_lookup_after_create );
		$suppress = $wpdb->suppress_errors( true );

		$exit_code = $this->run_enable();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_key_lookup_after_create );

		$this->assertTrue( $created );
		$this->assertSame( 1, $exit_code );
		$this->assertStringStartsWith( 'Error: Could not create the journal tables: table ' . $journal->entries_table() . ' could not be checked: ', $this->logger->stderr );
		$this->assertStringEndsWith( ". The recording setting was left as it was.\n", $this->logger->stderr );
		$this->assertNull( $this->stored_option_row() );
	}
}
