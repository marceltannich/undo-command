<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * What the command reads from the session after a recorded statement, when
 * the statement wpdb sends is not the text the recorder's filter saw, or
 * when wpdb sends nothing at all after the filter.
 */
final class Session_Results_After_Filter_Test extends Recording_Test_Case {

	private function trace_every_query_after_the_recorder() {
		$this->add_filter_after_the_recorder(
			function ( $query ) {
				return is_string( $query ) && '' !== $query ? $query . ' /* traced */' : $query;
			}
		);
	}

	public function test_found_rows_after_a_recorded_update_is_kept_when_a_later_filter_appends_a_comment_to_every_query() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'frt', 3 );
		$select     = "SELECT SQL_CALC_FOUND_ROWS * FROM {$table_name} ORDER BY id LIMIT 1";

		$this->trace_every_query_after_the_recorder();
		$wpdb->get_results( $select );
		$wpdb->query( "UPDATE {$table_name} SET v = 'a' WHERE id = 1" );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT FOUND_ROWS()' ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 2" );
		$wpdb->get_results( $select );
		$wpdb->query( "UPDATE {$table_name} SET v = 'c' WHERE id = 1" );
		$found = $wpdb->get_var( 'SELECT FOUND_ROWS()' );

		$this->assertSame( '3', $found, 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}

	public function test_show_warnings_after_a_write_that_wpdb_refuses_after_the_filter_shows_the_warnings_of_the_statement_before() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL clears the warnings at a statement without tables by itself.' );
		}
		$table_name = $this->create_numbered_table( 'wrf', 2 );
		// wpdb keeps the column character sets it read, so its check of the next statement sends no query.
		$this->assertSame( 'utf8mb4', $wpdb->get_col_charset( $table_name, 'v' ) );
		$refused_update = "UPDATE {$table_name} SET v = 'caf\xff' WHERE id = 1";

		$wpdb->get_var( "SELECT CAST('7x' AS SIGNED)" );
		$this->assertFalse( $wpdb->query( $refused_update ), 'Fixture: wpdb refuses a statement with text that is not valid in the column.' );
		$this->assertNotEmpty( $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A ), 'Fixture: without recording, the warning of the SELECT is still there.' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'x' WHERE id = 2" );
		$wpdb->get_var( "SELECT CAST('7x' AS SIGNED)" );
		$wpdb->query( $refused_update );
		$warnings = $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A );

		$this->assertNotEmpty( $warnings, 'Package queries ran in the filter of a write that was never sent, and replaced the warnings the command reads.' );
	}
}
