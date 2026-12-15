<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Before_Image;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;
use Tannich\Undo_Command\Table_Details;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions.mysql_mysqli_autocommit -- Test statements on test tables named by the test itself.

/**
 * The unchanged-row rule of docs/design.md "The operation of a row": a row
 * whose final operation is `U` and whose after-hash equals the hash of its
 * before-image is dropped from the entry at close, and the entry's counts
 * match the rows kept.
 */
final class Unchanged_Rows_Test extends Recording_Test_Case {

	private function keys_and_operations( $entry_id ) {
		$keys = array();
		foreach ( $this->journal_rows( $entry_id ) as $row ) {
			$keys[] = $row['pk_json'] . ' ' . $row['operation'];
		}
		return $keys;
	}

	private function assert_counts_match_the_journal( array $entry ) {
		$journal_rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( (string) count( $journal_rows ), (string) $entry['row_count'], 'row_count names rows the journal does not hold.' );
		$this->assertSame( (string) array_sum( array_map( 'strlen', array_filter( array_column( $journal_rows, 'before_data' ) ) ) ), (string) $entry['byte_count'], 'byte_count counts rows the journal does not hold.' );
	}

	public function test_an_update_without_where_keeps_only_the_rows_it_changed() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'replace', 12 );

		$recorder = $this->started_recorder();
		$this->assertSame( 4, $wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'value 1', 'VALUE 1')" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( '{"id":"1"} U', '{"id":"10"} U', '{"id":"11"} U', '{"id":"12"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_an_update_that_changed_nothing_leaves_a_ready_entry_without_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'nothing', 600 );

		$recorder = $this->started_recorder();
		$this->assertSame( 0, $wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'absent', 'present')" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( '0', (string) $entry['row_count'] );
		$this->assertSame( '0', (string) $entry['byte_count'] );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertSame( array( sprintf( 'Recorded as undo entry %d.', $entry['id'] ) ), $this->output_of_kind( 'log' ) );
	}

	public function test_a_row_changed_and_changed_back_by_the_same_command_is_dropped() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'back', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 2" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'value 1' WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( '{"id":"2"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_a_row_deleted_and_inserted_again_with_the_same_values_is_dropped_and_one_with_other_values_is_kept() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'again', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id IN (1, 2)" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'value 1')" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'other')" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( '{"id":"2"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_inserted_deleted_and_changed_rows_are_kept_next_to_dropped_unchanged_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'kinds', 4 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = v" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 2" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (5, 'value 5')" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( '{"id":"2"} U', '{"id":"3"} D', '{"id":"5"} I' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_the_case_of_a_value_under_a_case_insensitive_collation_is_a_change() {
		global $wpdb;
		$table_name = $this->create_table( 'ci', 'id int NOT NULL, v varchar(20) COLLATE utf8mb4_general_ci NOT NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'foo'), (2, 'bar'), (3, 'baz')" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = CASE id WHEN 1 THEN 'FOO' WHEN 2 THEN 'bar ' ELSE v END" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( '{"id":"1"} U', '{"id":"2"} U' ), $this->keys_and_operations( $entry['id'] ) );
	}

	public function test_unchanged_rows_are_dropped_from_a_partial_entry_too() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'partial', 3 );
		$no_key     = $this->create_table( 'partial_nopk', 'id int NOT NULL, v varchar(64) NULL' );
		$wpdb->query( "INSERT INTO {$no_key} (id, v) VALUES (1, 'a')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$no_key} SET v = 'b'" );
		$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'value 3', 'three')" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertSame( array( '{"id":"3"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_rows_without_an_after_hash_are_kept_when_the_memory_guard_stops_the_after_images() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'guard', 3 );
		$at_close   = false;
		$limits     = new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () use ( &$at_close ) {
				return $at_close ? Recording_Limits::memory_threshold( 1073741824 ) : 0;
			},
			static function () {
				return '1G';
			}
		);

		$journal  = new Journal( $wpdb );
		$recorder = $this->started_recorder( $limits );
		$wpdb->query( "UPDATE {$table_name} SET v = v" );
		// Once the rows are in the journal, so that only the after-images meet the guard.
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal, &$at_close ) {
				if ( 0 === strpos( $query, 'INSERT INTO ' ) && false !== strpos( $query, $journal->rows_table() ) ) {
					$at_close = true;
				}
				return $query;
			}
		);
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( 'size_limit', $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 3, $rows, 'Rows the after-images never read have no hash and are never dropped.' );
		$this->assertSame( array( null, null, null ), array_column( $rows, 'after_hash' ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_rows_are_kept_when_the_session_changed_and_no_after_image_is_read() {
		global $wpdb;
		$table_name    = $this->create_numbered_table( 'session', 2 );
		$database_name = $this->create_other_database();

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = v" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->select( $database_name );
		$recorder->close();
		$wpdb->select( DB_NAME );

		$entry = $this->only_entry();
		$this->assertContains( 'other_connection', $this->reasons_of( $entry ) );
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_rows_are_kept_after_recording_error() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'error', 2 );
		$journal    = new Journal( $wpdb );
		$recorder   = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = v" );
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal ) {
				return false !== strpos( $query, $journal->entries_table() ) && 0 === strpos( $query, 'UPDATE' ) && false === strpos( $query, 'finished_at' ) ? 'SELECT broken FROM nowhere' : $query;
			}
		);
		$wpdb->query( "ALTER TABLE {$table_name} COMMENT = 'x'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertContains( 'recording_error', $this->reasons_of( $entry ) );
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ) );
	}

	public function test_counts_are_read_from_the_journal_after_the_drops_when_the_closer_rolled_back_a_transaction_it_did_not_see() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'recount', 600 );

		$recorder = $this->started_recorder();
		// 600 rows read, of which a full batch of 500 is written while autocommit is on; the other 100 stay held.
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = IF(id = 1, 'one', v)" ) );
		$wpdb->get_var( 'SELECT 1' );
		mysqli_autocommit( $wpdb->dbh, false );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();
		mysqli_autocommit( $wpdb->dbh, true );

		$entry = $this->only_entry();
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array( '{"id":"1"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_a_drop_that_removes_fewer_journal_rows_than_it_names_gives_recording_error() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'short', 3 );
		$journal    = new Journal( $wpdb );
		$other      = $this->second_connection();
		$done       = false;

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'value 3', 'three')" );
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal, $other, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'DELETE FROM ' ) && false !== strpos( $query, $journal->rows_table() ) ) {
					$done = true;
					$other->query( 'DELETE FROM `' . $journal->rows_table() . '` WHERE seq = 1' );
				}
				return $query;
			}
		);
		$recorder->close();

		$this->assertTrue( $done, 'Fixture: the unchanged rows are dropped with a DELETE.' );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( 'recording_error', $this->reasons_of( $entry ) );
		$this->assert_counts_match_the_journal( $entry );
		$this->assertSame( array( '{"id":"3"} U' ), $this->keys_and_operations( $entry['id'] ), 'The other connection removed seq 1 and the drop removed seq 2; the changed row stays.' );
	}

	public function test_unchanged_rows_whose_drop_fails_stay_in_the_journal() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'drop_fails', 3 );
		$journal    = new Journal( $wpdb );
		$failed     = false;

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'value 3', 'three')" );
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal, &$failed ) {
				if ( 0 === strpos( $query, 'DELETE FROM ' ) && false !== strpos( $query, $journal->rows_table() ) ) {
					$failed = true;
					return 'SELECT broken FROM nowhere';
				}
				return $query;
			}
		);
		$recorder->close();

		$this->assertTrue( $failed, 'Fixture: the unchanged rows are dropped with a DELETE.' );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( 'recording_error', $this->reasons_of( $entry ) );
		// docs/limitations.md "Privacy": an entry whose unchanged rows could not be deleted keeps them.
		$this->assertSame( array( '{"id":"1"} U', '{"id":"2"} U', '{"id":"3"} U' ), $this->keys_and_operations( $entry['id'] ) );
		$this->assertNotNull( $this->journal_rows( $entry['id'] )[0]['before'], 'The kept row is a full copy of the row read.' );
	}

	public function test_the_hash_of_a_before_image_equals_the_hash_of_its_decoded_before_data() {
		global $wpdb;
		$table_name = $this->create_table( 'hash', 'id int NOT NULL, b varbinary(16) NULL, e varchar(8) NULL, n varchar(8) NULL, t varchar(8) COLLATE utf8mb4_general_ci NULL, f float NULL, d double NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, b, e, n, t, f, d) VALUES (1, X'00FFC3', '', NULL, 'Ab ', 0.1, 1e300)" ), $wpdb->last_error );

		$journal = new Journal( $wpdb );
		$queries = new Package_Queries( $wpdb, $journal );
		$images  = new Before_Image( $wpdb, $journal, $queries, new Recording_Limits() );
		$details = ( new Table_Details( $wpdb, $queries ) )->of( $table_name, DB_NAME, 0 );
		$images->read(
			null,
			Statement::quote_identifier( $table_name ),
			$details,
			'U',
			false,
			static function () {
			}
		);
		$images->write_held( 999999 );

		$written = $images->written_rows();
		$this->assertCount( 1, $written );
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT before_data FROM ' . Statement::quote_identifier( $journal->rows_table() ) . ' WHERE entry_id = %d', 999999 ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( bin2hex( Row_Image::after_hash( Row_Image::decode_before_data( $rows[0] ) ) ), bin2hex( reset( $written )[3] ) );
	}
}
