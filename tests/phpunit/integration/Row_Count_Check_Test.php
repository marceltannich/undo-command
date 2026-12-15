<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on tables named by the test itself or by the journal.

/**
 * Step 1 of docs/design.md "Order of checks": a `ready` entry whose journal
 * rows are not exactly its `row_count` is refused with exit code 1, before
 * the later-entry check, and nothing is written.
 */
final class Row_Count_Check_Test extends Recording_Test_Case {

	private function record( callable $writes ) {
		$recorder = $this->started_recorder();
		$writes();
		$this->stop_recorder( $recorder );
		$entries = $this->entries();
		return (int) end( $entries )['id'];
	}

	private function revert( $entry_id, $dry_run = false ) {
		global $wpdb;

		$this->output = array();
		return ( new Restorer( $wpdb, $this->collector() ) )->revert(
			$entry_id,
			$dry_run,
			static function () {
				return true;
			}
		);
	}

	private function rows_table() {
		global $wpdb;
		return Statement::quote_identifier( ( new Journal( $wpdb ) )->rows_table() );
	}

	private function checksums( array $table_names ) {
		global $wpdb;

		$journal     = new Journal( $wpdb );
		$table_names = array_merge( $table_names, array( $journal->entries_table(), $journal->rows_table() ) );
		return $wpdb->get_results( 'CHECKSUM TABLE ' . implode( ', ', array_map( array( Statement::class, 'quote_identifier' ), $table_names ) ), ARRAY_A );
	}

	private function entry_of( $entry_id ) {
		foreach ( $this->entries() as $entry ) {
			if ( (int) $entry['id'] === (int) $entry_id ) {
				return $entry;
			}
		}
		$this->fail( 'No entry ' . $entry_id );
	}

	private function diagnostics() {
		return print_r( $this->output, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
	}

	private function two_row_entry( $table_name ) {
		global $wpdb;
		return $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id IN (1, 2)" );
			}
		);
	}

	/**
	 * Adds a journal row that is valid on its own: the row with id 3 as it is now, operation `U`.
	 */
	private function add_journal_row_of_id_3( $entry_id, $table_name ) {
		global $wpdb;
		$row = $wpdb->get_row( "SELECT * FROM {$table_name} WHERE id = 3", ARRAY_A );
		$this->assertNotFalse(
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$this->rows_table()} (entry_id, seq, table_name, pk_json, operation, before_data, after_hash) VALUES (%d, 100, %s, %s, 'U', UNHEX(%s), UNHEX(%s))", $entry_id, $table_name, Row_Image::pk_json( $row, array( 'id' ) ), bin2hex( Row_Image::before_data( $row ) ), bin2hex( Row_Image::after_hash( $row ) ) ) ),
			$wpdb->last_error
		);
	}

	private function assert_refused_with_counts( $exit_code, $entry_id, $journal_rows, $row_count, array $checksums, $table_name ) {
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$errors = implode( "\n", $this->output_of_kind( 'error' ) );
		$this->assertStringContainsString( (string) $entry_id, $errors );
		$this->assertStringContainsString( sprintf( 'has %d row%s in the journal, but its row count is %d', $journal_rows, 1 === $journal_rows ? '' : 's', $row_count ), $errors );
		$this->assertStringContainsString( 'Nothing was changed.', $errors );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ), 'The revert wrote something.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}

	public function data_reverts() {
		return array(
			'revert'         => array( false, false ),
			'revert dry run' => array( false, true ),
			'last'           => array( true, false ),
			'last dry run'   => array( true, true ),
		);
	}

	/**
	 * @dataProvider data_reverts
	 */
	public function test_an_entry_whose_journal_rows_were_all_deleted_is_refused( $last, $dry_run ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'all_gone', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$this->assertSame( '2', (string) $this->entry_of( $entry_id )['row_count'] );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->rows_table()} WHERE entry_id = %d", $entry_id ) );
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $last ? null : $entry_id, $dry_run );

		$this->assert_refused_with_counts( $exit_code, $entry_id, 0, 2, $checksums, $table_name );
		if ( $last ) {
			$this->assertStringContainsString( "The most recent entry, {$entry_id}, has", implode( "\n", $this->output_of_kind( 'error' ) ) );
		}
	}

	public function test_an_entry_with_some_journal_rows_deleted_is_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'some_gone', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->rows_table()} WHERE entry_id = %d AND seq = 1", $entry_id ) );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assert_refused_with_counts( $this->revert( $entry_id ), $entry_id, 1, 2, $checksums, $table_name );
	}

	public function test_an_entry_with_an_extra_journal_row_is_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'extra', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$this->add_journal_row_of_id_3( $entry_id, $table_name );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assert_refused_with_counts( $this->revert( $entry_id ), $entry_id, 3, 2, $checksums, $table_name );
	}

	public function test_an_extra_journal_row_whose_key_a_later_entry_touched_is_refused_as_an_error_not_a_conflict() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'extra_later', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'later' WHERE id = 3" );
			}
		);
		$this->add_journal_row_of_id_3( $entry_id, $table_name );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assert_refused_with_counts( $this->revert( $entry_id ), $entry_id, 3, 2, $checksums, $table_name );
	}

	public function test_a_ready_entry_with_no_rows_and_row_count_zero_is_not_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'zero', 3 );
		$entry_id   = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'absent', 'present')" );
			}
		);
		$this->assertSame( '0', (string) $this->entry_of( $entry_id )['row_count'] );

		$this->assertSame( 0, $this->revert( null ), $this->diagnostics() );
		$this->assertSame( array( "Entry {$entry_id} had no rows to restore. It is marked undone." ), $this->output_of_kind( 'success' ) );
		$this->assertSame( Journal::STATUS_UNDONE, $this->entry_of( $entry_id )['status'] );
	}

	public function test_a_partial_entry_keeps_exit_code_3_whatever_its_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'partial', 3 );
		$entry_id   = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
				$wpdb->query( "ALTER TABLE {$table_name} COMMENT = 'x'" );
			}
		);
		$this->assertSame( Journal::STATUS_PARTIAL, $this->entry_of( $entry_id )['status'] );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->rows_table()} WHERE entry_id = %d", $entry_id ) );

		$this->assertSame( 3, $this->revert( $entry_id ), $this->diagnostics() );
	}

	public function test_a_recording_entry_with_deleted_journal_rows_keeps_exit_code_3() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'recording', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		// A killed command leaves its entry `recording`, with a row_count that is not final.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . " SET status = 'recording', finished_at = NULL WHERE id = %d", $entry_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->rows_table()} WHERE entry_id = %d AND seq = 1", $entry_id ) );

		$this->assertSame( 3, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertStringContainsString( 'still has status recording', implode( "\n", $this->output_of_kind( 'error' ) ) );
		$this->assertSame( 3, $this->revert( null, true ), $this->diagnostics() );
		$this->assertSame( Journal::STATUS_RECORDING, $this->entry_of( $entry_id )['status'] );
	}

	public function test_rows_deleted_between_the_count_and_the_row_checks_are_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'between', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$other      = $this->second_connection();
		$rows_table = $this->rows_table();
		$done       = false;
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $other, $rows_table, $entry_id, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'SELECT id, seq, table_name' ) ) {
					$done = true;
					$other->query( "DELETE FROM {$rows_table} WHERE entry_id = " . (int) $entry_id . ' AND seq = 1' );
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assertTrue( $done, 'Fixture: the row checks read the journal.' );
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertStringContainsString( 'its row count is 2', implode( "\n", $this->output_of_kind( 'error' ) ) );
		$this->assertSame( 'changed', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 2" ), 'The revert wrote a row.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}

	public function test_rows_deleted_before_the_transaction_reads_them_roll_the_restore_back() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'in_tx', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$other      = $this->second_connection();
		$rows_table = $this->rows_table();
		$done       = false;
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $other, $rows_table, $entry_id, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'START TRANSACTION' ) ) {
					$done = true;
					$other->query( "DELETE FROM {$rows_table} WHERE entry_id = " . (int) $entry_id . ' AND seq = 1' );
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assertTrue( $done, 'Fixture: the restore started its transaction.' );
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( array( 'changed', 'changed' ), $wpdb->get_col( "SELECT v FROM {$table_name} WHERE id IN (1, 2) ORDER BY id" ), 'The revert wrote a row.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}
}
