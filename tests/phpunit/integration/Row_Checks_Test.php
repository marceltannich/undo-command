<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions -- Test statements on test tables named by the test itself; session changes past wpdb on purpose.

/**
 * Checks around the before-image read and the close: when a statement is
 * settled, rows that disappear without a recorded DELETE, the session read
 * again at close, identifiers with `%`, and what the package leaves in
 * wpdb's global error log.
 */
final class Row_Checks_Test extends Recording_Test_Case {

	private $time_zone_before = null;

	public function tear_down() {
		global $wpdb;
		if ( null !== $this->time_zone_before ) {
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $this->time_zone_before ) );
			$this->time_zone_before = null;
		}
		parent::tear_down();
	}

	private function create_group_table( $suffix ) {
		global $wpdb;
		$table_name = $this->create_table( $suffix, 'id int NOT NULL, grp int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 1, 'a'), (2, 1, 'a'), (3, 2, 'a')" ) );
		return $table_name;
	}

	/**
	 * Another connection adds a matching row after the before-image read of the next statement that starts with $statement_start.
	 */
	private function add_a_late_row( $table_name, $statement_start ) {
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name, $statement_start ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, $statement_start ) ) {
					$done  = true;
					$other = $this->second_connection();
					$other->query( "INSERT INTO {$table_name} (id, grp, v) VALUES (9, 1, 'late')" );
					$other->close();
				}
				return $query;
			}
		);
	}

	// Settling after wpdb::flush().

	public function test_a_flush_between_two_recorded_statements_does_not_lose_the_result_check_of_the_first() {
		global $wpdb;
		$table_name = $this->create_group_table( 'flush' );

		$this->started_recorder();
		$this->add_a_late_row( $table_name, "UPDATE {$table_name} SET v = 'b'" );
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" ) );
		$wpdb->flush();
		$wpdb->query( "UPDATE {$table_name} SET v = 'c' WHERE id = 3" );
		$this->recorders[0]->close();

		$this->assertContains( 'rows_mismatch', $this->reasons_of( $this->only_entry() ) );
	}

	public function test_a_flush_before_close_does_not_lose_the_result_check_of_the_last_statement() {
		global $wpdb;
		$table_name = $this->create_group_table( 'flushc' );

		$this->started_recorder();
		$this->add_a_late_row( $table_name, "UPDATE {$table_name} SET v = 'b'" );
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" ) );
		$wpdb->flush();
		$this->recorders[0]->close();

		$this->assertContains( 'rows_mismatch', $this->reasons_of( $this->only_entry() ) );
	}

	// Rows gone at close that no recorded DELETE found.

	public function test_an_update_then_a_delete_of_the_same_row_stays_ready() {
		global $wpdb;
		$table_name = $this->create_group_table( 'updel' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame(
			array( 'D', 'U' ),
			array_column( $this->journal_rows( $entry['id'] ), 'operation' )
		);
	}

	public function test_a_touched_row_that_another_connection_deletes_before_close_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_group_table( 'gone' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" );
		$other = $this->second_connection();
		$other->query( "DELETE FROM {$table_name} WHERE id = 2" );
		$other->close();
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'rows_mismatch' ), $this->reasons_of( $entry ) );
		$this->assertSame( array( 'U', 'D' ), array_column( $this->journal_rows( $entry['id'] ), 'operation' ) );
	}

	public function test_an_update_then_a_delete_with_limit_of_the_same_row_gives_limit_without_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_group_table( 'updellim' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1 LIMIT 1" );
		$this->recorders[0]->close();

		$this->assertSame( array( 'limit' ), $this->reasons_of( $this->only_entry() ) );
	}

	// The session read again at close.

	public function test_a_time_zone_changed_past_the_filter_before_close_leaves_timestamp_rows_without_after_images() {
		global $wpdb;
		$this->time_zone_before = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
		$wpdb->query( "SET time_zone = '+00:00'" );
		$table_name = $this->create_table( 'tsclose', 'id int NOT NULL, ts timestamp NULL DEFAULT NULL, v varchar(8) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, '2024-07-01 10:00:00', 'a')" );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		// A plugin changes the session with mysqli directly, which no filter sees.
		mysqli_query( $wpdb->dbh, "SET time_zone = '+02:00'" );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		// The SET also replaced the counts of the UPDATE, which gives rows_mismatch.
		$this->assertContains( 'unsupported_statement', $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['after_hash'] );
	}

	public function test_another_database_selected_after_the_last_write_gives_other_connection_at_close() {
		global $wpdb;
		$table_name     = $this->create_numbered_table( 'dbclose', 2 );
		$other_database = $this->create_other_database();

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$wpdb->select( $other_database );
		$this->recorders[0]->close();
		$wpdb->select( DB_NAME );

		$entry = $this->only_entry();
		$this->assertContains( 'other_connection', $this->reasons_of( $entry ) );
		$this->assertNull( $this->journal_rows( $entry['id'] )[0]['after_hash'] );
	}

	// Identifiers with `%`.

	public function data_keys_with_percent_signs() {
		return array(
			'integer key'         => array( '`i%d` int NOT NULL, `v%s` varchar(16) NULL, PRIMARY KEY (`i%d`)', "INSERT INTO %s VALUES (1, 'a'), (2, 'a')" ),
			'text and number key' => array( '`k%s` varchar(16) NOT NULL, `n%d` int NOT NULL, `v%s` varchar(16) NULL, PRIMARY KEY (`k%s`, `n%d`)', "INSERT INTO %s VALUES ('a%', 1, 'a'), ('b', 2, 'a')" ),
		);
	}

	/**
	 * @dataProvider data_keys_with_percent_signs
	 */
	public function test_columns_whose_names_hold_a_percent_sign_are_recorded_exactly( $definition, $insert ) {
		global $wpdb;
		$table_name = $this->create_table( 'pct', $definition );
		$this->assertNotFalse( $wpdb->query( str_replace( '%s', $table_name, $insert ) ) );
		$before = $this->rows_of( $table_name, '1' );

		$this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET `v%s` = 'b'" ) );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( $before, array_column( $rows, 'before' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( 'U', $row['operation'] );
			$this->assertNotNull( $row['after_hash'] );
		}
	}

	// wpdb's global error log.

	public function test_a_failed_journal_write_leaves_no_package_query_in_the_global_error_log() {
		global $wpdb, $EZSQL_ERROR;
		$table_name = $this->create_numbered_table( 'ezsql', 2 );
		$journal    = new Journal( $wpdb );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'sk_live_secret_before' WHERE id = 1" );
		$other = $this->second_connection();
		$other->query( 'DROP TABLE ' . Statement::quote_identifier( $journal->rows_table() ) );
		$other->close();
		$errors_before = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 2" );
		$this->recorders[0]->close();

		$this->assertNotEmpty( $this->output_of_kind( 'warning' ), 'Fixture: the journal write failed.' );
		$added = is_array( $EZSQL_ERROR ) ? array_slice( $EZSQL_ERROR, $errors_before ) : array();
		foreach ( $added as $logged_error ) {
			$this->assertStringNotContainsString( Journal::QUERY_MARKER, (string) $logged_error['query'] );
		}
	}
}
