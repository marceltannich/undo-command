<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * The result check of a recorded statement when the command calls
 * wpdb::flush() and then reads. flush() empties `last_query`, which is also
 * what wpdb leaves before its own SHOW FULL COLUMNS. The read after the
 * flush runs as an ordinary statement, so the counts the connection holds
 * afterwards are the read's, not the recorded statement's.
 */
final class Result_Check_After_Flush_Test extends Recording_Test_Case {

	private function delete_with_a_late_row( $table_name, $late_id ) {
		$second = $this->second_connection();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name, $late_id ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, "DELETE FROM {$table_name}" ) ) {
					$done = true;
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES ({$late_id}, 'late')" );
				}
				return $query;
			}
		);
		return $second;
	}

	public function test_a_row_inserted_before_a_delete_gives_rows_mismatch_also_when_a_read_follows_a_flush() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'flush_race', 3 );
		$recorder   = $this->started_recorder();
		$second     = $this->delete_with_a_late_row( $table_name, 4 );

		// The read finds 1, 2 and 3; the DELETE also removes the late row 4.
		$this->assertSame( 4, $wpdb->query( "DELETE FROM {$table_name} WHERE v LIKE '%'" ) );
		$wpdb->flush();
		// Three rows, as many as the before-image found.
		$this->assertCount( 3, $wpdb->get_results( 'SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3' ) );
		$recorder->close();
		$second->close();

		$entry = $this->only_entry();
		$this->assertSame( array(), $this->rows_of( $table_name ) );
		$this->assertNotContains( '{"id":"4"}', array_column( $this->journal_rows( $entry['id'] ), 'pk_json' ) );
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'], 'Row 4 was deleted by the command and is not in the entry.' );
		$this->assertContains( 'rows_mismatch', $this->reasons_of( $entry ) );
	}

	public function test_a_delete_followed_by_a_flush_and_a_read_of_another_row_count_stays_ready() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'flush_ready', 3 );
		$recorder   = $this->started_recorder();

		$this->assertSame( 2, $wpdb->query( "DELETE FROM {$table_name} WHERE id < 3" ) );
		$wpdb->flush();
		$this->assertCount( 5, $wpdb->get_results( 'SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5' ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ) );
	}

	public function test_an_update_followed_by_a_flush_and_a_read_stays_ready() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'flush_upd', 3 );
		$recorder   = $this->started_recorder();

		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id < 3" ) );
		$wpdb->flush();
		$this->assertSame( '1', $wpdb->get_var( 'SELECT 1' ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ) );
	}
}
