<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Command;
use Tannich\Undo_Command\Command_Line;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Statement;
use WP_UnitTestCase;

/**
 * Attacks on the recorder against the real wpdb: journal writes that end up
 * inside a transaction the recorder does not know about, entries that are
 * never written, and package queries that change what the command sees.
 *
 * As in Recorder_Test, set_up() commits the WordPress test case's
 * transaction and turns autocommit on, so that a second connection shows
 * what is really committed.
 */
final class Recorder_Adversarial_Test extends WP_UnitTestCase {

	const TEST_OPTION = 'undo_recorder_qa_value';

	private $output = array();

	private $recorders = array();

	private $session_before;

	private $added_filters = array();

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

		foreach ( $this->added_filters as $filter ) {
			remove_filter( 'query', $filter, PHP_INT_MAX );
		}
		$this->added_filters = array();
		foreach ( $this->recorders as $recorder ) {
			$recorder->close();
			remove_filter( 'query', array( $recorder, 'filter_query' ), PHP_INT_MAX );
		}
		$this->recorders = array();

		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $this->session_before['sql_mode'] ) );
		$wpdb->set_charset( $wpdb->dbh );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s)", self::TEST_OPTION, Command::ENABLED_OPTION, '_transient_undo_recorder_qa' ) );
		wp_cache_delete( Command::ENABLED_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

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

	private function output_of_kind( $kind ) {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( $kind === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	private function update_test_option( $value ) {
		global $wpdb;

		return $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $value, self::TEST_OPTION ) );
	}

	private function entries_table() {
		global $wpdb;

		return Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() );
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

	/**
	 * Rows of the entries table as a second connection sees them: only what is committed.
	 */
	private function committed_entries() {
		$connection = $this->second_connection();
		$result     = $connection->query( 'SELECT id, status, partial_reasons, finished_at, command FROM ' . $this->entries_table() . ' ORDER BY id' );
		$this->assertNotFalse( $result, $connection->error );
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$connection->close();
		return $rows;
	}

	private function committed_test_option() {
		global $wpdb;

		$connection = $this->second_connection();
		$row        = $connection->query( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '" . self::TEST_OPTION . "'" )->fetch_row();
		$connection->close();
		return null === $row ? null : $row[0];
	}

	// Journal writes inside a transaction the recorder believes closed.

	/**
	 * With autocommit off, COMMIT ends one transaction and the next statement
	 * starts another. The recorder clears its flag at the COMMIT, writes the
	 * waiting reasons into the new implicit transaction, and the command's
	 * ROLLBACK takes them away. The closing write then lands in yet another
	 * implicit transaction that nobody commits. The command's first update
	 * is committed, so the entry must be closed and committed too.
	 */
	public function test_autocommit_zero_commit_more_writes_then_rollback_keeps_the_entry_closed_and_committed() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET autocommit = 0' );
		$this->update_test_option( 'committed' );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'rolled back', self::TEST_OPTION ) );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		$this->assertSame( 'committed', $this->committed_test_option(), 'Precondition: the first update is committed.' );
		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'], 'The closing write must be committed, not left in an implicit transaction.' );
		$this->assertNotNull( $entries[0]['finished_at'] );
		$this->assertSame( '["transaction","unsupported_statement","limit"]', $entries[0]['partial_reasons'] );
	}

	/**
	 * The plain variant: autocommit off, a COMMIT, one more write, normal end.
	 * The closer sees no open transaction, sends no ROLLBACK or COMMIT, and its
	 * closing write is rolled back when the connection closes.
	 */
	public function test_autocommit_zero_commit_then_a_write_at_the_end_still_commits_the_closing_write() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'COMMIT' );
		$this->update_test_option( 'after commit' );
		$recorder->close();

		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'] );
		$this->assertSame( '["transaction","unsupported_statement"]', $entries[0]['partial_reasons'] );
	}

	/**
	 * A "Recorded as" line must not be printed for an entry whose closing
	 * write is not committed.
	 */
	public function test_no_recorded_as_line_claims_an_entry_whose_closing_write_was_not_committed() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'COMMIT' );
		$this->update_test_option( 'after commit' );
		$recorder->close();

		$entries = $this->committed_entries();
		if ( array() !== $this->output_of_kind( 'log' ) ) {
			$this->assertSame( Journal::STATUS_PARTIAL, isset( $entries[0] ) ? $entries[0]['status'] : null, 'Printed: ' . implode( ' | ', $this->output_of_kind( 'log' ) ) );
		} else {
			$this->assertNotSame( array(), $this->output_of_kind( 'warning' ), 'Neither a Recorded line nor a warning.' );
		}
	}

	/**
	 * `SET autocommit = 0` sent through a prepared statement passes the filter
	 * as PREPARE and EXECUTE, which are class `other` with no transaction
	 * effect. The design's rule "when unsure it is open" is not applied.
	 */
	public function test_autocommit_turned_off_through_a_prepared_statement_still_gives_a_committed_closed_entry() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( "PREPARE undo_qa_statement FROM 'SET autocommit = 0'" );
		$wpdb->query( 'EXECUTE undo_qa_statement' );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT @@SESSION.autocommit' ), 'Precondition: autocommit is off.' );
		$this->update_test_option( 'inside' );
		$recorder->close();
		$wpdb->query( 'DEALLOCATE PREPARE undo_qa_statement' );

		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'], 'Reasons: ' . $entries[0]['partial_reasons'] );
	}

	// Package queries the command can see.

	/**
	 * The entry row is inserted inside the filter of the command's first
	 * write that is not excluded, so before that write runs. When the write
	 * reads LAST_INSERT_ID(), it gets the journal's id instead of the id of
	 * the command's own previous insert. wpdb's insert_id is put back, but the
	 * connection's LAST_INSERT_ID() is not.
	 */
	public function test_the_entry_insert_does_not_change_last_insert_id_for_the_commands_next_statement() {
		global $wpdb;
		$recorder = $this->started_recorder();

		// An excluded write: no entry yet, and LAST_INSERT_ID() is this row's id.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", '_transient_undo_recorder_qa', 'x' ) );
		$transient_id = (int) $wpdb->insert_id;
		$this->assertGreaterThan( 0, $transient_id );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID() WHERE option_name = %s", self::TEST_OPTION ) );
		$recorder->close();

		$this->assertCount( 1, $this->committed_entries(), 'Precondition: the update created the entry.' );
		$this->assertSame( (string) $transient_id, $this->committed_test_option() );
	}

	/**
	 * The design says the filter runs last so that it sees the statement
	 * after other filters rewrote it. A filter added later at the same
	 * priority runs after it, and a read rewritten into a write is missed.
	 */
	public function test_a_query_filter_added_later_at_the_same_priority_cannot_hide_a_write() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$rewrite               = function ( $query ) use ( $wpdb ) {
			if ( 'SELECT 42' === $query ) {
				return $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", 'rewritten', self::TEST_OPTION );
			}
			return $query;
		};
		$this->added_filters[] = $rewrite;
		add_filter( 'query', $rewrite, PHP_INT_MAX );

		$wpdb->query( 'SELECT 42' );
		$recorder->close();

		$this->assertSame( 'rewritten', $this->committed_test_option(), 'Precondition: the write ran.' );
		$this->assertCount( 1, $this->committed_entries(), 'A write ran and no entry and no reason says so.' );
	}

	// The entry row itself.

	/**
	 * An argument that is not valid UTF-8 (a Latin-1 terminal, a binary
	 * value) goes into the stored command line as it is. wpdb refuses a
	 * query with invalid text for a utf8mb4 column, so the entry is never
	 * written, although the command's own write succeeded.
	 */
	public function test_a_command_line_with_invalid_utf8_still_gives_an_entry() {
		$recorder = $this->started_recorder( Command_Line::mask( array( 'option', 'update', self::TEST_OPTION, "caf\xE9" ), array() ) );

		$this->update_test_option( 'cafe' );
		$recorder->close();

		$this->assertSame( 'cafe', $this->committed_test_option() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertCount( 1, $this->committed_entries() );
	}

	public function test_a_command_line_longer_than_the_text_column_still_gives_an_entry_without_the_masked_secret() {
		$long_value = str_repeat( 'a', 70000 );
		$recorder   = $this->started_recorder( Command_Line::mask( array( 'option', 'update', self::TEST_OPTION, $long_value ), array( 'api_key' => 'qa-secret-value' ) ) );

		$this->update_test_option( 'long' );
		$recorder->close();

		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertStringNotContainsString( 'qa-secret-value', $entries[0]['command'] );
	}

	public function test_a_multibyte_command_line_is_stored_as_typed() {
		$recorder = $this->started_recorder( Command_Line::mask( array( 'option', 'update', self::TEST_OPTION, 'Zürich 😀' ), array() ) );

		$this->update_test_option( 'x' );
		$recorder->close();

		$this->assertSame( "option update undo_recorder_qa_value 'Zürich 😀'", $this->committed_entries()[0]['command'] );
	}

	// Transactions the recorder does follow.

	public function test_commit_and_chain_keeps_journal_writes_waiting() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'START TRANSACTION' );
		$this->update_test_option( 'one' );
		$wpdb->query( 'COMMIT AND CHAIN' );
		$this->update_test_option( 'two' );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		$this->assertSame( 'one', $this->committed_test_option() );
		$entries = $this->committed_entries();
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'] );
		$this->assertSame( '["transaction","unsupported_statement"]', $entries[0]['partial_reasons'] );
	}

	public function test_rollback_to_savepoint_keeps_journal_writes_waiting() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( 'SAVEPOINT undo_qa' );
		$this->update_test_option( 'inside' );
		$wpdb->query( 'ROLLBACK TO SAVEPOINT undo_qa' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'again', self::TEST_OPTION ) );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		$this->assertSame( 'before', $this->committed_test_option() );
		$entries = $this->committed_entries();
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'] );
		$this->assertSame( '["transaction","unsupported_statement","limit"]', $entries[0]['partial_reasons'] );
	}


	/**
	 * Autocommit can be off before recording starts: a plugin that sent
	 * `SET autocommit = 0` while WordPress loaded, or an init command of the
	 * connection. The recorder only learns about autocommit from statements
	 * it sees, so it writes the entry into the command's open transaction,
	 * and the command's ROLLBACK removes it. The later committed update then
	 * has no entry.
	 */
	public function test_autocommit_off_before_recording_started_does_not_lose_the_entry_of_a_committed_write() {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 0' );
		$recorder = $this->started_recorder();

		$this->update_test_option( 'rolled back' );
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s LIMIT 1", 'committed', self::TEST_OPTION ) );
		$wpdb->query( 'COMMIT' );
		$recorder->close();

		$this->assertSame( 'committed', $this->committed_test_option(), 'Precondition: the second update is committed.' );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'] );
	}

	/**
	 * If every statement of class `other` (a SET of a user variable,
	 * SET NAMES, OPTIMIZE) made every later journal write wait for the
	 * closer, a command whose closer never runs (SIGTERM, Ctrl+C) would
	 * leave no entry at all for writes that are committed, although
	 * design.md "When the closer does not run" promises an entry with status
	 * `recording`. This test checks that the entry row exists before the
	 * closer runs.
	 */
	public function test_a_committed_write_after_a_set_statement_has_an_entry_before_the_closer_runs() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$wpdb->query( 'SET @undo_qa = 1' );
		$this->update_test_option( 'committed' );
		$wpdb->get_var( 'SELECT 1' );

		$this->assertSame( 'committed', $this->committed_test_option(), 'Precondition: autocommit is on, the update is committed.' );
		$this->assertCount( 1, $this->committed_entries(), 'A process killed now would leave committed writes without an entry.' );
		$recorder->close();
	}

	/**
	 * Plugins that tag queries for tracing append a comment to every
	 * statement. The package's own queries then no longer end with its
	 * marker, and the recorder must not treat them as foreign writes.
	 */
	public function test_a_filter_that_appends_a_comment_to_every_query_does_not_change_the_entry() {
		$tagger = static function ( $query ) {
			return $query . ' /* qa-trace */';
		};
		add_filter( 'query', $tagger, 10 );
		$recorder = $this->started_recorder();

		$this->update_test_option( 'tagged' );
		$recorder->close();
		remove_filter( 'query', $tagger, 10 );

		$this->assertSame( 'tagged', $this->committed_test_option() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$entries = $this->committed_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( Journal::STATUS_PARTIAL, $entries[0]['status'] );
		$this->assertSame( '["unsupported_statement"]', $entries[0]['partial_reasons'] );
	}


	/**
	 * A statement counts as changed by a later filter only
	 * when its class, table, WHERE, SET columns or reasons differ. The
	 * exclusion of an insert depends on its values, which are not compared:
	 * a later filter that renames the inserted transient to an ordinary
	 * option leaves a write that is excluded and never counted.
	 */
	public function test_a_later_filter_that_changes_the_option_name_of_an_excluded_insert_does_not_hide_the_write() {
		global $wpdb;
		$recorder = $this->started_recorder();

		$rename                = static function ( $query ) {
			return str_replace( "'_transient_undo_recorder_qa'", "'undo_recorder_qa_renamed'", $query );
		};
		$this->added_filters[] = $rename;
		add_filter( 'query', $rename, PHP_INT_MAX );

		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", '_transient_undo_recorder_qa', 'x' ) );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();
		$renamed = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'undo_recorder_qa_renamed'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'undo_recorder_qa_renamed'" );

		$this->assertSame( '1', $renamed, 'Precondition: the ordinary option was written.' );
		$this->assertCount( 1, $this->committed_entries(), 'A write to an option that is not excluded left no entry.' );
	}
}
