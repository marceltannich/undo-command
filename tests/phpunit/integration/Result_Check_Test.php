<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Statement;
use wpdb;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses -- Test statements on test tables named by the test itself, and second connections.

/**
 * What the recorder checks around a recorded statement against the real
 * wpdb: other connections and databases, the result check with races from a
 * second connection, results that package queries must not replace,
 * statements looked at after they ran, and the `cron` option.
 */
final class Result_Check_Test extends Recording_Test_Case {

	private $second_wpdb = array();

	public function tear_down() {
		foreach ( $this->second_wpdb as $second_wpdb ) {
			$second_wpdb->close();
		}
		$this->second_wpdb = array();
		parent::tear_down();
	}

	private function second_wpdb( $database_name = DB_NAME ) {
		$second_wpdb = new wpdb( DB_USER, DB_PASSWORD, $database_name, DB_HOST );
		$second_wpdb->suppress_errors( true );
		$this->second_wpdb[] = $second_wpdb;
		return $second_wpdb;
	}

	// Other connections.

	public function test_a_write_through_a_second_wpdb_object_to_the_same_database_makes_the_entry_partial() {
		$table_name = $this->create_numbered_table( 'other', 2 );
		$second     = $this->second_wpdb();

		$recorder = $this->started_recorder();
		$second->query( "UPDATE {$table_name} SET v = 'x' WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( Recorder::REASON_OTHER_CONNECTION ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertSame( 'x', $this->rows_of( $table_name )[0]['v'] );
	}

	public function test_a_write_through_a_second_wpdb_object_to_another_database_makes_the_entry_partial() {
		$other_database = $this->create_other_database();
		$second         = $this->second_wpdb( $other_database );
		$second->query( 'CREATE TABLE t (id int PRIMARY KEY, v varchar(5))' );
		$second->query( "INSERT INTO t VALUES (1, 'a')" );

		$recorder = $this->started_recorder();
		$second->query( "UPDATE t SET v = 'b'" );
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_OTHER_CONNECTION ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_a_write_through_no_wpdb_object_at_all_makes_the_entry_partial() {
		$table_name = $this->create_numbered_table( 'direct', 1 );

		$recorder = $this->started_recorder();
		apply_filters( 'query', "UPDATE {$table_name} SET v = 'x'" ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Applies WordPress's own filter, as a plugin without wpdb would.
		$recorder->close();

		$this->assertSame( array( Recorder::REASON_OTHER_CONNECTION ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_statements_of_a_second_wpdb_object_leave_the_recorded_update_alone() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'between', 2 );
		$second     = $this->second_wpdb();
		$reads      = 0;
		$this->add_probe(
			static function ( $query ) use ( $table_name, &$reads ) {
				if ( false !== strpos( $query, 'AS undo_command_row_bytes FROM `' . $table_name . '`' ) ) {
					++$reads;
				}
				return $query;
			}
		);

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
		$second->get_var( 'SELECT 1' );
		$second->query( "UPDATE {$table_name} SET v = 'other' WHERE id = 2" );
		$wpdb->get_var( 'SELECT 2' );
		$recorder->close();

		$this->assertSame( 1, $reads, 'The update is not looked at a second time after it ran.' );
		$entry = $this->only_entry();
		$this->assertSame( array( Recorder::REASON_OTHER_CONNECTION ), $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( array( 'value 1', 'value 2' ), array_column( array_column( $rows, 'before' ), 'v' ) );
	}

	public function test_a_write_after_wpdb_select_switched_to_another_database_makes_the_entry_partial() {
		global $wpdb;
		$this->create_numbered_table( 'main', 1 );
		$other_database = $this->create_other_database();
		$second         = $this->second_connection( $other_database );
		$this->assertTrue( $second->query( 'CREATE TABLE t (id int PRIMARY KEY, v varchar(5))' ) );
		$this->assertTrue( $second->query( "INSERT INTO t VALUES (1, 'a')" ) );
		$second->close();

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$this->test_tables[0]} SET v = 'changed'" );
		$wpdb->select( $other_database );
		$wpdb->query( "UPDATE t SET v = 'b'" );
		$wpdb->select( DB_NAME );
		$recorder->close();

		$entry = $this->only_entry();
		// $wpdb->select() also clears the counts of the first UPDATE, which may add rows_mismatch.
		$this->assertContains( Recorder::REASON_OTHER_CONNECTION, $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->test_tables[0], $rows[0]['table_name'] );
	}

	public function test_journal_writes_go_to_the_entrys_database_while_wpdb_is_switched_to_another() {
		global $wpdb;
		$other_database = $this->create_other_database();
		$journal        = new Journal( $wpdb );

		$recorder = $this->started_recorder();
		$wpdb->query( "ALTER TABLE {$wpdb->options} COMMENT = ''" );
		$wpdb->select( $other_database );
		$recorder->close();
		$wpdb->select( DB_NAME );

		$this->assertSame( array( 'schema' ), $this->reasons_of( $this->only_entry() ) );
		$second = $this->second_connection( $other_database );
		$this->assertSame( '0', $second->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'wptests_undo%'" )->fetch_row()[0] );
		$second->close();
		$this->assertNotSame( '', $journal->entries_table() );
	}

	// The result check.

	public function test_an_update_that_matches_rows_without_changing_them_reports_fewer_affected_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'same', 3 );

		$wpdb->query( "UPDATE {$table_name} SET v = v WHERE id IN (1, 2)" );

		// wpdb connects without CLIENT_FOUND_ROWS; if that ever changes, the result check of updates is wrong.
		$this->assertSame( 0, mysqli_affected_rows( $wpdb->dbh ) );
		$this->assertSame( 0, $wpdb->rows_affected );
		$wpdb->query( "UPDATE {$table_name} SET v = 'value 1' WHERE id IN (1, 2, 3)" );
		$this->assertSame( 2, mysqli_affected_rows( $wpdb->dbh ) );
	}

	public function test_an_update_that_changes_fewer_rows_than_it_matched_is_no_mismatch() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'fewer', 3 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'value 1'" );
		$recorder->close();

		$this->assertSame( Journal::STATUS_READY, $this->only_entry()['status'] );
	}

	public function data_leading_comments() {
		return array(
			'update' => array( "/* traced */ UPDATE %s SET v = 'x' WHERE id = 1" ),
			'delete' => array( '/* traced */ DELETE FROM %s WHERE id = 1' ),
		);
	}

	/**
	 * @dataProvider data_leading_comments
	 */
	public function test_a_leading_comment_does_not_hide_the_affected_rows( $template ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'comment', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( sprintf( $template, $table_name ) );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertCount( 1, $this->journal_rows( $entry['id'] ) );
	}

	public function test_a_row_inserted_between_the_read_and_the_delete_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'race_insert', 2 );
		$second     = $this->second_connection();
		$recorder   = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				if ( 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES (3, 'late')" );
				}
				return $query;
			}
		);
		$wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE '%'" );
		$recorder->close();
		$second->close();

		$this->assertSame( array( 'rows_mismatch' ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_a_row_changed_between_the_read_and_the_delete_so_that_it_no_longer_matches_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'race_change', 2 );
		$second     = $this->second_connection();
		$recorder   = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				if ( 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$second->query( "UPDATE {$table_name} SET v = 'moved' WHERE id = 2" );
				}
				return $query;
			}
		);
		$wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE 'value%'" );
		$recorder->close();
		$second->close();

		$this->assertSame( array( 'rows_mismatch' ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_row_count_after_a_recorded_delete_is_the_users_count_and_the_gone_check_runs_at_the_statement_after() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'rowcount', 3 );
		$gone_check = 'SELECT `id` FROM ' . Statement::quote_identifier( DB_NAME ) . '.' . Statement::quote_identifier( $table_name );
		$seen       = array();
		$this->add_probe(
			static function ( $query ) use ( $gone_check, &$seen ) {
				$seen[] = 0 === strpos( $query, $gone_check ) ? 'gone check' : $query;
				return $query;
			}
		);

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id < 3" );
		$row_count = $wpdb->get_var( 'SELECT ROW_COUNT()' );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertSame( '2', $row_count );
		$position = array_search( 'gone check', $seen, true );
		$this->assertNotFalse( $position );
		$this->assertGreaterThan( array_search( 'SELECT ROW_COUNT()', $seen, true ), $position );
		$this->assertSame( Journal::STATUS_READY, $this->only_entry()['status'] );
	}

	public function test_set_sql_mode_between_the_statement_and_its_counts_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'sqlmode', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$wpdb->set_sql_mode();
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertSame( array( 'rows_mismatch' ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_a_new_connection_object_between_the_statement_and_its_counts_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'reconnect', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$wpdb->close();
		$wpdb->db_connect();
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertContains( 'rows_mismatch', $this->reasons_of( $this->only_entry() ) );
	}

	// Results that package queries must not replace.

	public function test_an_update_whose_literal_names_found_rows_is_recorded_in_its_own_filter() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'literal', 1 );
		$journal    = new Journal( $wpdb );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'SELECT FOUND_ROWS()' WHERE id = 1" );
		$second = $this->second_connection();
		// The row is held for a later batch; the entry row is created in the statement's own filter, after its before-image.
		$this->assertSame( '1', $second->query( 'SELECT COUNT(*) FROM ' . $journal->entries_table() )->fetch_row()[0], 'The package queries ran in the statement\'s own filter.' );
		$second->close();
		$recorder->close();

		$this->assertSame( Journal::STATUS_READY, $this->only_entry()['status'] );
		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertSame( array( '{"id":"1"}' ), array_column( $rows, 'pk_json' ) );
		$this->assertSame( 'value 1', $rows[0]['before']['v'] );
	}

	public function test_journal_row_inserts_put_back_last_insert_id() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'insert_id', 1 );
		$auto_table = $this->create_table( 'auto', 'id int NOT NULL AUTO_INCREMENT, v varchar(5) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB AUTO_INCREMENT=7000' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$auto_table} (v) VALUES ('a')" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'x'" );
		$last_insert_id = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		$recorder->close();

		$this->assertSame( '7000', $last_insert_id );
		$this->assertSame( 7000, $wpdb->insert_id );
		$this->assertSame( array( 'I', 'U' ), array_column( $this->journal_rows( $this->only_entry()['id'] ), 'operation' ) );
	}

	// Statements looked at after they ran.

	public function test_a_later_filter_that_rewrites_the_where_of_a_recorded_update_makes_the_entry_unsupported() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'rewrite', 2 );
		$recorder   = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $table_name ) {
				return "UPDATE {$table_name} SET v = 'x' WHERE id = 1" === $query ? "UPDATE {$table_name} SET v = 'x' WHERE id = 2" : $query;
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET v = 'x' WHERE id = 1" );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $this->only_entry() ) );
	}

	// Scheduled events.

	public function test_cron_written_by_another_process_during_the_command_makes_the_entry_partial() {
		global $wpdb;
		$cron_before = get_option( 'cron' );

		$recorder = $this->started_recorder();
		update_option( 'cron', array_merge( (array) $cron_before, array( 'version' => 2 ) ) );
		$second = $this->second_connection();
		$this->assertTrue( $second->query( "UPDATE {$wpdb->options} SET option_value = CONCAT(option_value, ' ') WHERE option_name = 'cron'" ) );
		$second->close();
		$recorder->close();

		$this->assertSame( array( 'cron_changed_during_command' ), $this->reasons_of( $this->only_entry() ) );
		update_option( 'cron', $cron_before );
		wp_cache_delete( 'alloptions', 'options' );
	}

	public function test_cron_written_only_by_the_command_leaves_the_entry_ready() {
		$cron_before = get_option( 'cron' );

		$recorder = $this->started_recorder();
		update_option( 'cron', array_merge( (array) $cron_before, array( 'version' => 2 ) ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( 'cron', $this->journal_rows( $entry['id'] )[0]['before']['option_name'] );
		update_option( 'cron', $cron_before );
	}
}
