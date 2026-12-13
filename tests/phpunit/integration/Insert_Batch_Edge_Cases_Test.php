<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions -- Test statements on test tables named by the test itself, and session changes past the filter.

/**
 * Edge cases of inserts, upserts and the journal batches: an entry
 * that closes `ready` must hold every row the command changed, exactly once,
 * keyed as the server prints the key.
 */
final class Insert_Batch_Edge_Cases_Test extends Recording_Test_Case {

	public function tear_down() {
		global $wpdb;
		mysqli_autocommit( $wpdb->dbh, true );
		parent::tear_down();
	}

	private function pk_jsons( $entry ) {
		return array_column( $this->journal_rows( $entry['id'] ), 'pk_json' );
	}

	public function provide_committed_writes() {
		return array(
			'update' => array( 'UPDATE {table} SET v = \'changed\' WHERE id = 1', '{"id":"1"}' ),
			'insert' => array( 'INSERT INTO {table} (id, v) VALUES (5, \'new\')', '{"id":"5"}' ),
		);
	}

	/**
	 * A write that committed under autocommit is held in memory. Then the
	 * command turns autocommit off past the filter (mysqli_autocommit() on
	 * wpdb's connection). The closer finds autocommit off, sends ROLLBACK and
	 * drops every held row, also the committed one. The entry must then not
	 * claim to be complete: an undo of a `ready` entry without the row leaves
	 * the committed change in place.
	 *
	 * @dataProvider provide_committed_writes
	 */
	public function test_a_committed_write_held_in_memory_is_never_dropped_from_a_ready_entry_when_autocommit_goes_off_past_the_filter( $statement, $expected_key ) {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'held_ac', 2 );
		$observer   = $this->second_connection();
		$recorder   = $this->started_recorder();

		$this->assertSame( 1, $wpdb->query( str_replace( '{table}', $table_name, $statement ) ) );
		// The write is committed: another connection sees it.
		$committed = $observer->query( "SELECT COUNT(*) FROM `{$table_name}` WHERE v IN ('changed', 'new')" )->fetch_row()[0];
		$this->assertSame( '1', (string) $committed );
		// A read settles the write: its counts are checked and its row is held.
		$wpdb->get_var( 'SELECT 1' );

		mysqli_autocommit( $wpdb->dbh, false );
		$recorder->close();
		mysqli_autocommit( $wpdb->dbh, true );

		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'], 'The closer found autocommit off without a transaction it saw.' );
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		if ( 'ready' === $entry['status'] ) {
			$this->assertContains( $expected_key, $this->pk_jsons( $entry ), 'The entry is ready but lacks the row of a committed write: an undo would leave the change in place.' );
		}
		$this->assertSame( '1', (string) $observer->query( "SELECT COUNT(*) FROM `{$table_name}` WHERE v IN ('changed', 'new')" )->fetch_row()[0], 'The write stays committed.' );
		$observer->close();
	}

	/**
	 * The same with a full batch already written: 500 rows reach the
	 * journal, the rest are held and dropped. A `ready` entry would restore
	 * part of the command.
	 */
	public function test_a_ready_entry_holds_every_committed_row_when_autocommit_goes_off_past_the_filter_after_a_full_batch() {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'held_ac_batch', 510 );
		$recorder   = $this->started_recorder();
		for ( $id = 1; $id <= 510; ++$id ) {
			$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET v = 'changed' WHERE id = %d", $id ) ) );
		}
		$wpdb->get_var( 'SELECT 1' );
		mysqli_autocommit( $wpdb->dbh, false );
		$recorder->close();
		mysqli_autocommit( $wpdb->dbh, true );

		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'], 'The closer found autocommit off without a transaction it saw.' );
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		if ( 'ready' === $entry['status'] ) {
			$this->assertCount( 510, $this->pk_jsons( $entry ), 'The entry is ready but lacks rows of committed writes.' );
		}
		$this->assertCount( 510, $wpdb->get_col( "SELECT id FROM {$table_name} WHERE v = 'changed'" ), 'The writes stay committed.' );
	}

	/**
	 * One committed update, then autocommit goes off past the filter and
	 * 500 more updates fill a batch, which is written into the transaction
	 * nobody commits. The closer's ROLLBACK removes the batch with the
	 * writes. The entry must not close `ready` with a row count that the
	 * journal does not hold, and without the committed update.
	 */
	public function test_a_batch_written_into_a_transaction_opened_past_the_filter_never_leaves_a_ready_entry_without_its_rows() {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'batch_in_tx', 501 );
		$recorder   = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'committed' WHERE id = 1" ) );
		$wpdb->get_var( 'SELECT 1' );
		mysqli_autocommit( $wpdb->dbh, false );
		for ( $id = 2; $id <= 501; ++$id ) {
			$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET v = 'rolled back' WHERE id = %d", $id ) ) );
		}
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();
		mysqli_autocommit( $wpdb->dbh, true );

		$this->assertSame( array( 'committed' ), $wpdb->get_col( "SELECT DISTINCT v FROM {$table_name} WHERE v <> CONCAT('value ', id)" ), 'Only the first update stays.' );
		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'], 'The closer found autocommit off without a transaction it saw.' );
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$journal_rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( (string) count( $journal_rows ), (string) $entry['row_count'], 'row_count counts rows the ROLLBACK took out of the journal.' );
		$this->assertSame( (string) array_sum( array_map( 'strlen', array_filter( array_column( $journal_rows, 'before_data' ) ) ) ), (string) $entry['byte_count'], 'byte_count counts rows the ROLLBACK took out of the journal.' );
		if ( 'ready' === $entry['status'] ) {
			$keys = $this->pk_jsons( $entry );
			$this->assertContains( '{"id":"1"}', $keys, 'The entry is ready but lacks the committed update.' );
		}
	}

	/**
	 * ZEROFILL integer keys print with leading zeros. The before-image of
	 * a later update keys the row as the server prints it; the insert's key
	 * must be byte-equal, or one row gets two journal rows (`I` and `U`) and
	 * an undo deletes the row and also tries to restore it.
	 */
	public function test_an_insert_then_an_update_of_one_row_with_a_zerofill_key_gives_one_journal_row() {
		global $wpdb;

		$table_name = $this->create_table( 'zerofill', 'id int(5) unsigned zerofill NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$printed    = null;
		$recorder   = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (42, 'new')" ) );
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 42" ) );
		$recorder->close();
		$printed = $wpdb->get_var( "SELECT id FROM {$table_name}" );

		$entry = $this->only_entry();
		if ( 'ready' === $entry['status'] ) {
			$rows = $this->journal_rows( $entry['id'] );
			$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ), 'One row inserted and updated by the command is one journal row.' );
			$this->assertSame( array( '{"id":"' . $printed . '"}' ), array_column( $rows, 'pk_json' ), 'The key is the text the server returns.' );
		}
	}

	public function test_an_auto_increment_insert_then_an_update_of_one_row_with_a_zerofill_key_gives_one_journal_row() {
		global $wpdb;

		$table_name = $this->create_table( 'zerofill_ai', 'id int(5) unsigned zerofill NOT NULL AUTO_INCREMENT, v varchar(16) NULL, PRIMARY KEY (id)' );
		$recorder   = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('new')" ) );
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE v = 'new'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( 'ready' === $entry['status'] ) {
			$this->assertSame( array( 'I' ), array_column( $this->journal_rows( $entry['id'] ), 'operation' ), 'One row inserted and updated by the command is one journal row.' );
		}
	}

	/**
	 * A delete and an insert of the same key must end as one `U` row with
	 * the deleted row. With the keys in two spellings the entry holds `U`
	 * for the old row and `I` for the new one, and an undo would delete the
	 * row that existed before the command.
	 */
	public function test_a_delete_then_an_insert_of_one_zerofill_key_ends_as_one_update_row() {
		global $wpdb;

		$table_name = $this->create_table( 'zerofill_di', 'id int(5) unsigned zerofill NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (42, 'old')" ) );
		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "DELETE FROM {$table_name} WHERE id = 42" ) );
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (42, 'new')" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( 'ready' === $entry['status'] ) {
			$rows = $this->journal_rows( $entry['id'] );
			$this->assertSame( array( 'U' ), array_column( $rows, 'operation' ), 'The row existed before and exists after: one U row, never an I row that an undo would delete.' );
			$this->assertSame( 'old', $rows[0]['before']['v'] );
		}
	}

	/**
	 * An upsert that renames the row it found (a unique VARCHAR changes in
	 * ON DUPLICATE KEY UPDATE) is recorded by its primary key with the
	 * whole row from before, so an undo can give the old name back.
	 */
	public function test_an_upsert_that_renames_the_row_it_found_keeps_the_old_name_in_its_before_image() {
		global $wpdb;

		$table_name = $this->create_table( 'rename', 'id bigint unsigned NOT NULL AUTO_INCREMENT, name varchar(32) NOT NULL, v varchar(16) NULL, PRIMARY KEY (id), UNIQUE KEY name (name)' );
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (name, v) VALUES ('a', 'x')" ) );
		$recorder = $this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "INSERT INTO {$table_name} (name, v) VALUES ('a', 'y') ON DUPLICATE KEY UPDATE name = 'b', v = VALUES(v)" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'ready', $entry['status'], implode( ',', $this->reasons_of( $entry ) ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( array( 'U' ), array_column( $rows, 'operation' ) );
		$this->assertSame( '{"id":"1"}', $rows[0]['pk_json'] );
		$this->assertSame( array( 'a', 'x' ), array( $rows[0]['before']['name'], $rows[0]['before']['v'] ) );
		$this->assertSame( array( 'b', 'y' ), array( $this->rows_of( $table_name )[0]['name'], $this->rows_of( $table_name )[0]['v'] ) );
	}

	/**
	 * An insert is settled in the filter of the next statement. When that
	 * statement opens a transaction, the insert's row must still be held
	 * and written first, so that it commits on its own and survives the
	 * command's ROLLBACK.
	 */
	public function test_an_insert_settled_by_start_transaction_keeps_its_row_after_the_command_rolls_back() {
		global $wpdb;

		$table_name = $this->create_table( 'settle_tx', 'id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(16) NULL, PRIMARY KEY (id)' );
		$observer   = $this->second_connection();
		$recorder   = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('new')" ) );
		$inserted_id = (string) $wpdb->insert_id;
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'in tx'" );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'partial', $entry['status'] );
		$this->assertSame( array( '{"id":"' . $inserted_id . '"}' ), $this->pk_jsons( $entry ) );
		$this->assertSame( 'I', $this->journal_rows( $entry['id'] )[0]['operation'] );
		$observer->close();
	}

	/**
	 * A row the command inserted that reached the journal in a full batch,
	 * then deleted by a recorded DELETE, is dropped: no journal row, not
	 * counted, entry `ready`.
	 */
	public function test_an_inserted_row_written_in_a_batch_and_deleted_later_is_dropped_from_the_journal() {
		global $wpdb;

		$table_name = $this->create_numbered_table( 'drop_written', 500 );
		$observer   = $this->second_connection();
		$recorder   = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (9000, 'new')" ) );
		for ( $id = 1; $id <= 500; ++$id ) {
			$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET v = 'changed' WHERE id = %d", $id ) ) );
		}
		$written = (int) $observer->query( 'SELECT COUNT(*) FROM `' . ( new \Tannich\Undo_Command\Journal( $wpdb ) )->rows_table() . "` WHERE pk_json = '{\"id\":\"9000\"}'" )->fetch_row()[0];
		$this->assertSame( 1, $written, 'The inserted row reached the journal in the first batch.' );
		$this->assertSame( 1, $wpdb->query( "DELETE FROM {$table_name} WHERE id = 9000" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( 'ready', $entry['status'], implode( ',', $this->reasons_of( $entry ) ) );
		$this->assertSame( '500', (string) $entry['row_count'] );
		$this->assertNotContains( '{"id":"9000"}', $this->pk_jsons( $entry ) );
		$this->assertCount( 500, $this->pk_jsons( $entry ) );
		$observer->close();
	}
}
