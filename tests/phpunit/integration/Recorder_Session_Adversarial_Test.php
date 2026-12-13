<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Command;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Statement;
use WP_UnitTestCase;

/**
 * Adversarial tests for the recorder's session check, its exclusions and its
 * transaction tracking, against the real wpdb on MySQL and MariaDB.
 *
 * Like Recorder_Test, set_up() commits the test case's transaction and turns
 * autocommit on, and tear_down() removes what a test wrote.
 */
final class Recorder_Session_Adversarial_Test extends WP_UnitTestCase {

	const TEST_OPTION    = 'undo_recorder_test_value';
	const RENAMED_OPTION = 'undo_recorder_test_renamed';
	const TRANSIENT      = '_transient_undo_recorder_test';

	private $output = array();

	private $recorders = array();

	private $session_before;

	public function set_up() {
		parent::set_up();
		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$this->session_before = $wpdb->get_row( 'SELECT @@SESSION.sql_mode AS sql_mode', ARRAY_A );
		( new Journal_Schema( $wpdb ) )->install();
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

		$wpdb->query( 'UNLOCK TABLES' );
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $this->session_before['sql_mode'] ) );
		$wpdb->set_charset( $wpdb->dbh );
		$wpdb->query( 'DROP PROCEDURE IF EXISTS undo_test_open_transaction' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s, %s)", self::TEST_OPTION, self::RENAMED_OPTION, Command::ENABLED_OPTION, self::TRANSIENT ) );
		wp_cache_flush();

		$journal = new Journal( $wpdb );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
		}
		parent::tear_down();
	}

	private function started_recorder( $command_line = 'eval ***' ) {
		global $wpdb;

		$recorder = new Recorder(
			$wpdb,
			new Journal( $wpdb ),
			function ( $kind, $message ) {
				$this->output[] = array( $kind, $message );
			}
		);
		$recorder->begin( $command_line );
		$recorder->attach();
		$this->recorders[] = $recorder;

		return $recorder;
	}

	private function warnings() {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( 'warning' === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	private function write_transient( $value = 'x' ) {
		global $wpdb;

		return $wpdb->query( $wpdb->prepare( "INSERT INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", self::TRANSIENT, $value ) );
	}

	private function test_option_value() {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::TEST_OPTION ) );
	}

	private function entries() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		return $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . ' ORDER BY id', ARRAY_A );
	}

	private function committed_entry_column( $column ) {
		global $wpdb;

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
		$result     = $connection->query( 'SELECT ' . $column . ' FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . ' ORDER BY id' );
		$this->assertNotFalse( $result, $connection->error );
		$row = $result->fetch_row();
		$connection->close();
		return null === $row ? null : $row[0];
	}

	/**
	 * Under NO_BACKSLASH_ESCAPES the server ends the first literal at `test\'`,
	 * updates the test option and ignores the rest as a comment. The
	 * classifier, which assumes backslash escapes, sees one long literal and a
	 * WHERE on a transient, so it would exclude the statement.
	 */
	private function update_test_option_disguised_as_a_transient_write() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is the attack; it has no values from outside.
		return $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'test\\' WHERE option_name = \"" . self::TEST_OPTION . "\" -- ' WHERE option_name = '" . self::TRANSIENT . "'" );
	}

	// Session changes that do not pass the query filter or are not of class `other`.

	public function test_wpdb_set_sql_mode_after_the_first_write_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();

		// The first write is excluded and runs the lazy session check in the default mode.
		$this->write_transient();
		// A public wpdb method; it sends SET SESSION sql_mode with mysqli_query(), past the filter.
		$wpdb->set_sql_mode( array( 'NO_BACKSLASH_ESCAPES' ) );
		$this->update_test_option_disguised_as_a_transient_write();
		$recorder->close();

		$this->assertSame( 'test\\', $this->test_option_value(), 'The server ran the statement under NO_BACKSLASH_ESCAPES and changed a non-excluded option.' );
		$this->assertContains( Recorder::REASON_SQL_MODE, $recorder->reasons(), 'A write under NO_BACKSLASH_ESCAPES must make the entry partial with sql_mode.' );
		$this->assertCount( 1, $this->entries(), 'The command changed an option that is not excluded, so it must have an entry.' );
	}

	public function test_wpdb_set_charset_after_the_first_write_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$this->write_transient();
		// mysqli_set_charset() and SET NAMES through mysqli_query(), past the filter.
		$wpdb->set_charset( $wpdb->dbh, 'gbk' );
		$this->write_transient( 'y' );
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_CHARSET ), $recorder->reasons(), 'A write after the connection switched to gbk must make the entry partial with charset.' );
		$this->assertSame( 1, $recorder->excluded_count(), 'Only the write before the switch can be excluded.' );
	}

	public function test_sql_mode_set_together_with_autocommit_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();

		// Classified as transaction control, not `other`, because it names autocommit.
		$wpdb->query( "SET autocommit = 1, sql_mode = 'NO_BACKSLASH_ESCAPES'" );
		$this->update_test_option_disguised_as_a_transient_write();
		$recorder->close();

		$this->assertSame( 'test\\', $this->test_option_value() );
		$this->assertContains( Recorder::REASON_SQL_MODE, $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count(), 'Nothing may be excluded by statement text under NO_BACKSLASH_ESCAPES.' );
	}

	public function test_set_names_together_with_autocommit_is_seen_before_the_next_exclusion() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET NAMES gbk, autocommit = 1' );
		$this->write_transient();
		$recorder->close();

		$this->assertContains( Recorder::REASON_CHARSET, $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count() );
	}

	/**
	 * @dataProvider provide_mariadb_combination_modes
	 */
	public function test_mariadb_combination_modes_make_writes_partial( $mode ) {
		global $wpdb;
		if ( false === stripos( (string) $wpdb->db_server_info(), 'MariaDB' ) ) {
			$this->markTestSkipped( 'These combination modes include ANSI_QUOTES on MariaDB only.' );
		}
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );

		$recorder = $this->started_recorder();
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $recorder->reasons() );
		$this->assertSame( 0, $recorder->excluded_count() );
	}

	public static function provide_mariadb_combination_modes() {
		return array(
			'MSSQL'      => array( 'MSSQL' ),
			'DB2'        => array( 'DB2' ),
			'POSTGRESQL' => array( 'POSTGRESQL' ),
			'MAXDB'      => array( 'MAXDB' ),
			'ANSI'       => array( 'ANSI' ),
		);
	}

	public function test_set_names_binary_makes_writes_partial() {
		global $wpdb;
		$wpdb->query( 'SET NAMES binary' );

		$recorder = $this->started_recorder();
		$this->write_transient();
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_CHARSET ), $recorder->reasons() );
	}

	// Exclusions.

	public function test_an_upsert_whose_odku_renames_a_transient_to_another_option_is_not_excluded() {
		global $wpdb;
		$this->write_transient( 'old' );
		$recorder = $this->started_recorder();

		// The row exists, so the ON DUPLICATE KEY UPDATE runs and turns the transient into a normal option.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_name = %s", self::TRANSIENT, 'new', self::RENAMED_OPTION ) );
		$recorder->close();

		$this->assertSame( 'old', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RENAMED_OPTION ) ), 'The command created an option that is not a transient.' );
		$this->assertSame( 0, $recorder->excluded_count() );
		$this->assertCount( 1, $this->entries(), 'A write that creates a normal option must not be excluded silently.' );
	}

	// Transactions the recorder cannot see by class.

	public function test_a_stored_procedure_that_opens_a_transaction_does_not_leave_the_entry_uncommitted() {
		global $wpdb;
		$wpdb->query( 'DROP PROCEDURE IF EXISTS undo_test_open_transaction' );
		$this->assertNotFalse( $wpdb->query( 'CREATE PROCEDURE undo_test_open_transaction() BEGIN START TRANSACTION; END' ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$wpdb->query( 'CALL undo_test_open_transaction()' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'inside', self::TEST_OPTION ) );
		// The command ends with its transaction open; the connection would roll it back.
		$recorder->close();

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ), 'The closing write ran inside the transaction the procedure opened and is lost when the connection closes.' );
		$this->assertSame( '["unsupported_statement","limit"]', $this->committed_entry_column( 'partial_reasons' ) );
	}

	public function test_a_prepared_set_autocommit_zero_does_not_leave_the_entry_uncommitted() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( "PREPARE undo_test_statement FROM 'SET autocommit = 0'" );
		$wpdb->query( 'EXECUTE undo_test_statement' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'inside', self::TEST_OPTION ) );
		$recorder->close();
		$wpdb->query( 'DEALLOCATE PREPARE undo_test_statement' );

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ), 'EXECUTE turned autocommit off without the recorder noticing; the closing write is never committed.' );
	}

	public function test_mariadb_execute_immediate_set_autocommit_zero_does_not_leave_the_entry_uncommitted() {
		global $wpdb;
		if ( false === stripos( (string) $wpdb->db_server_info(), 'MariaDB' ) ) {
			$this->markTestSkipped( 'EXECUTE IMMEDIATE exists on MariaDB only.' );
		}
		$recorder = $this->started_recorder();

		$wpdb->query( "EXECUTE IMMEDIATE 'SET autocommit = 0'" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'inside', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ) );
	}

	public function test_set_autocommit_zero_then_commit_then_more_writes_leaves_a_committed_closed_entry() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", 'first', self::TEST_OPTION ) );
		$wpdb->query( 'COMMIT' );
		// Autocommit is still off: this write and the journal writes after it are in a new implicit transaction.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'second', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ), 'The closing write is not committed and is rolled back when the connection closes.' );
		$this->assertSame( '["transaction","limit"]', $this->committed_entry_column( 'partial_reasons' ) );
	}

	public function test_lock_tables_left_held_at_the_end_does_not_lose_the_entry_silently() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( "LOCK TABLES {$wpdb->options} WRITE" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'locked', self::TEST_OPTION ) );
		$recorder->close();
		$wpdb->query( 'UNLOCK TABLES' );

		$closed = 'partial' === $this->committed_entry_column( 'status' );
		$this->assertTrue( $closed || array() !== $this->warnings(), 'An entry that cannot be closed must at least print a warning.' );
	}

	// The entry row.

	public function test_a_command_line_with_bytes_that_are_not_utf8_is_still_recorded() {
		global $wpdb;
		// A value typed in a latin1 terminal: "été" as bytes E9 74 E9.
		$recorder = $this->started_recorder( "option update undo_recorder_test_value '\xE9t\xE9'" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", 'after', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( array(), $this->warnings(), 'The command line is the package\'s own data; its encoding must not stop recording.' );
		$this->assertCount( 1, $this->entries() );
	}

	public function test_a_command_line_longer_than_the_text_column_is_still_recorded() {
		global $wpdb;
		$recorder = $this->started_recorder( 'option update undo_recorder_test_value ' . str_repeat( 'a', 70000 ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", 'after', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( array(), $this->warnings() );
		$this->assertCount( 1, $this->entries() );
		$this->assertSame( 'ready', $this->entries()[0]['status'] );
	}

	// session results the package's own queries replace.

	public function test_found_rows_read_by_the_first_write_is_not_replaced_by_the_package_queries() {
		global $wpdb;
		$option_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" );
		$recorder     = $this->started_recorder();

		$wpdb->get_results( "SELECT SQL_CALC_FOUND_ROWS option_id FROM {$wpdb->options} LIMIT 1" );
		// The first write runs the lazy session and table checks before it is sent.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = FOUND_ROWS() WHERE option_name = %s", self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( (string) $option_count, $this->test_option_value(), 'FOUND_ROWS() must still describe the command\'s own SELECT.' );
	}

	public function test_row_count_read_after_an_excluded_write_is_not_replaced_by_the_entry_insert() {
		global $wpdb;
		$this->write_transient();
		$recorder = $this->started_recorder();

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::TRANSIENT ) );
		// The first statement with a reason: the entry INSERT runs just before it.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = ROW_COUNT() WHERE option_name = %s", self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( '1', $this->test_option_value(), 'ROW_COUNT() must still describe the command\'s own DELETE.' );
	}

	// a filter added after the recorder at the same priority.

	public function test_a_later_filter_that_appends_a_comment_does_not_count_an_excluded_write_twice() {
		global $wpdb;
		$recorder = $this->started_recorder();
		$tagger   = static function ( $query ) {
			return $query . ' /* request tag */';
		};
		add_filter( 'query', $tagger, PHP_INT_MAX );

		$this->write_transient();
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();
		remove_filter( 'query', $tagger, PHP_INT_MAX );

		$this->assertSame( 1, $recorder->excluded_count(), 'One excluded statement ran; observing it again after it ran also means a second before-image in goal 007.' );
	}

	// the narrowed rule for statements of class `other` that start with SET.

	public function test_mariadb_set_statement_for_call_that_opens_a_transaction_does_not_leave_the_entry_uncommitted() {
		global $wpdb;
		if ( false === stripos( (string) $wpdb->db_server_info(), 'MariaDB' ) ) {
			$this->markTestSkipped( 'SET STATEMENT ... FOR exists on MariaDB only.' );
		}
		$wpdb->query( 'DROP PROCEDURE IF EXISTS undo_test_open_transaction' );
		$this->assertNotFalse( $wpdb->query( 'CREATE PROCEDURE undo_test_open_transaction() BEGIN START TRANSACTION; END' ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		// Starts with SET, so it no longer counts as opening a transaction; the CALL inside opens one.
		$wpdb->query( "SET STATEMENT sql_mode = '' FOR CALL undo_test_open_transaction()" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'inside', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ), 'The closing write ran inside the transaction the CALL opened and is lost when the connection closes.' );
	}

	public function test_mariadb_set_statement_for_execute_immediate_set_autocommit_zero_does_not_leave_the_entry_uncommitted() {
		global $wpdb;
		if ( false === stripos( (string) $wpdb->db_server_info(), 'MariaDB' ) ) {
			$this->markTestSkipped( 'SET STATEMENT ... FOR exists on MariaDB only.' );
		}
		$recorder = $this->started_recorder();

		$wpdb->query( "SET STATEMENT sql_mode = '' FOR EXECUTE IMMEDIATE 'SET autocommit = 0'" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'inside', self::TEST_OPTION ) );
		$recorder->close();

		$this->assertSame( 'partial', $this->committed_entry_column( 'status' ) );
	}

	// a later filter that changes only the values of an insert.

	public function test_a_later_filter_that_changes_the_option_name_value_of_an_upsert_is_noticed() {
		global $wpdb;
		$recorder = $this->started_recorder();
		$renamer  = static function ( $query ) {
			return str_replace( "'" . self::TRANSIENT . "'", "'" . self::TEST_OPTION . "'", $query );
		};
		add_filter( 'query', $renamer, PHP_INT_MAX );

		// The recorder sees a transient write; the server overwrites a normal option.
		$this->write_transient( 'overwritten' );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();
		remove_filter( 'query', $renamer, PHP_INT_MAX );

		$this->assertSame( 'overwritten', $this->test_option_value() );
		$this->assertSame( 0, $recorder->excluded_count(), 'The statement that ran is not the transient write the recorder excluded.' );
		$this->assertCount( 1, $this->entries() );
	}
}
