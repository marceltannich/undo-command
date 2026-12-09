<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * FOUND_ROWS() that the command reads after a recorded statement, for
 * SELECT statements that do not start with the word SELECT.
 */
final class Found_Rows_Statement_Forms_Test extends Recording_Test_Case {

	public function data_selects_that_do_not_start_with_select() {
		return array(
			'common table expression'           => array( 'WITH numbered AS (SELECT * FROM %s) SELECT SQL_CALC_FOUND_ROWS * FROM numbered ORDER BY id LIMIT 1' ),
			'recursive common table expression' => array( 'WITH RECURSIVE numbered AS (SELECT * FROM %s) SELECT SQL_CALC_FOUND_ROWS * FROM numbered ORDER BY id LIMIT 1' ),
		);
	}

	/**
	 * @dataProvider data_selects_that_do_not_start_with_select
	 */
	public function test_found_rows_after_a_recorded_update_is_the_count_of_a_select_that_starts_with_another_word( $select_template ) {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'frw', 3 );
		$select     = sprintf( $select_template, $table_name );

		$this->assertCount( 1, $wpdb->get_results( $select ), $wpdb->last_error );
		$wpdb->query( "UPDATE {$table_name} SET v = 'a' WHERE id = 1" );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT FOUND_ROWS()' ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 2" );
		$wpdb->get_results( $select );
		$wpdb->query( "UPDATE {$table_name} SET v = 'c' WHERE id = 1" );
		$found = $wpdb->get_var( 'SELECT FOUND_ROWS()' );

		$this->assertSame( '3', $found, 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}
}
