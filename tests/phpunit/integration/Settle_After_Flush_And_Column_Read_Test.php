<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * The settle rule when a statement that is not ASCII ran, the command
 * called wpdb::flush(), and its next read is a SHOW FULL COLUMNS of its own.
 *
 * Settling is put off for such a read, because wpdb sends the same read
 * before a statement that is not ASCII. Here the statement ran already, so
 * the counts the connection holds after the read are the read's. A delete
 * that removed a row the before-image did not find must still give
 * `rows_mismatch`, also when the read returns as many rows as were found.
 */
final class Settle_After_Flush_And_Column_Read_Test extends Recording_Test_Case {

	public function test_a_delete_that_removed_an_unread_row_gives_rows_mismatch_when_a_column_read_follows_a_flush() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'settle_cols', 3 );
		// Three columns: the column read returns three rows, as many as the before-image found.
		$three_columns = $this->create_table( 'settle_three', 'a int NOT NULL, b int NULL, c int NULL, PRIMARY KEY (a)' );
		$recorder      = $this->started_recorder();

		$second = $this->second_connection();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$done = true;
					// Another process adds a matching row between the before-image and the delete.
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES (4, 'late')" );
				}
				return $query;
			}
		);

		// Not ASCII, so wpdb checks its text, and the recorder knows it.
		$this->assertSame( 4, $wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE '%' OR v = 'caf\u{e9}'" ) );
		$wpdb->flush();
		$this->assertCount( 3, $wpdb->get_results( "SHOW FULL COLUMNS FROM {$three_columns}" ) );
		$recorder->close();
		$second->close();

		$entry = $this->only_entry();
		$this->assertSame( array(), $this->rows_of( $table_name ) );
		$this->assertNotContains( '{"id":"4"}', array_column( $this->journal_rows( $entry['id'] ), 'pk_json' ) );
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'], 'Row 4 was deleted by the command and is not in the entry.' );
		$this->assertContains( 'rows_mismatch', $this->reasons_of( $entry ) );
	}

	public function test_a_delete_that_removed_an_unread_row_gives_rows_mismatch_when_a_convert_read_follows_a_flush() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'settle_conv', 1 );
		$recorder   = $this->started_recorder();

		$second = $this->second_connection();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$done = true;
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'late')" );
				}
				return $query;
			}
		);

		$this->assertSame( 2, $wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE '%' OR v = 'caf\u{e9}'" ) );
		$wpdb->flush();
		// One row, as many as the before-image found.
		$this->assertSame( 'x', $wpdb->get_var( "SELECT CONVERT( 'x' USING utf8mb4 ) AS x" ) );
		$recorder->close();
		$second->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'], 'Row 2 was deleted by the command and is not in the entry.' );
		$this->assertContains( 'rows_mismatch', $this->reasons_of( $entry ) );
	}

	public function test_a_delete_that_removed_an_unread_row_gives_rows_mismatch_when_a_write_follows_a_flush_and_a_column_read() {
		global $wpdb;
		$table_name    = $this->create_numbered_table( 'settle_colw', 3 );
		$three_columns = $this->create_table( 'settle_thrw', 'a int NOT NULL, b int NULL, c int NULL, PRIMARY KEY (a)' );
		$recorder      = $this->started_recorder();

		$second = $this->second_connection();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$done = true;
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES (4, 'late')" );
				}
				return $query;
			}
		);

		$this->assertSame( 4, $wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE '%' OR v = 'caf\u{e9}'" ) );
		$wpdb->flush();
		$this->assertCount( 3, $wpdb->get_results( "SHOW FULL COLUMNS FROM {$three_columns}" ) );
		// The next write settles the delete with whatever counts the connection holds now.
		$this->assertSame( 0, $wpdb->query( "UPDATE {$three_columns} SET b = 1 WHERE a = 1" ) );
		$recorder->close();
		$second->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'], 'Row 4 was deleted by the command and is not in the entry.' );
		$this->assertContains( 'rows_mismatch', $this->reasons_of( $entry ) );
	}
}
