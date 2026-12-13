<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Retention;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses -- Journal tables and test tables named by the test itself, and second connections.

/**
 * Entries older than 30 days are deleted when a recorded command closes
 * (docs/design.md "Retention and limits"), against the real wpdb.
 */
final class Retention_Prune_Test extends Recording_Test_Case {

	private $open_connections = array();

	public function tear_down() {
		global $wpdb;
		foreach ( $this->open_connections as $connection ) {
			$connection->query( 'ROLLBACK' );
			$connection->close();
		}
		$this->open_connections = array();
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = DEFAULT' );
		parent::tear_down();
	}

	private function journal() {
		global $wpdb;
		return new Journal( $wpdb );
	}

	/**
	 * Writes an entry that started $days days ago, with $row_count rows, and returns its id.
	 */
	private function backdated_entry( $days, $status, $row_count = 2, $connection = null ) {
		global $wpdb;
		$journal    = $this->journal();
		$started_at = gmdate( 'Y-m-d H:i:s', time() - (int) round( $days * 86400 ) );
		$sql        = $wpdb->prepare( "INSERT INTO {$journal->entries_table()} (command, started_at, status, row_count) VALUES (%s, %s, %s, %d)", 'option update undo_example ' . $days, $started_at, $status, $row_count );
		if ( null === $connection ) {
			$wpdb->query( $sql );
			$entry_id = (int) $wpdb->insert_id;
		} else {
			$connection->query( $sql );
			$entry_id = (int) $connection->insert_id;
		}
		for ( $seq = 1; $seq <= $row_count; ++$seq ) {
			$row_sql = $wpdb->prepare( "INSERT INTO {$journal->rows_table()} (entry_id, seq, table_name, pk_json, operation) VALUES (%d, %d, %s, %s, 'U')", $entry_id, $seq, $wpdb->options, '{"option_id":"' . $seq . '"}' );
			if ( null === $connection ) {
				$wpdb->query( $row_sql );
			} else {
				$connection->query( $row_sql );
			}
		}
		return $entry_id;
	}

	private function entry_ids() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$this->journal()->entries_table()} ORDER BY id" ) );
	}

	private function row_entry_ids() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT entry_id FROM {$this->journal()->rows_table()} ORDER BY id" ) );
	}

	private function recorder_with( $retention ) {
		global $wpdb;
		$recorder = new Recorder( $wpdb, new Journal( $wpdb ), $this->collector(), null, $retention );
		$recorder->begin( 'eval ***' );
		$recorder->attach();
		$this->recorders[] = $recorder;
		return $recorder;
	}

	private function record_one_update( $recorder = null ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'prune' . count( $this->test_tables ), 1 );
		$recorder   = null === $recorder ? $this->started_recorder() : $recorder;
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
		$this->stop_recorder( $recorder );
		return $recorder->entry_id();
	}

	public function test_entries_older_than_30_days_and_their_rows_are_deleted_when_a_recorded_command_closes() {
		$ready     = $this->backdated_entry( 31, 'ready' );
		$partial   = $this->backdated_entry( 31, 'partial' );
		$recording = $this->backdated_entry( 31, 'recording' );
		$young     = $this->backdated_entry( 29, 'ready' );

		$new_entry = $this->record_one_update();

		$this->assertSame( array( $young, $new_entry ), $this->entry_ids() );
		$this->assertSame( array( $young, $young, $new_entry ), $this->row_entry_ids() );
		$this->assertNotContains( $ready, $this->row_entry_ids() );
		$this->assertNotContains( $partial, $this->row_entry_ids() );
		$this->assertNotContains( $recording, $this->row_entry_ids() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_rows_left_by_a_prune_that_failed_after_the_entries_delete_are_removed_by_the_next_prune_that_finds_expired_entries() {
		global $wpdb;
		$old = $this->backdated_entry( 31, 'ready' );
		$row = (int) $wpdb->get_var( "SELECT id FROM {$this->journal()->rows_table()} WHERE entry_id = {$old} ORDER BY id LIMIT 1" );
		// Another process holds a lock on one of the old rows, so the rows delete fails after the entries delete.
		$locker                   = $this->second_connection();
		$this->open_connections[] = $locker;
		$locker->query( 'START TRANSACTION' );
		$locker->query( "SELECT id FROM {$this->journal()->rows_table()} WHERE id = {$row} FOR UPDATE" );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );

		$first = $this->record_one_update();

		$this->assertSame( array( $first ), $this->entry_ids() );
		$this->assertSame( array( $old, $old, $first ), $this->row_entry_ids(), 'The rows of the deleted entry are left without an entry.' );
		$this->assertSame( array( sprintf( Retention::FAILURE_WARNING, 1205 ) ), $this->output_of_kind( 'warning' ) );
		$this->assertSame( 'ready', $this->entries()[0]['status'], 'The failure changed the entry.' );
		$this->assertSame( array( sprintf( 'Recorded as undo entry %d.', $first ) ), $this->output_of_kind( 'log' ) );

		$locker->query( 'ROLLBACK' );
		$this->output = array();
		// The sweep runs in a prune that finds expired entries.
		$this->backdated_entry( 31, 'ready', 0 );
		$second = $this->record_one_update();

		$this->assertSame( array( $first, $second ), $this->entry_ids() );
		$this->assertSame( array( $first, $second ), $this->row_entry_ids() );
	}

	public function test_rows_without_an_entry_above_a_kept_entry_are_removed() {
		global $wpdb;
		$kept  = $this->backdated_entry( 29, 'ready' );
		$gone  = $this->backdated_entry( 31, 'ready' );
		$newer = $this->backdated_entry( 1, 'ready', 1 );
		// Rows whose entry is gone, as an interrupted prune or a deleted entry of a dead process leaves them.
		$wpdb->query( "DELETE FROM {$this->journal()->entries_table()} WHERE id = {$gone}" );
		$this->assertSame( array( $kept, $kept, $gone, $gone, $newer ), $this->row_entry_ids() );
		// The sweep runs in a prune that finds expired entries.
		$this->backdated_entry( 31, 'ready', 0 );

		$new_entry = $this->record_one_update();

		$this->assertSame( array( $kept, $newer, $new_entry ), $this->entry_ids() );
		$this->assertSame( array( $kept, $kept, $newer, $new_entry ), $this->row_entry_ids() );
	}

	public function test_a_close_with_nothing_expired_sends_no_sweep_query() {
		global $wpdb;
		$kept = $this->backdated_entry( 29, 'ready' );
		$gone = $this->backdated_entry( 1, 'ready' );
		$wpdb->query( "DELETE FROM {$this->journal()->entries_table()} WHERE id = {$gone}" );
		$sweeps = array();
		$this->add_probe(
			static function ( $query ) use ( &$sweeps ) {
				if ( false !== strpos( $query, 'NOT EXISTS' ) ) {
					$sweeps[] = $query;
				}
				return $query;
			}
		);

		$new_entry = $this->record_one_update();

		$this->assertSame( array(), $sweeps );
		$this->assertSame( array( $kept, $new_entry ), $this->entry_ids() );
		$this->assertSame( array( $kept, $kept, $gone, $gone, $new_entry ), $this->row_entry_ids(), 'Rows without an entry wait for a prune that finds expired entries.' );
	}

	public function test_with_lower_caps_a_backlog_takes_two_closes() {
		$old = array();
		for ( $count = 0; $count < 4; ++$count ) {
			$old[] = $this->backdated_entry( 40, 'ready', 2 );
		}

		$first = $this->record_one_update( $this->recorder_with( new Retention( 2, 100 ) ) );

		$this->assertSame( array( $old[2], $old[3], $first ), $this->entry_ids() );

		$second = $this->record_one_update( $this->recorder_with( new Retention( 2, 100 ) ) );

		$this->assertSame( array( $first, $second ), $this->entry_ids() );
		$this->assertSame( array( $first, $second ), $this->row_entry_ids() );
	}

	public function test_no_prune_when_the_command_leaves_a_transaction_open() {
		global $wpdb;
		$old        = $this->backdated_entry( 31, 'ready' );
		$table_name = $this->create_numbered_table( 'open', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'committed' WHERE id = 1" );
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'open' WHERE id = 1" );
		$recorder->close();

		$this->assertContains( $old, $this->entry_ids() );
	}

	public function test_no_prune_when_the_command_turns_autocommit_off() {
		global $wpdb;
		$old        = $this->backdated_entry( 31, 'ready' );
		$table_name = $this->create_numbered_table( 'autocommit', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'committed' WHERE id = 1" );
		$wpdb->query( 'SET autocommit = 0' );
		$recorder->close();

		$this->assertContains( $old, $this->entry_ids() );
	}

	public function test_no_prune_query_runs_before_the_closing_write() {
		$this->backdated_entry( 31, 'ready' );
		$sent = array();
		$this->add_probe(
			static function ( $query ) use ( &$sent ) {
				$sent[] = $query;
				return $query;
			}
		);

		$this->record_one_update();

		$closing_write = null;
		$first_prune   = null;
		foreach ( $sent as $index => $query ) {
			if ( null === $closing_write && false !== strpos( $query, 'SET finished_at' ) ) {
				$closing_write = $index;
			}
			if ( null === $first_prune && 0 === strpos( $query, 'SELECT id FROM' ) && false !== strpos( $query, 'started_at <' ) ) {
				$first_prune = $index;
			}
		}
		$this->assertNotNull( $closing_write );
		$this->assertNotNull( $first_prune );
		$this->assertGreaterThan( $closing_write, $first_prune );
	}

	public function test_no_prune_in_a_process_that_created_no_entry() {
		global $wpdb;
		$old = $this->backdated_entry( 31, 'ready' );

		$recorder = $this->started_recorder();
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertSame( array( $old ), $this->entry_ids() );
	}

	public function test_a_second_process_with_an_open_transaction_is_never_blocked_or_touched() {
		global $wpdb;
		$old                      = $this->backdated_entry( 31, 'ready' );
		$writer                   = $this->second_connection();
		$this->open_connections[] = $writer;
		$writer->query( 'START TRANSACTION' );
		$theirs = $this->backdated_entry( 0, 'recording', 3, $writer );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 2' );

		$ours = $this->record_one_update();

		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertNotContains( $old, $this->entry_ids() );
		$writer->query( 'COMMIT' );
		$this->assertSame( array( $theirs, $ours ), $this->entry_ids() );
		$this->assertSame( array( $theirs, $theirs, $theirs, $ours ), $this->row_entry_ids() );
	}

	public function test_the_prune_leaves_the_query_count_and_log_as_the_command_left_them() {
		global $wpdb;
		$this->backdated_entry( 31, 'ready' );
		$table_name = $this->create_numbered_table( 'count', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
		$num_queries = $wpdb->num_queries;
		$logged      = is_array( $wpdb->queries ) ? count( $wpdb->queries ) : null;
		$recorder->close();

		$this->assertSame( $num_queries, $wpdb->num_queries );
		$this->assertSame( $logged, is_array( $wpdb->queries ) ? count( $wpdb->queries ) : null );
		$this->assertSame( array( $recorder->entry_id() ), $this->entry_ids(), 'Fixture: the prune ran.' );
	}
}
