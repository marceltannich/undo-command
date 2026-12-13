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
 * Adversarial cases for `wp undo enable` and `wp undo disable`: odd table
 * prefixes, journal tables that already exist with another structure, hand-set
 * option values, races with a second process and the storage engine. Tables
 * are real and removed in tear_down(), as in Journal_Schema_Test.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifiers quoted by the helper or fixed test names.
 */
final class Enable_Adversarial_Test extends WP_UnitTestCase {

	private $logger;

	private $original_wpdb;

	private $created_tables = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
	}

	public function set_up() {
		global $wpdb;

		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_wpdb = $wpdb;
		$this->logger        = new Execution();
		WP_CLI::set_logger( $this->logger );
		$this->set_capture_exit( true );
	}

	public function tear_down() {
		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the connection a test swapped.
		global $wpdb;

		$wpdb->query( 'SET SESSION default_storage_engine = InnoDB' );
		$this->set_capture_exit( false );
		WP_CLI::set_logger( null );

		delete_option( Command::ENABLED_OPTION );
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

	private function run_disable( $assoc_args ) {
		try {
			( new Command() )->disable( array(), $assoc_args );
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		}
		return 0;
	}

	private function option_row() {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Command::ENABLED_OPTION ),
			ARRAY_A
		);
	}

	private function show_create_table( $table_name ) {
		global $wpdb;

		$definition = $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $table_name ), ARRAY_N )[1];
		// AUTO_INCREMENT=n changes with the rows, not with the structure.
		return preg_replace( '/ AUTO_INCREMENT=\d+/', '', $definition );
	}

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
			$definitions[] = str_replace( $table_name, '{TABLE}', $this->show_create_table( $table_name ) );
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
		$this->assertSame( array(), $journal->missing_tables() );

		$definitions = array();
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			$definitions[] = str_replace( $table_name, '{TABLE}', $this->show_create_table( $table_name ) );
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
		$this->assertSame( "Warning: This version cannot undo anything yet.\n", $this->logger->stderr );

		$this->logger->stdout = '';
		$this->logger->stderr = '';
		$this->assertSame( 0, $this->run_enable() );
		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertSame( "Warning: This version cannot undo anything yet.\n", $this->logger->stderr );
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

		if ( 0 === $exit_code && '1' === get_option( Command::ENABLED_OPTION ) ) {
			$this->assertSame(
				$fresh[0],
				str_replace( $entries_table, '{TABLE}', $this->show_create_table( $entries_table ) ),
				'Recording is on, but the entries table does not have the structure of the design.'
			);
		} else {
			$this->assertNull( $this->option_row() );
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
		$this->assertNull( $this->option_row() );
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
		add_option( Command::ENABLED_OPTION, '1', '', true );

		$this->assertSame( 0, $this->run_enable() );

		$this->assertSame( "Success: Recording was already on for this site.\n", $this->logger->stdout );
		$this->assertContains( $this->option_row()['autoload'], array( 'no', 'off' ) );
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
				'option_name'  => Command::ENABLED_OPTION,
				'option_value' => $stored_value,
				'autoload'     => 'yes',
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( Command::ENABLED_OPTION, 'options' );

		$this->assertSame( 0, $this->run_enable(), $this->logger->stderr );

		$this->assertSame( "Success: Recording is on for this site.\n", $this->logger->stdout );
		$this->assertSame( '1', $this->option_row()['option_value'] );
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
	 * Another process creates the journal between this run's check and its
	 * CREATE TABLE (two `wp undo enable` runs at the same moment). The run that
	 * loses the race succeeds quietly.
	 */
	public function test_concurrent_enable_that_loses_the_create_race_does_not_warn() {
		global $wpdb;

		$entries_table = ( new Journal( $wpdb ) )->entries_table();
		$other_process = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$fresh         = $this->fresh_definitions();
		$raced         = false;
		$create_first  = static function ( $query ) use ( &$create_first, &$raced, $entries_table, $other_process, $fresh ) {
			// Any CREATE TABLE of the entries table: bare or quoted name, with
			// or without IF NOT EXISTS.
			if ( 1 === preg_match( '/^\s*CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?' . preg_quote( $entries_table, '/' ) . '`?[\s(]/i', $query ) ) {
				remove_filter( 'query', $create_first );
				$raced = true;
				// Two real processes run with autocommit; the test case does
				// not, and its open transaction would hold the metadata lock.
				$GLOBALS['wpdb']->query( 'COMMIT' );
				$other_process->query( 'SET SESSION lock_wait_timeout = 5' );
				$other_process->query( str_replace( '{TABLE}', $entries_table, $fresh[0] ) );
			}
			return $query;
		};
		add_filter( 'query', $create_first );

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $create_first );
		$other_process->close();

		$this->assertTrue( $raced, 'enable sent no CREATE TABLE for the entries table, so nothing raced.' );
		$this->assertSame( 0, $exit_code );
		$this->assertSame( '1', $this->option_row()['option_value'] );
		$this->assertSame( "Warning: This version cannot undo anything yet.\n", $this->logger->stderr );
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
			if ( false !== strpos( $query, 'SELECT autoload FROM ' . $options_table ) && false !== strpos( $query, Command::ENABLED_OPTION ) ) {
				remove_filter( 'query', $delete_first );
				$other_process->query( 'SET SESSION innodb_lock_wait_timeout = 5' );
				$other_process->query( "DELETE FROM {$options_table} WHERE option_name = '" . Command::ENABLED_OPTION . "'" );
			}
			return $query;
		};
		add_filter( 'query', $delete_first );

		$exit_code = $this->run_disable( array( 'yes' => true ) );
		remove_filter( 'query', $delete_first );
		$other_process->close();

		$this->assertNull( $this->option_row() );
		$this->assertStringNotContainsString( 'Recording is still on', $this->logger->stderr );
		$this->assertSame( 0, $exit_code );
	}

	/*
	 * Regression: a view with the journal's name is never accepted as a
	 * journal table.
	 */
	public function test_enable_does_not_accept_a_view_as_a_journal_table() {
		global $wpdb;

		$rows_table = ( new Journal( $wpdb ) )->rows_table();
		$wpdb->query( 'CREATE OR REPLACE VIEW ' . Statement::quote_identifier( $rows_table ) . ' AS SELECT 1 AS id' );

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		$table_type = $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $rows_table ) );
		$wpdb->query( 'DROP VIEW IF EXISTS ' . Statement::quote_identifier( $rows_table ) );

		if ( 0 === $exit_code ) {
			$this->assertSame( 'BASE TABLE', $table_type, 'Recording is on with a view as the rows table.' );
		} else {
			$this->assertNull( $this->option_row() );
		}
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
		$this->assertSame( array(), $journal->missing_tables() );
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
		$this->assertNull( $this->option_row() );
	}

	/*
	 * A host converts every table of a site that started on utf8 (utf8mb3) or
	 * latin1 to utf8mb4 with ALTER TABLE ... CONVERT TO CHARACTER SET. The
	 * server then widens TEXT to MEDIUMTEXT so that the column still holds as
	 * many characters. A journal converted this way is still accepted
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
	 * A generated column cannot be written by an INSERT. It replaces
	 * after_hash, which the design allows to be NULL, because MariaDB 10.6
	 * accepts no NOT NULL on a generated column: so the only difference is that
	 * the column is generated, on both servers, and the message must say so.
	 */
	public function test_enable_refuses_a_generated_column() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->rows_table() ) . ' DROP COLUMN after_hash, ADD COLUMN after_hash binary(20) GENERATED ALWAYS AS (NULL) VIRTUAL' );
		$this->assertStringContainsStringIgnoringCase( 'GENERATED', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $journal->rows_table(), 'after_hash' ) ) );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with a generated column after_hash.' );
		$this->assertStringContainsString( 'does not match the journal definition: column after_hash is generated.', $this->logger->stderr );
	}

	/*
	 * ON UPDATE CURRENT_TIMESTAMP would rewrite finished_at on every UPDATE of
	 * an entry (for example when it is marked undone), so the journal would no
	 * longer say when the command finished. Such a table is refused.
	 */
	public function test_enable_refuses_on_update_current_timestamp() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY finished_at datetime NULL ON UPDATE CURRENT_TIMESTAMP' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on although finished_at changes on every UPDATE.' );
	}

	/*
	 * A CHECK constraint that rejects every operation but X is refused,
	 * although information_schema.COLUMNS does not show it.
	 */
	public function test_enable_refuses_a_check_constraint() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->rows_table() ) . " ADD CONSTRAINT only_x CHECK (operation = 'X')" );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with a CHECK constraint that rejects every journal row.' );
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
		$this->assertNull( $this->option_row() );
	}

	/*
	 * A trigger that changes what the recorder writes is refused.
	 */
	public function test_enable_refuses_a_journal_table_with_a_trigger() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'CREATE TRIGGER undo_test_rewrite_status BEFORE INSERT ON ' . $this->quoted( $journal->entries_table() ) . " FOR EACH ROW SET NEW.status = 'undone'" );

		$suppress  = $wpdb->suppress_errors( true );
		$exit_code = $this->run_enable();
		$wpdb->suppress_errors( $suppress );
		$wpdb->query( 'DROP TRIGGER IF EXISTS undo_test_rewrite_status' );

		$this->assertSame( 1, $exit_code, 'Recording turned on with a trigger that rewrites every entry. stdout: ' . $this->logger->stdout );
		$this->assertNull( $this->option_row() );
	}

	/*
	 * MySQL reports the string default 'NULL' as the bare text NULL in
	 * COLUMN_DEFAULT, MariaDB quotes it. On both servers it is a default and is
	 * refused.
	 */
	public function test_enable_refuses_a_string_default_of_null() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . " MODIFY status varchar(20) NOT NULL DEFAULT 'NULL'" );

		$this->assert_enable_refuses_and_stores_nothing( "Recording turned on although status has DEFAULT 'NULL'." );
	}

	/*
	 * Text widening, attachments from other databases, server-specific
	 * column output, long prefixes and autoload.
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
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY partial_reasons text NULL INVISIBLE' );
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
		$this->assertNull( $this->option_row() );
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
		$this->assertNull( $this->option_row() );
	}

	/*
	 * Only text columns may be wider than the design (a character set
	 * conversion makes them so). A varchar column that was widened, a narrower
	 * text type and a blob are refused.
	 */
	public function test_enable_still_refuses_a_widened_varchar_column() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY status varchar(255) NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with status varchar(255).' );
	}

	public function test_enable_still_refuses_a_text_column_narrowed_to_tinytext() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY command tinytext NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with command tinytext.' );
	}

	public function test_enable_still_refuses_a_text_column_turned_into_a_blob() {
		global $wpdb;

		$journal = $this->install_design_tables();
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY command mediumblob NOT NULL' );

		$this->assert_enable_refuses_and_stores_nothing( 'Recording turned on with command mediumblob.' );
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

		// MySQL reports this default as the text '' (two quotes); a parser
		// that strips quotes on MySQL too would read it as the empty string.
		$journal = $this->install_design_tables();
		// Six quote characters: a string literal that holds two quotes.
		$two_quotes_literal = str_repeat( "'", 6 );
		$wpdb->query( 'ALTER TABLE ' . $this->quoted( $journal->entries_table() ) . ' MODIFY system_user varchar(64) NOT NULL DEFAULT ' . $two_quotes_literal );
		$this->assertSame( '', (string) $wpdb->last_error );
		$this->assertContains(
			$wpdb->get_var( $wpdb->prepare( 'SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $journal->entries_table(), 'system_user' ) ),
			array( str_repeat( "'", 2 ), str_repeat( "'", 6 ) )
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
		$this->assertSame( array(), $journal->missing_tables() );
	}

	public function test_enable_refuses_a_prefix_one_character_too_long_and_creates_nothing() {
		global $wpdb;

		$journal = $this->use_prefix( str_repeat( 'q', 52 ) . '_' );
		$this->assertSame( 65, strlen( $journal->entries_table() ) );

		$exit_code = $this->run_enable();

		$this->assertSame( 1, $exit_code );
		$this->assertNull( $this->option_row() );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( str_repeat( 'q', 52 ) ) . '%' ) ) );
		$this->assertStringContainsString( $journal->entries_table(), $this->logger->stderr );
	}

	/*
	 * Autoload: the hand-set value stays readable through every cache after
	 * the UPDATE, and disable in the same process still finds it.
	 */
	public function test_enable_turns_autoload_off_and_the_same_process_still_reads_recording_as_on() {
		add_option( Command::ENABLED_OPTION, '1', '', true );
		wp_load_alloptions();

		$this->assertSame( 0, $this->run_enable() );
		$this->assertContains( $this->option_row()['autoload'], array( 'no', 'off' ) );
		$this->assertArrayNotHasKey( Command::ENABLED_OPTION, wp_load_alloptions() );
		$this->assertSame( '1', get_option( Command::ENABLED_OPTION ) );

		$this->logger->stdout = '';
		$this->assertSame( 0, $this->run_disable( array( 'yes' => true ) ) );
		$this->assertSame(
			'Success: Recording is off for this site. The journal was kept.
',
			$this->logger->stdout
		);
		$this->assertNull( $this->option_row() );
	}

	/**
	 * @dataProvider autoload_values_that_mean_on
	 */
	public function test_enable_turns_off_every_autoload_value_that_loads_the_option( $autoload ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', %s)", Command::ENABLED_OPTION, $autoload ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( Command::ENABLED_OPTION, 'options' );

		$this->assertSame( 0, $this->run_enable(), $this->logger->stderr );
		// The value add_option() writes: `off` from WordPress 6.6, `no` before.
		$this->assertSame( function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no', $this->option_row()['autoload'] );
		$this->assertSame(
			'Warning: This version cannot undo anything yet.
',
			$this->logger->stderr
		);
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
