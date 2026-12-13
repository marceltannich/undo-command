<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recording_Limits;

/**
 * Journal rows are held across statements and written in batches of up to
 * 500 rows or 4 MB: before a statement that may open a transaction, when a
 * batch is full, and at close.
 */
class Journal_Batches_Test extends Recording_Test_Case {

	private function committed_journal_row_count( \mysqli $connection ) {
		global $wpdb;

		$result = $connection->query( 'SELECT COUNT(*) FROM `' . ( new Journal( $wpdb ) )->rows_table() . '`' );
		$this->assertNotFalse( $result, $connection->error );
		return (int) $result->fetch_row()[0];
	}

	private function count_journal_row_inserts( array &$inserts ) {
		global $wpdb;

		// The journal qualifies its tables with the database name.
		$rows_table = '`' . ( new Journal( $wpdb ) )->rows_table() . '` (entry_id';
		$this->add_probe(
			function ( $query ) use ( &$inserts, $rows_table ) {
				if ( 0 === strpos( $query, 'INSERT INTO ' ) && false !== strpos( $query, $rows_table ) ) {
					$inserts[] = substr_count( $query, '), (' ) + 1;
				}
				return $query;
			}
		);
	}

	private function change_row( $table_name, $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test table name from create_table().
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( 'UPDATE `' . $table_name . "` SET v = 'changed' WHERE id = %d", $id ) ) );
	}

	public function provide_statements_that_may_open_a_transaction() {
		return array(
			'START TRANSACTION'     => array( 'START TRANSACTION' ),
			'BEGIN'                 => array( 'BEGIN' ),
			'autocommit off'        => array( 'SET autocommit = 0' ),
			'state becomes unknown' => array( 'LOCK TABLES {table} WRITE' ),
		);
	}

	/**
	 * @dataProvider provide_statements_that_may_open_a_transaction
	 */
	public function test_a_statement_that_may_open_a_transaction_writes_the_held_rows_first( $opening_statement ) {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'batch_tx', 3 );
		$observer   = $this->second_connection();
		$this->started_recorder();

		$this->change_row( $table_name, 1 );
		$this->change_row( $table_name, 2 );
		$this->assertSame( 0, $this->committed_journal_row_count( $observer ), 'Rows are held across statements.' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test statement with a quoted test table.
		$wpdb->query( str_replace( '{table}', $table_name, $opening_statement ) );
		$this->assertSame( 2, $this->committed_journal_row_count( $observer ), 'The held rows are committed before the statement runs.' );

		$this->change_row( $table_name, 3 );
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'UNLOCK TABLES' );
		$wpdb->query( 'SET autocommit = 1' );
		$recorder = end( $this->recorders );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'] );
		$this->assertSame( array( '{"id":"1"}', '{"id":"2"}' ), array_column( $this->journal_rows( $entry['id'] ), 'pk_json' ) );
		$observer->close();
	}

	public function test_rows_held_at_close_are_written_and_the_entry_is_ready() {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'batch_close', 3 );
		$observer   = $this->second_connection();
		$recorder   = $this->started_recorder();

		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->change_row( $table_name, $id );
		}
		$this->assertSame( 0, $this->committed_journal_row_count( $observer ), 'The rows are still held before close.' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'ready', $entry['status'] );
		$this->assertSame( '3', (string) $entry['row_count'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( array( '{"id":"1"}', '{"id":"2"}', '{"id":"3"}' ), array_column( $rows, 'pk_json' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( 'U', $row['operation'] );
			$this->assertNotNull( $row['after_hash'] );
		}
		$observer->close();
	}

	public function test_an_entry_of_more_than_500_rows_is_written_in_batches_with_every_row() {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'batch_many', 1201 );
		$inserts    = array();
		$this->count_journal_row_inserts( $inserts );
		$observer = $this->second_connection();
		$recorder = $this->started_recorder();

		for ( $id = 1; $id <= 1201; ++$id ) {
			$this->change_row( $table_name, $id );
			if ( 499 === $id ) {
				$this->assertSame( 0, $this->committed_journal_row_count( $observer ) );
			}
		}
		$this->assertSame( 1000, $this->committed_journal_row_count( $observer ), 'Two full batches are written while the command runs.' );
		$recorder->close();

		$this->assertSame( array( 500, 500, 201 ), $inserts );
		$entry = $this->only_entry();
		$this->assertSame( 'ready', $entry['status'] );
		$this->assertSame( '1201', (string) $entry['row_count'] );
		$keys = array_column( $this->journal_rows( $entry['id'] ), 'pk_json' );
		$this->assertCount( 1201, $keys );
		for ( $id = 1; $id <= 1201; ++$id ) {
			$this->assertContains( '{"id":"' . $id . '"}', $keys );
		}
		$observer->close();
	}

	public function test_the_memory_guard_stops_recording_while_rows_are_held() {
		global $wpdb;

		$table_name   = $this->create_numbered_table( 'batch_memory', 3 );
		$memory_usage = 0;
		$inserts      = array();
		$this->count_journal_row_inserts( $inserts );
		$recorder = $this->started_recorder(
			new Recording_Limits(
				Recording_Limits::SIZE_LIMIT,
				static function () use ( &$memory_usage ) {
					return $memory_usage;
				},
				static function () {
					return '128M';
				}
			)
		);

		$this->change_row( $table_name, 1 );
		$memory_usage = 97 * 1024 * 1024;
		$this->change_row( $table_name, 2 );
		$this->change_row( $table_name, 3 );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'] );
		$this->assertSame( array( 'size_limit' ), $this->reasons_of( $entry ) );
		$this->assertSame( array( Recording_Limits::MEMORY_WARNING ), $this->output_of_kind( 'warning' ) );
		$this->assertSame( array(), $inserts, 'The held rows are dropped, never written.' );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertSame( array( 'changed', 'changed', 'changed' ), array_column( $this->rows_of( $table_name ), 'v' ), 'The command runs as without the package.' );
	}

	public function test_a_memory_stop_partway_keeps_the_full_batches_written_and_drops_the_held_rest() {
		$table_name   = $this->create_numbered_table( 'batch_partway', 1200 );
		$memory_usage = 0;
		$inserts      = array();
		$this->count_journal_row_inserts( $inserts );
		$recorder = $this->started_recorder(
			new Recording_Limits(
				Recording_Limits::SIZE_LIMIT,
				static function () use ( &$memory_usage ) {
					return $memory_usage;
				},
				static function () {
					return '128M';
				}
			)
		);

		for ( $id = 1; $id <= 1100; ++$id ) {
			$this->change_row( $table_name, $id );
		}
		$memory_usage = 97 * 1024 * 1024;
		for ( $id = 1101; $id <= 1200; ++$id ) {
			$this->change_row( $table_name, $id );
		}
		$memory_usage = 0;
		$recorder->close();

		$this->assertSame( array( 500, 500 ), $inserts, 'Two full batches were written before the stop; the 100 held rows are dropped.' );
		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'] );
		$this->assertSame( array( 'size_limit' ), $this->reasons_of( $entry ) );
		$this->assertSame( '1000', (string) $entry['row_count'] );
		$keys = array_column( $this->journal_rows( $entry['id'] ), 'pk_json' );
		$this->assertSame( '{"id":"1"}', $keys[0] );
		$this->assertSame( '{"id":"1000"}', $keys[999] );
		$this->assertCount( 1000, $keys );
		$this->assertCount(
			1200,
			array_filter(
				array_column( $this->rows_of( $table_name ), 'v' ),
				static function ( $value ) {
					return 'changed' === $value;
				}
			),
			'The command runs as without the package.'
		);
	}
}
