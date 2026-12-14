<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Missing_Journal_Tables.php';

use ReflectionProperty;
use Tannich\Undo_Command\Undo_Command;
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
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifiers quoted by the helper or fixed test names.
 */
final class Undo_Command_Test extends WP_UnitTestCase {

	use Missing_Journal_Tables;

	private $logger;

	private $original_wpdb;

	private $created_tables = array();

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

		$wpdb->query( 'SET SESSION default_storage_engine = InnoDB' );
		delete_option( Undo_Command::ENABLED_OPTION );
		$journal = new Journal( $wpdb );
		$tables  = array_merge( array( $journal->entries_table(), $journal->rows_table() ), $this->created_tables );
		foreach ( array_unique( $tables ) as $table_name ) {
			// A name over 64 characters can never have been created.
			if ( strlen( $table_name ) <= 64 ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
			}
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
			( new Undo_Command() )->enable();
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		}
		return 0;
	}

	private function run_disable( array $assoc_args ) {
		try {
			( new Undo_Command() )->disable( array(), $assoc_args );
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		}
		return 0;
	}

	private function show_create_table( $table_name ) {
		global $wpdb;

		return $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $table_name ), ARRAY_N )[1];
	}

	/**
	 * SHOW CREATE TABLE without AUTO_INCREMENT=n, which changes with the rows, not with the structure.
	 */
	private function structure_of( $table_name ) {
		return preg_replace( '/ AUTO_INCREMENT=\d+/', '', $this->show_create_table( $table_name ) );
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
			$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $table_name ) );
		}
		return $definition;
	}

	private function stored_option_row() {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Undo_Command::ENABLED_OPTION ),
			ARRAY_A
		);
	}

	private function show_create_tables() {
		global $wpdb;

		$journal     = new Journal( $wpdb );
		$definitions = array();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$definitions[] = $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $table_name ), ARRAY_N )[1];
		}

		return $definitions;
	}

	public function test_the_real_wpdb_passes_the_database_check() {
		global $wpdb;

		$this->assertSame(
			'',
			Undo_Command::refusal_reason(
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

		( new Undo_Command() )->enable();

		$this->assertSame( array(), $this->missing_journal_tables( new Journal_Schema( $wpdb ) ) );
		$option_row = $this->stored_option_row();
		$this->assertSame( '1', $option_row['option_value'] );
		// WordPress 6.0 to 6.5 write `no`, 6.6 and later `off`.
		$this->assertContains( $option_row['autoload'], array( 'no', 'off' ) );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( '', $this->logger->stderr );
	}

	public function test_enable_twice_reports_already_on_and_changes_no_table_and_no_row() {
		global $wpdb;

		$command = new Undo_Command();
		$command->enable();
		$journal = new Journal( $wpdb );
		// A plain INSERT: wpdb::insert() would cache the column lengths of
		// this table name for the rest of the process, and a later test that
		// creates a table with the same name and other columns would fail.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Statement::quote_identifier( $journal->entries_table() ) . ' (command, started_at, status) VALUES (%s, %s, %s)', 'wp option update blogname Example', '2026-01-01 00:00:00', 'ready' ) );
		$definitions_before   = $this->show_create_tables();
		$entries_before       = $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $journal->entries_table() ), ARRAY_A );
		$option_before        = $this->stored_option_row();
		$this->logger->stdout = '';

		$command->enable();

		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertSame( $definitions_before, $this->show_create_tables() );
		$this->assertSame( $entries_before, $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $journal->entries_table() ), ARRAY_A ) );
		$this->assertSame( $option_before, $this->stored_option_row() );
	}

	public function test_enable_replaces_a_hand_set_value_and_turns_autoload_off() {
		add_option( Undo_Command::ENABLED_OPTION, 'yes', '', true );

		( new Undo_Command() )->enable();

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
			( new Undo_Command() )->enable();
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

		$command = new Undo_Command();
		$command->enable();
		$journal = new Journal_Schema( $wpdb );
		// A plain INSERT: wpdb::insert() would cache the column lengths of
		// this table name for the rest of the process, and a later test that
		// creates a table with the same name and other columns would fail.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Statement::quote_identifier( $journal->entries_table() ) . ' (command, started_at, status) VALUES (%s, %s, %s)', 'wp option update blogname Example', '2026-01-01 00:00:00', 'ready' ) );
		$this->logger->stdout = '';

		$command->disable( array(), array( 'yes' => true ) );

		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( array(), $this->missing_journal_tables( $journal ) );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Statement::quote_identifier( $journal->entries_table() ) ) );
		$this->assertSame( "Success: Recording is off for this site. The journal was kept.\n", $this->logger->stdout );
	}

	public function test_disable_when_off_says_so_and_leaves_a_hand_set_value_alone() {
		add_option( Undo_Command::ENABLED_OPTION, '0', '', false );

		( new Undo_Command() )->disable( array(), array() );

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
		$this->assertNotFalse( $wpdb->query( str_replace( '{TABLE}', Statement::quote_identifier( $rows_table ), $definition ) ), $wpdb->last_error );
		$definition_before = $this->show_create_table( $rows_table );

		$exit_code        = $this->run_enable();
		$definition_after = $this->show_create_table( $rows_table );
		$missing_tables   = $this->missing_journal_tables( $journal );
		if ( 0 === strpos( $definition, 'CREATE VIEW' ) ) {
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
		$this->assertSame( array(), $this->missing_journal_tables( $journal ), 'A table that enable created was dropped.' );
	}

	public function test_enable_when_already_on_and_a_missing_table_cannot_be_created_leaves_recording_on() {
		global $wpdb;

		$this->assertSame( 0, $this->run_enable() );
		$journal = new Journal( $wpdb );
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
			if ( 0 === strpos( $query, "INSERT INTO `{$options_table}`" ) && false !== strpos( $query, Undo_Command::ENABLED_OPTION ) ) {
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
		add_filter( 'pre_update_option_' . Undo_Command::ENABLED_OPTION, $leave_error_and_keep_old_value, 10, 2 );

		$exit_code = $this->run_enable();

		remove_filter( 'pre_update_option_' . Undo_Command::ENABLED_OPTION, $leave_error_and_keep_old_value, 10 );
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
			if ( 0 === strpos( $query, "DELETE FROM `{$options_table}`" ) && false !== strpos( $query, Undo_Command::ENABLED_OPTION ) ) {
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
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $this->missing_journal_tables( $journal ) );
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
		$this->assertSame( '', $this->logger->stderr );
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
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = %s WHERE option_name = %s", 'yes', Undo_Command::ENABLED_OPTION ) );
		wp_cache_flush();
		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$option_writes        = array();
		$record_option_writes = static function ( $query ) use ( &$option_writes ) {
			if ( false !== strpos( $query, Undo_Command::ENABLED_OPTION ) && 1 === preg_match( '/^\s*(INSERT|DELETE|UPDATE|REPLACE)\b/i', $query, $statement ) ) {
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
		$this->assertSame( '1', get_option( Undo_Command::ENABLED_OPTION ), 'The option cache still holds the old row.' );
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
				array( "ALTER TABLE {TABLE} ADD CONSTRAINT undo_test_operation_check CHECK (operation IN ('U', 'D', 'I'))" ),
				'it has a CHECK constraint undo_test_operation_check',
			),
			'trigger'          => array(
				'rows',
				array( 'CREATE TRIGGER undo_test_rows_trigger BEFORE INSERT ON {TABLE} FOR EACH ROW SET NEW.seq = NEW.seq' ),
				'it has a trigger undo_test_rows_trigger',
			),
			'foreign key to'   => array(
				'rows',
				array( 'CREATE TABLE {OTHER} (rows_id bigint unsigned NOT NULL, CONSTRAINT undo_test_child_fk FOREIGN KEY (rows_id) REFERENCES {TABLE} (id)) ENGINE=InnoDB' ),
				'it is referenced by the foreign key undo_test_child_fk of table {OTHER_NAME}',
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
		$other_name = $wpdb->base_prefix . 'undo_test_child';
		$journal->install();
		foreach ( $statements as $statement ) {
			$statement = str_replace( array( '{TABLE}', '{OTHER}' ), array( Statement::quote_identifier( $table_name ), Statement::quote_identifier( $other_name ) ), $statement );
			$this->assertNotFalse( $wpdb->query( $statement ), $wpdb->last_error );
		}

		$exit_code = $this->run_enable();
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
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $this->missing_journal_tables( $journal ) );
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

	// Odd prefixes, existing tables under a journal name, hand-set values, races and the storage engine.

	/**
	 * The journal definitions a fresh `install()` produces, with the table
	 * prefix replaced by a placeholder.
	 */
	private function fresh_definitions() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$definitions = array();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$definitions[] = str_replace( $table_name, '{TABLE}', $this->structure_of( $table_name ) );
			$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $table_name ) );
		}
		return $definitions;
	}

	private function use_prefix( $prefix ) {
		$probe = clone $this->original_wpdb;
		$this->assertNotInstanceOf( \WP_Error::class, $probe->set_prefix( $prefix ), 'wpdb rejected the prefix.' );

		// Only the journal tables move to the new prefix; the options table
		// stays where the test site has it. The Journal reads the global, as
		// in a real run.
		$clone              = clone $this->original_wpdb;
		$clone->base_prefix = $prefix;
		$GLOBALS['wpdb']    = $clone; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
		$journal            = new Journal_Schema( $clone );

		$this->created_tables[] = $journal->entries_table();
		$this->created_tables[] = $journal->rows_table();
		return $journal;
	}

	public function odd_prefixes() {
		return array(
			'upper case'                    => array( 'WP_Upper_' ),
			'mixed case without underscore' => array( 'MixedCase' ),
			'digits only'                   => array( '20261203_' ),
			'leading digit'                 => array( '9site_' ),
			'empty prefix'                  => array( '' ),
			'46 characters, the longest WordPress itself can use' => array( str_repeat( 'p', 45 ) . '_' ),
		);
	}

	/**
	 * @dataProvider odd_prefixes
	 */
	public function test_install_with_an_odd_prefix_creates_the_design_tables_and_is_idempotent( $prefix ) {
		$fresh   = $this->fresh_definitions();
		$journal = $this->use_prefix( $prefix );

		$journal->install();
		$this->assertSame( '', $journal->install_error() );
		$this->assertSame( array(), $this->missing_journal_tables( $journal ) );

		$definitions = array();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$definitions[] = str_replace( $table_name, '{TABLE}', $this->structure_of( $table_name ) );
		}
		$this->assertSame( $fresh, $definitions );

		$this->assertSame( array(), $journal->install(), 'The second install created a table again.' );
		$this->assertSame( '', $journal->install_error() );
	}

	/**
	 * @dataProvider odd_prefixes
	 */
	public function test_enable_with_an_odd_prefix_turns_recording_on_and_a_second_run_reports_already_on( $prefix ) {
		$this->use_prefix( $prefix );

		$this->assertSame( 0, $this->run_enable() );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( '', $this->logger->stderr );

		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$this->assertSame( 0, $this->run_enable() );
		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertSame( '', $this->logger->stderr );
	}

	/*
	 * A table called wp_undo_entries that wp undo did not create holds data.
	 * Regression: an existing table with the journal's name is never altered, so
	 * enable never changes its data, also not when a column is wider than the
	 * design's.
	 */
	public function test_enable_never_truncates_data_in_an_existing_table_with_the_journal_name() {
		global $wpdb;

		$entries_table = ( new Journal( $wpdb ) )->entries_table();
		$wpdb->query(
			'CREATE TABLE ' . Statement::quote_identifier( $entries_table ) . ' (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				command text NOT NULL,
				started_at datetime NOT NULL,
				status varchar(255) NOT NULL,
				PRIMARY KEY (id)
			)'
		);
		$long_status = 'waiting-for-approval-by-the-site-owner';
		$wpdb->insert(
			$entries_table,
			array(
				'command'    => 'something else',
				'started_at' => '2026-01-01 00:00:00',
				'status'     => $long_status,
			)
		);

		$suppress = $wpdb->suppress_errors( true );
		$this->run_enable();
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( $long_status, $wpdb->get_var( 'SELECT status FROM ' . Statement::quote_identifier( $entries_table ) ) );
	}

	/*
	 * Regression: an existing entries table whose `id` is not AUTO_INCREMENT
	 * is refused. Recording is never on unless both tables have the structure of
	 * the design.
	 */
	public function test_enable_does_not_turn_recording_on_with_an_entries_table_that_differs_from_the_design() {
		global $wpdb;

		$fresh         = $this->fresh_definitions();
		$journal       = new Journal( $wpdb );
		$entries_table = $journal->entries_table();
		$wpdb->query(
			'CREATE TABLE ' . Statement::quote_identifier( $entries_table ) . ' (
				id bigint unsigned NOT NULL,
				command text NULL,
				PRIMARY KEY (id)
			)'
		);

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );

		if ( 0 === $exit_code && '1' === get_option( Undo_Command::ENABLED_OPTION ) ) {
			$this->assertSame(
				$fresh[0],
				str_replace( $entries_table, '{TABLE}', $this->structure_of( $entries_table ) ),
				'Recording is on, but the entries table does not have the structure of the design.'
			);
		} else {
			$this->assertNull( $this->stored_option_row() );
		}
	}

	/*
	 * Regression: an existing rows table with another primary key is refused,
	 * and the option is not stored.
	 */
	public function test_enable_does_not_turn_recording_on_when_the_existing_tables_cannot_be_brought_in_line() {
		global $wpdb;

		$rows_table = ( new Journal( $wpdb ) )->rows_table();
		$wpdb->query(
			'CREATE TABLE ' . Statement::quote_identifier( $rows_table ) . ' (
				entry_id bigint unsigned NOT NULL,
				seq int unsigned NOT NULL,
				PRIMARY KEY (entry_id, seq)
			)'
		);

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 1, $exit_code, 'stdout: ' . $this->logger->stdout . ' stderr: ' . $this->logger->stderr );
		$this->assertNull( $this->stored_option_row() );
	}

	/*
	 * The journal shares a transaction with the data (design.md "The
	 * journal"), so its tables are InnoDB even when the server's default engine
	 * is MyISAM.
	 */
	public function test_install_creates_innodb_tables_when_the_default_engine_is_myisam() {
		global $wpdb;

		$wpdb->query( 'SET SESSION default_storage_engine = MyISAM' );
		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$wpdb->query( 'SET SESSION default_storage_engine = InnoDB' );

		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$this->assertSame(
				'InnoDB',
				$wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table_name ) ),
				$table_name
			);
		}
	}

	/*
	 * `wp option update undo_command_enabled 1` (the case named in design.md)
	 * stores the value with autoload on. enable says "already on" and turns
	 * autoload off: the option is never autoloaded.
	 */
	public function test_enable_turns_autoload_off_for_a_hand_set_value_of_1() {
		add_option( Undo_Command::ENABLED_OPTION, '1', '', true );

		$this->assertSame( 0, $this->run_enable() );

		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertContains( $this->stored_option_row()['autoload'], array( 'no', 'off' ) );
	}

	/**
	 * @dataProvider hand_set_values_that_mean_off
	 */
	public function test_enable_replaces_any_hand_set_value_other_than_1( $stored_value ) {
		global $wpdb;

		// Raw insert, so that the value is stored exactly as given.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Undo_Command::ENABLED_OPTION,
				'option_value' => $stored_value,
				'autoload'     => 'yes',
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( Undo_Command::ENABLED_OPTION, 'options' );

		$this->assertSame( 0, $this->run_enable(), $this->logger->stderr );

		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( '1', $this->stored_option_row()['option_value'] );
	}

	public function hand_set_values_that_mean_off() {
		return array(
			'serialized true'  => array( 'b:1;' ),
			'serialized false' => array( 'b:0;' ),
			'serialized int 1' => array( 'i:1;' ),
			'empty string'     => array( '' ),
			'1 with a newline' => array( "1\n" ),
			'yes'              => array( 'yes' ),
		);
	}

	/*
	 * Another process turns recording off while this one waits at the
	 * confirmation prompt. disable reports the outcome the user asked for and
	 * never claims "Recording is still on".
	 */
	public function test_disable_racing_another_disable_does_not_claim_recording_is_still_on() {
		global $wpdb;

		$this->assertSame( 0, $this->run_enable() );
		// The test case runs inside a transaction; without this commit the
		// other connection waits for the row lock of the option.
		$wpdb->query( 'COMMIT' );
		$this->logger->stdout = '';
		$this->logger->stderr = '';

		$other_process = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$options_table = $wpdb->options;
		$delete_first  = static function ( $query ) use ( &$delete_first, $other_process, $options_table ) {
			if ( false !== strpos( $query, 'SELECT autoload FROM ' . $options_table ) && false !== strpos( $query, Undo_Command::ENABLED_OPTION ) ) {
				remove_filter( 'query', $delete_first );
				$other_process->query( 'SET SESSION innodb_lock_wait_timeout = 5' );
				$other_process->query( "DELETE FROM {$options_table} WHERE option_name = '" . Undo_Command::ENABLED_OPTION . "'" );
			}
			return $query;
		};
		add_filter( 'query', $delete_first );

		$exit_code = $this->run_disable( array( 'yes' => true ) );
		remove_filter( 'query', $delete_first );
		$other_process->close();

		$this->assertNull( $this->stored_option_row() );
		$this->assertStringNotContainsString( 'Recording is still on', $this->logger->stderr );
		$this->assertSame( 0, $exit_code );
	}

	/*
	 * Existing journal tables: whatever changes how journal writes behave is
	 * refused.
	 */

	private function install_design_tables() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$this->assertSame( '', $journal->install_error() );
		$this->assertSame( array(), $this->missing_journal_tables( $journal ) );
		return $journal;
	}

	private function quoted( $table_name ) {
		return Statement::quote_identifier( $table_name );
	}

	private function assert_enable_refuses_and_stores_nothing( $message ) {
		global $wpdb;

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 1, $exit_code, $message . ' stdout: ' . $this->logger->stdout . ' stderr: ' . $this->logger->stderr );
		$this->assertNull( $this->stored_option_row() );
	}

	/*
	 * A host converts every table of a site that started on utf8 (utf8mb3) or
	 * latin1 to utf8mb4 with ALTER TABLE ... CONVERT TO CHARACTER SET. The
	 * conversion leaves binary columns alone, and every text column of the
	 * journal is binary, so a journal converted this way is still accepted
	 * (design.md "The journal").
	 */
	public function converted_character_sets() {
		return array(
			'utf8mb3 to utf8mb4' => array( 'utf8mb3' ),
			'latin1 to utf8mb4'  => array( 'latin1' ),
		);
	}

	/**
	 * @dataProvider converted_character_sets
	 */
	public function test_enable_accepts_journal_tables_converted_to_utf8mb4( $original_charset ) {
		global $wpdb;

		$journal = $this->install_design_tables();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$wpdb->query( 'ALTER TABLE ' . $this->quoted( $table_name ) . ' CONVERT TO CHARACTER SET ' . $original_charset );
		}
		$check = new Journal_Schema( $wpdb );
		$check->install();
		$this->assertSame( array(), $check->mismatch(), 'The journal on ' . $original_charset . ' was already refused.' );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$wpdb->query( 'ALTER TABLE ' . $this->quoted( $table_name ) . ' CONVERT TO CHARACTER SET utf8mb4' );
		}

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 0, $exit_code, $this->logger->stderr );
		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
	}

	/*
	 * A foreign key on entry_id reuses the entry_seq index, so no extra key
	 * shows up in information_schema.STATISTICS. A foreign key to a table that
	 * has nothing to do with the journal is still refused.
	 */
	public function test_enable_refuses_a_foreign_key() {
		global $wpdb;

		$journal                = $this->install_design_tables();
		$other_table            = $wpdb->base_prefix . 'undo_test_unrelated';
		$this->created_tables[] = $other_table;
		$wpdb->query( 'CREATE TABLE ' . $this->quoted( $other_table ) . ' (id bigint unsigned NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB' );
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->rows_table() ) . ' ADD CONSTRAINT undo_test_unrelated_fk FOREIGN KEY (entry_id) REFERENCES ' . $this->quoted( $other_table ) . ' (id)' );
		$this->assertSame( 'undo_test_unrelated_fk', $wpdb->get_var( $wpdb->prepare( 'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s', $journal->rows_table() ) ) );

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		// The foreign key must go before tear_down() drops the other table.
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->rows_table() ) . ' DROP FOREIGN KEY undo_test_unrelated_fk' );

		$this->assertSame( 1, $exit_code, 'Recording turned on with a foreign key to an unrelated table. stdout: ' . $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
	}

	/*
	 * MySQL reports the string default 'NULL' as the bare text NULL in
	 * COLUMN_DEFAULT, MariaDB quotes it. On both servers it is a default and is
	 * refused.
	 */
	public function test_enable_refuses_a_string_default_of_null() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . " MODIFY status varbinary(20) NOT NULL DEFAULT 'NULL'" );

		$this->assert_enable_refuses_and_stores_nothing( "Recording turned on although status has DEFAULT 'NULL'." );
	}

	/*
	 * Widened and narrowed columns, attachments from other databases,
	 * server-specific column output, long prefixes and autoload.
	 */

	private function is_mariadb() {
		global $wpdb;

		return false !== stripos( (string) $wpdb->db_server_info(), 'MariaDB' );
	}

	/*
	 * A CHECK written on the column instead of the table. MariaDB names it
	 * after the column and may list it apart from table constraints.
	 */
	public function test_enable_refuses_a_column_level_check_constraint() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->rows_table() ) . " MODIFY operation char(1) NOT NULL CHECK (operation = 'X')" );
		$this->assertSame( '', (string) $wpdb->last_error );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with a column-level CHECK that rejects every journal row.' );
	}

	public function test_enable_refuses_an_invisible_column() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY partial_reasons blob NULL INVISIBLE' );
		$this->assertSame( '', (string) $wpdb->last_error );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with an invisible column.' );
	}

	/*
	 * A table in another database holds a foreign key to the journal. Pruning
	 * would then fail or cascade into that database.
	 */
	public function test_enable_refuses_a_foreign_key_from_another_database_to_the_journal() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$scratch = 'qa004_fk_scratch';
		$entries = DB_NAME . '.' . $journal->entries_table();
		$wpdb->query( 'DROP DATABASE IF EXISTS ' . $this->quoted( $scratch ) );
		$wpdb->query( 'CREATE DATABASE ' . $this->quoted( $scratch ) );
		$wpdb->query( 'CREATE TABLE ' . $this->quoted( $scratch ) . '.points_at_journal (entry_id bigint unsigned NOT NULL, KEY (entry_id), CONSTRAINT undo_test_cross_db_fk FOREIGN KEY (entry_id) REFERENCES ' . $this->quoted( DB_NAME ) . '.' . $this->quoted( $journal->entries_table() ) . ' (id)) ENGINE=InnoDB' );
		$created = '' === (string) $wpdb->last_error;

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		$wpdb->query( 'DROP DATABASE IF EXISTS ' . $this->quoted( $scratch ) );

		$this->assertTrue( $created, 'Could not create the cross-database foreign key to ' . $entries );
		$this->assertSame( 1, $exit_code, 'Recording turned on with a foreign key from another database. stdout: ' . $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
	}

	/*
	 * MariaDB system versioning keeps every deleted or changed journal row in
	 * hidden history, so pruning would no longer remove before-images.
	 */
	public function test_enable_refuses_a_system_versioned_journal_table_on_mariadb() {
		global $wpdb;

		if ( ! $this->is_mariadb() ) {
			$this->markTestSkipped( 'System versioning exists only on MariaDB.' );
		}
		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' ADD SYSTEM VERSIONING' );
		$this->assertSame( '', (string) $wpdb->last_error );

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' DROP SYSTEM VERSIONING' );

		$this->assertSame( 1, $exit_code, 'Recording turned on with a system-versioned entries table. stdout: ' . $this->logger->stdout );
		$this->assertNull( $this->stored_option_row() );
	}

	/*
	 * No column may be wider or narrower than the design. The text of the
	 * entries table is binary, so `wp search-replace` skips it; the same
	 * columns as text or varchar are refused.
	 */
	public function test_enable_still_refuses_a_widened_varbinary_column() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY status varbinary(255) NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with status varbinary(255).' );
	}

	public function test_enable_still_refuses_a_blob_column_narrowed_to_tinyblob() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY command tinyblob NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with command tinyblob.' );
	}

	public function test_enable_still_refuses_a_blob_column_widened_to_mediumblob() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY command mediumblob NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with command mediumblob.' );
	}

	public function test_enable_refuses_text_columns_that_search_replace_would_rewrite() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY command text NOT NULL, MODIFY status varchar(20) NOT NULL' );
		$this->assertSame( '', (string) $wpdb->last_error );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with command text and status varchar(20).' );
	}

	/*
	 * A datetime that defaults to the current time is refused on both
	 * servers.
	 */
	public function test_enable_refuses_a_current_timestamp_default() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on although started_at defaults to the current time.' );
	}

	public function test_enable_refuses_a_quoted_string_default_that_looks_like_mariadb_quoting() {
		global $wpdb;

		// MariaDB reports this default quoted, as six quotes. MySQL 8 reports a
		// varchar default as the text '' (two quotes), which a parser that
		// strips quotes on MySQL too would read as the empty string, and a
		// binary default other than the empty one in hex (0x2727).
		$journal = $this->install_design_tables();
		// Six quote characters: a string literal that holds two quotes.
		$two_quotes_literal = str_repeat( "'", 6 );
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY system_user varbinary(64) NOT NULL DEFAULT ' . $two_quotes_literal );
		$this->assertSame( '', (string) $wpdb->last_error );
		$this->assertContains(
			$wpdb->get_var( $wpdb->prepare( 'SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $journal->entries_table(), 'system_user' ) ),
			array( str_repeat( "'", 2 ), str_repeat( "'", 6 ), '0x' . bin2hex( str_repeat( "'", 2 ) ) )
		);

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on although system_user defaults to two quote characters.' );
	}

	/*
	 * Long prefixes: 52 characters makes undo_entries exactly 64 and must
	 * work; 53 makes it 65 and must be refused with nothing created.
	 */
	public function test_enable_works_with_a_prefix_that_makes_the_entries_table_exactly_64_characters() {
		$journal = $this->use_prefix( str_repeat( 'q', 51 ) . '_' );
		$this->assertSame( 64, strlen( $journal->entries_table() ) );

		$this->assertSame( 0, $this->run_enable(), $this->logger->stderr );
		$this->assertSame( array(), $this->missing_journal_tables( $journal ) );
	}

	public function test_enable_refuses_a_prefix_one_character_too_long_and_creates_nothing() {
		global $wpdb;

		$journal = $this->use_prefix( str_repeat( 'q', 52 ) . '_' );
		$this->assertSame( 65, strlen( $journal->entries_table() ) );

		$exit_code = $this->run_enable();

		$this->assertSame( 1, $exit_code );
		$this->assertNull( $this->stored_option_row() );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( str_repeat( 'q', 52 ) ) . '%' ) ) );
		$this->assertStringContainsString( $journal->entries_table(), $this->logger->stderr );
	}

	/*
	 * Autoload: the hand-set value stays readable through every cache after
	 * the UPDATE, and disable in the same process still finds it.
	 */
	public function test_enable_turns_autoload_off_and_the_same_process_still_reads_recording_as_on() {
		add_option( Undo_Command::ENABLED_OPTION, '1', '', true );
		wp_load_alloptions();

		$this->assertSame( 0, $this->run_enable() );
		$this->assertContains( $this->stored_option_row()['autoload'], array( 'no', 'off' ) );
		$this->assertArrayNotHasKey( Undo_Command::ENABLED_OPTION, wp_load_alloptions() );
		$this->assertSame( '1', get_option( Undo_Command::ENABLED_OPTION ) );

		$this->logger->stdout = '';
		$this->assertSame( 0, $this->run_disable( array( 'yes' => true ) ) );
		$this->assertSame(
			'Success: Recording is off for this site. The journal was kept.
',
			$this->logger->stdout
		);
		$this->assertNull( $this->stored_option_row() );
	}

	/**
	 * @dataProvider autoload_values_that_mean_on
	 */
	public function test_enable_turns_off_every_autoload_value_that_loads_the_option( $autoload ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', %s)", Undo_Command::ENABLED_OPTION, $autoload ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( Undo_Command::ENABLED_OPTION, 'options' );

		$this->assertSame( 0, $this->run_enable(), $this->logger->stderr );
		// The value add_option() writes: `off` from WordPress 6.6, `no` before.
		$this->assertSame( function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no', $this->stored_option_row()['autoload'] );
		$this->assertSame( '', $this->logger->stderr );
	}

	public function autoload_values_that_mean_on() {
		return array(
			'yes'     => array( 'yes' ),
			'on'      => array( 'on' ),
			'auto'    => array( 'auto' ),
			'auto-on' => array( 'auto-on' ),
		);
	}
}
