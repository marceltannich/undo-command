<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * FOUND_ROWS() that the command reads after a recorded UPDATE, when the
 * `SELECT SQL_CALC_FOUND_ROWS` reaches the server in a form the recorder
 * does not see as a SELECT: wrapped in an executable comment, or with a
 * comment that a filter after the recorder puts in front of it. MariaDB
 * keeps FOUND_ROWS() across an UPDATE, so without the package the command
 * reads the count of its SELECT.
 */
final class Found_Rows_After_Rewritten_Select_Test extends Recording_Test_Case {

	private function found_rows_after_update( $table_name, $select ) {
		global $wpdb;
		$this->assertNotFalse( $wpdb->get_results( $select ), $wpdb->last_error );
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
		return $wpdb->get_var( 'SELECT FOUND_ROWS()' );
	}

	public function test_found_rows_survives_an_update_after_a_select_in_an_executable_comment() {
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'frexec', 3 );
		$select     = "/*!40000 SELECT SQL_CALC_FOUND_ROWS * FROM {$table_name} ORDER BY id LIMIT 1 */";

		$this->assertSame( '3', $this->found_rows_after_update( $table_name, $select ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$this->assertSame( '3', $this->found_rows_after_update( $table_name, $select ), 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}

	public function test_found_rows_survives_an_update_after_a_select_that_a_later_filter_prefixed_with_a_comment() {
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'frpre', 3 );
		$select     = "SELECT SQL_CALC_FOUND_ROWS * FROM {$table_name} ORDER BY id LIMIT 1";
		$this->add_filter_after_the_recorder(
			function ( $query ) {
				return 0 === strpos( (string) $query, 'SELECT SQL_CALC_FOUND_ROWS' ) ? '/* traced */ ' . $query : $query;
			}
		);

		$this->assertSame( '3', $this->found_rows_after_update( $table_name, $select ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$this->assertSame( '3', $this->found_rows_after_update( $table_name, $select ), 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}
}
