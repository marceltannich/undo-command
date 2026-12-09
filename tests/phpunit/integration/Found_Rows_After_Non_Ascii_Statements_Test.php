<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * FOUND_ROWS() after a recorded UPDATE when the SELECT, the UPDATE or both
 * are not ASCII, so that wpdb sends reads of its own around them.
 */
final class Found_Rows_After_Non_Ascii_Statements_Test extends Recording_Test_Case {

	public function data_statement_pairs() {
		return array(
			'non-ASCII select, ASCII update'     => array( "SELECT SQL_CALC_FOUND_ROWS * FROM %s WHERE v <> '\u{00E9}' ORDER BY id LIMIT 1", "UPDATE %s SET v = 'changed' WHERE id = 1" ),
			'ASCII select, non-ASCII update'     => array( 'SELECT SQL_CALC_FOUND_ROWS * FROM %s ORDER BY id LIMIT 1', "UPDATE %s SET v = '\u{00E9}' WHERE id = 1" ),
			'non-ASCII select, non-ASCII update' => array( "SELECT SQL_CALC_FOUND_ROWS * FROM %s WHERE v <> '\u{00E9}' ORDER BY id LIMIT 1", "UPDATE %s SET v = '\u{00E9}\u{00E9}' WHERE id = 1" ),
		);
	}

	/**
	 * @dataProvider data_statement_pairs
	 */
	public function test_found_rows_after_a_recorded_update_is_the_count_of_the_select( $select_template, $update_template ) {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'frna', 3 );
		$select     = sprintf( $select_template, $table_name );
		$update     = sprintf( $update_template, $table_name );

		$wpdb->get_results( $select );
		$wpdb->query( $update );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT FOUND_ROWS()' ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$wpdb->get_results( $select );
		$wpdb->query( $update );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT FOUND_ROWS()' ), 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}
}
