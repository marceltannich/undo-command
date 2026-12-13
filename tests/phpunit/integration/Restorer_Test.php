<?php

namespace Tannich\Undo_Command\Tests\Integration;

use RuntimeException;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Reader;
use Tannich\Undo_Command\Package_Queries;
use Tannich\Undo_Command\Restore_Plan;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test statements on test tables named by the test itself.

/**
 * wp undo revert against the real wpdb: what is restored, what refuses, and
 * that every refusal, conflict and failed verification leaves every table
 * as it was. Entries are recorded by a real recorder, as in the other
 * recording tests; some journal rows are then changed by hand to reach the
 * refusals that a real command cannot produce.
 */
final class Restorer_Test extends Recording_Test_Case {

	private $time_zone_before;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->time_zone_before = $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $this->time_zone_before ) );
		parent::tear_down();
	}

	private function record( callable $writes ) {
		$recorder = $this->started_recorder();
		$writes();
		$this->stop_recorder( $recorder );
		$entries = $this->entries();
		return (int) end( $entries )['id'];
	}

	private function revert( $entry_id, $dry_run = false, $confirm = null ) {
		global $wpdb;

		$this->output = array();
		return ( new Restorer( $wpdb, $this->collector() ) )->revert(
			$entry_id,
			$dry_run,
			null === $confirm ? static function () {
				return true;
			} : $confirm
		);
	}

	private function checksums( array $table_names ) {
		global $wpdb;

		$journal     = new Journal( $wpdb );
		$table_names = array_merge( $table_names, array( $journal->entries_table(), $journal->rows_table() ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted by the helper.
		return $wpdb->get_results( 'CHECKSUM TABLE ' . implode( ', ', array_map( array( Statement::class, 'quote_identifier' ), $table_names ) ), ARRAY_A );
	}

	private function status_of( $entry_id ) {
		foreach ( $this->entries() as $entry ) {
			if ( (int) $entry['id'] === (int) $entry_id ) {
				return $entry;
			}
		}
		$this->fail( 'No entry ' . $entry_id );
	}

	private function change_journal_row( $entry_id, $seq, $assignment, array $values = array() ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The assignment brings its own placeholders.
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "UPDATE {$this->journal_rows_table()} SET {$assignment} WHERE entry_id = %d AND seq = %d", ...array_merge( $values, array( $entry_id, $seq ) ) ) ), $wpdb->last_error );
		$this->assertSame( 1, $wpdb->rows_affected );
	}

	private function joined_output() {
		return implode( "\n", array_column( $this->output, 1 ) );
	}

	public function test_an_update_a_delete_and_an_insert_are_restored_and_the_entry_is_undone() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'all', 3 );
		$before     = $this->rows_of( $table_name );

		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (9, 'new')" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );

		$this->assertSame( 0, $this->revert( $entry_id ) );

		$this->assertSame( $before, $this->rows_of( $table_name ) );
		$entry = $this->status_of( $entry_id );
		$this->assertSame( 'undone', $entry['status'] );
		$this->assertNull( $entry['undone_by'] );
		$this->assertCount( 1, $this->entries(), 'The revert is not recorded.' );
		$this->assertSame( array( "Restored 3 rows of entry {$entry_id}." ), $this->output_of_kind( 'success' ) );
	}

	public function test_rows_are_written_back_in_reverse_order_so_an_insert_then_update_restores() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'order', 2 );
		$before     = $this->rows_of( $table_name );

		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id = 1" );
				$wpdb->query( "UPDATE {$table_name} SET v = 'second' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'reused')" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );

		$this->assertSame( 0, $this->revert( $entry_id ) );

		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_a_row_changed_after_the_command_blocks_the_whole_revert_and_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'conflict', 3 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id IN (1, 2)" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET v = 'newer edit' WHERE id = 2" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (3, 'key reused')" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $entry_id ) );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
		$this->assertContains( "Conflict: {$table_name} {\"id\":\"2\"}: changed after the command.", $this->output_of_kind( 'warning' ) );
		$this->assertContains( "Conflict: {$table_name} {\"id\":\"3\"}: a row with this key was added after the command.", $this->output_of_kind( 'warning' ) );
		$this->assertSame( array( "Entry {$entry_id} was not restored: 2 recorded rows changed after the command. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_row_deleted_after_the_command_is_a_conflict() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'gone', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
			}
		);
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );

		$this->assertSame( 2, $this->revert( $entry_id ) );
		$this->assertContains( "Conflict: {$table_name} {\"id\":\"1\"}: deleted after the command.", $this->output_of_kind( 'warning' ) );
	}

	public function test_a_verification_mismatch_rolls_back_every_write_and_leaves_the_entry_ready() {
		global $wpdb;
		$table_name = $this->create_table( 'verify', 'id int unsigned NOT NULL, n int NOT NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, n) VALUES (1, 5), (2, 7)" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET n = n + 1" );
			}
		);
		// A before-image the column cannot hold: without strict mode the server
		// stores 0 and warns. Row 2 is restored first and must be rolled back too.
		$unfit_row = array(
			'id' => '1',
			'n'  => 'not a number',
		);
		$this->change_journal_row( $entry_id, 1, 'before_data = UNHEX(%s)', array( bin2hex( Row_Image::before_data( $unfit_row ) ) ) );
		$wpdb->query( "SET SESSION sql_mode = ''" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
		$this->assertContains( "Mismatch: {$table_name} {\"id\":\"1\"} does not match its recorded state after the restore.", $this->output_of_kind( 'warning' ) );
		$this->assertSame( array( "Entry {$entry_id} was not restored: 1 row did not match the recorded state after the restore. The transaction was rolled back. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	private function journal_rows_table() {
		global $wpdb;
		return Statement::quote_identifier( ( new Journal( $wpdb ) )->rows_table() );
	}

	public function test_a_write_by_another_connection_after_the_confirmation_gives_a_conflict_and_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'race', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
			}
		);
		$other      = $this->second_connection();

		$exit_code = $this->revert(
			$entry_id,
			false,
			function () use ( $other, $table_name ) {
				$this->assertTrue( $other->query( "UPDATE {$table_name} SET v = 'written while asking' WHERE id = 1" ) );
				return true;
			}
		);
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $exit_code );
		$this->assertSame( 'written while asking', $this->rows_of( $table_name )[0]['v'] );
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$other->close();
	}

	public function test_two_reverts_of_one_entry_restore_it_once() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'twice', 2 );
		$before     = $this->rows_of( $table_name );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$other_wpdb = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other_wpdb->set_prefix( $wpdb->base_prefix );
		$other_output = array();

		$exit_code = $this->revert(
			$entry_id,
			false,
			function () use ( $other_wpdb, $entry_id, &$other_output ) {
				$other_exit_code = ( new Restorer(
					$other_wpdb,
					static function ( $kind, $message ) use ( &$other_output ) {
						$other_output[] = array( $kind, $message );
					}
				) )->revert(
					$entry_id,
					false,
					static function () {
						return true;
					}
				);
				$this->assertSame( 0, $other_exit_code, print_r( $other_output, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
				return true;
			}
		);

		$this->assertSame( 1, $exit_code );
		$this->assertSame( array( "Entry {$entry_id} was already undone. Nothing was changed." ), $this->output_of_kind( 'error' ) );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
		$this->assertSame( 'undone', $this->status_of( $entry_id )['status'] );
		$other_wpdb->close();
	}

	public function test_dry_run_reports_the_rows_and_writes_nothing_not_even_to_the_journal() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dry', 3 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );

		$this->assertSame( 0, $this->revert( $entry_id, true ) );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame(
			array( "Entry {$entry_id}: eval ***", '2 rows to restore in 1 table, no conflicts:', "  {$table_name}: 1 to update back, 1 to insert again" ),
			$this->output_of_kind( 'log' )
		);
		$this->assertSame( array( 'Dry run: nothing was changed.' ), $this->output_of_kind( 'success' ) );
	}

	public function test_dry_run_of_an_entry_with_a_conflict_exits_two() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dryconflict', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET v = 'newer'" );

		$this->assertSame( 2, $this->revert( $entry_id, true ) );
	}

	public function test_a_declined_confirmation_writes_nothing() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'declined', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );

		// A declined prompt exits with 1, so that a script cannot take it for a restore.
		$this->assertSame(
			1,
			$this->revert(
				$entry_id,
				false,
				static function () {
					return false;
				}
			)
		);
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( 'The undo was not confirmed. Nothing was changed.' ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_partial_entry_is_refused_with_exit_code_three() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'partial', 3 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' LIMIT 1" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );

		$this->assertSame( 3, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Entry {$entry_id} is partial (limit): something the command did was not recorded, so it is never restored. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_an_entry_still_recording_is_refused_with_exit_code_three() {
		global $wpdb;
		$entry_id = ( new Journal( $wpdb ) )->create_entry(
			array(
				'blog_id'        => get_current_blog_id(),
				'wp_user'        => 0,
				'system_user'    => 'tester',
				'command'        => 'post delete 1',
				'started_at'     => gmdate( 'Y-m-d H:i:s' ),
				'reasons'        => array(),
				'excluded_count' => 0,
			)
		);

		$this->assertSame( 3, $this->revert( $entry_id ) );
		$this->assertStringContainsString( "Entry {$entry_id} still has status recording", $this->output_of_kind( 'error' )[0] );
	}

	public function test_last_takes_the_newest_entry_and_never_skips_to_an_older_ready_one() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'last', 3 );
		$this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'ready one' WHERE id = 1" );
			}
		);
		$partial_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'partial one' LIMIT 1" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );

		$this->assertSame( 3, $this->revert( null ) );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertStringStartsWith( "The most recent entry, {$partial_id}, is partial", $this->output_of_kind( 'error' )[0] );
	}

	public function test_an_unknown_entry_and_an_empty_journal_are_errors() {
		$this->assertSame( 1, $this->revert( 999 ) );
		$this->assertSame( array( 'Entry 999 does not exist. Nothing was changed.' ), $this->output_of_kind( 'error' ) );

		$this->assertSame( 1, $this->revert( null ) );
		$this->assertSame( array( 'This site has no undo entries. Nothing was changed.' ), $this->output_of_kind( 'error' ) );
	}

	public function test_an_undone_entry_is_refused_with_exit_code_one() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'again', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$this->assertSame( 0, $this->revert( $entry_id ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( array( "Entry {$entry_id} was already undone. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_later_entry_on_the_same_row_must_be_undone_first() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'chain', 2 );
		$before     = $this->rows_of( $table_name );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id = 1" );
			}
		);
		$second_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'second' WHERE id = 1" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $first_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Entry {$first_id} was not restored: entry {$second_id}, which is not undone, changed some of the same rows later. Undo entry {$second_id} first. Nothing was changed." ), $this->output_of_kind( 'error' ) );

		$this->assertSame( 0, $this->revert( $second_id ) );
		$this->assertSame( 0, $this->revert( $first_id ) );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_a_ready_entry_without_rows_is_marked_undone() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'empty', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (5, 'short-lived')" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 5" );
			}
		);
		$entry      = $this->status_of( $entry_id );
		$this->assertSame( 'ready', $entry['status'] );
		$this->assertSame( array(), $this->journal_rows( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ) );
		$this->assertSame( 'undone', $this->status_of( $entry_id )['status'] );
		$this->assertSame( array( "Entry {$entry_id} had no rows to restore. It is marked undone." ), $this->output_of_kind( 'success' ) );
	}

	public function test_binary_values_and_text_with_percent_quotes_and_backslashes_round_trip() {
		global $wpdb;
		$table_name = $this->create_table( 'bytes', 'id int unsigned NOT NULL, data blob NULL, t varchar(100) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, data, t) VALUES (1, UNHEX('FF00FE27255C80'), '100% ''quoted'' \\\\ back'), (2, UNHEX('C328'), NULL)" );
		$before = $this->rows_of( $table_name );

		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET data = UNHEX('00'), t = 'plain' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );

		$this->assertSame( 0, $this->revert( $entry_id ) );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_generated_columns_are_not_written_but_verified() {
		global $wpdb;
		$table_name = $this->create_table( 'generated', 'id int unsigned NOT NULL, v varchar(20) NOT NULL, g int AS (LENGTH(v)) STORED, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'abc'), (2, 'defgh')" );
		$before = $this->rows_of( $table_name );

		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'longer value' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);

		$this->assertSame( 0, $this->revert( $entry_id ), $this->joined_output() );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_timestamp_rows_are_read_and_written_in_utc_and_the_session_time_zone_is_set_back() {
		global $wpdb;
		$wpdb->query( "SET time_zone = '+00:00'" );
		$table_name = $this->create_table( 'stamp', 'id int unsigned NOT NULL, at timestamp NULL DEFAULT NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, at) VALUES (1, '2026-03-29 01:30:00')" );
		$before   = $this->rows_of( $table_name );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET at = '2026-06-01 12:00:00'" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
		$wpdb->query( "SET time_zone = '+05:00'" );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->joined_output() );

		$this->assertSame( '+05:00', $wpdb->get_var( 'SELECT @@SESSION.time_zone' ) );
		$wpdb->query( "SET time_zone = '+00:00'" );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_a_table_that_is_not_innodb_refuses_and_names_the_table() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'myisam', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
			}
		);
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$table_name} ENGINE=MyISAM" ) );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Table {$table_name} cannot be restored: it uses the storage engine MyISAM; only InnoDB tables are restored, because only they can roll back. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function data_triggers_the_restore_would_fire() {
		return array(
			'update trigger for an updated row'  => array( 'UPDATE', 'BEFORE UPDATE', 'update' ),
			'insert trigger for a deleted row'   => array( 'INSERT', 'BEFORE INSERT', 'delete' ),
			'delete trigger for an inserted row' => array( 'DELETE', 'BEFORE DELETE', 'insert' ),
		);
	}

	/**
	 * @dataProvider data_triggers_the_restore_would_fire
	 */
	public function test_a_trigger_added_after_the_command_refuses_the_revert( $event, $timing, $write ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'trig', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name, $write ) {
				if ( 'update' === $write ) {
					$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
				} elseif ( 'delete' === $write ) {
					$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
				} else {
					$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (7, 'new')" );
				}
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
		$this->assertNotFalse( $wpdb->query( "CREATE TRIGGER {$table_name}_t {$timing} ON {$table_name} FOR EACH ROW SET @undo_test_trigger = 1" ), $wpdb->last_error );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Table {$table_name} cannot be restored: it has an {$event} trigger, which the restore would fire. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_cascading_foreign_key_added_after_the_command_refuses_the_revert() {
		global $wpdb;
		$parent   = $this->create_numbered_table( 'parent', 2 );
		$entry_id = $this->record(
			function () use ( $wpdb, $parent ) {
				$wpdb->query( "INSERT INTO {$parent} (id, v) VALUES (7, 'new')" );
			}
		);
		$this->create_table( 'child', "id int unsigned NOT NULL, parent_id int unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (parent_id) REFERENCES {$parent} (id) ON DELETE CASCADE" );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( array( "Table {$parent} cannot be restored: a foreign key of another table cascades on DELETE of its rows, which the restore would fire. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_column_added_after_the_command_refuses_the_revert() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'column', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
			}
		);
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN extra int NULL" ) );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Table {$table_name} cannot be restored: its columns changed since the command. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function data_journal_rows_that_cannot_be_restored() {
		return array(
			'undecodable before-image'    => array( "before_data = UNHEX('00ff')", 'a recorded row cannot be decoded' ),
			'update without before-image' => array( 'before_data = NULL', 'a recorded row has no before-image' ),
			'update without after-hash'   => array( 'after_hash = NULL', 'a recorded row has no after-hash' ),
			'unknown operation'           => array( "operation = 'X'", 'a recorded row has the unknown operation X' ),
			'key of another primary key'  => array( "pk_json = '{\"other\":\"1\"}'", 'its primary key changed since the command' ),
		);
	}

	/**
	 * @dataProvider data_journal_rows_that_cannot_be_restored
	 */
	public function test_a_journal_row_that_cannot_be_restored_refuses_before_anything_is_written( $assignment, $reason ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'broken', 3 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$this->change_journal_row( $entry_id, 2, $assignment );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( array( "Table {$table_name} cannot be restored: {$reason}. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_row_whose_restore_statement_would_exceed_max_allowed_packet_refuses() {
		global $wpdb;
		$table_name = $this->create_table( 'packet', 'id int unsigned NOT NULL, t mediumtext NULL, PRIMARY KEY (id)' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, t) VALUES (1, %s)", str_repeat( 'x', 100000 ) ) );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET t = 'short'" );
			}
		);
		$journal  = new Journal( $wpdb );
		$plan     = new Restore_Plan(
			$wpdb,
			new Package_Queries( $wpdb, $journal ),
			array(
				'database_name'          => DB_NAME,
				'lower_case_table_names' => (int) $wpdb->get_var( 'SELECT @@lower_case_table_names' ),
				'character_set_results'  => 'utf8mb4',
				// Room for 150,000 bytes; the statement holds 200,000 bytes of hex.
				'max_allowed_packet'     => Journal::ROWS_STATEMENT_OVERHEAD_BYTES + 150000,
			)
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( "Table {$table_name} cannot be restored: a recorded row does not fit into one statement under the server's max_allowed_packet." );
		( new Journal_Reader( $wpdb, $journal ) )->each_batch( $entry_id, array( $plan, 'check' ) );
	}

	public function test_a_refused_session_sql_mode_refuses_before_anything_is_read_for_the_restore() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'mode', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$wpdb->query( "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'" );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertSame( array( 'The connection uses the SQL mode NO_BACKSLASH_ESCAPES, ANSI_QUOTES or ORACLE, under which wp undo does not restore rows. Nothing was changed.' ), $this->output_of_kind( 'error' ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id )['status'] );
	}

	public function test_a_connection_that_is_not_mysqli_is_refused_before_any_query() {
		$database      = new \stdClass();
		$database->dbh = null;

		$exit_code = ( new Restorer( $database, $this->collector() ) )->revert(
			1,
			false,
			static function () {
				return true;
			}
		);

		$this->assertSame( 1, $exit_code );
		$this->assertSame( array( 'wp undo needs MySQL or MariaDB through a mysqli connection. Nothing was changed.' ), $this->output_of_kind( 'error' ) );
	}

	public function test_a_missing_journal_table_names_wp_undo_enable() {
		global $wpdb;
		$rows_table = ( new Journal( $wpdb ) )->rows_table();
		$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $rows_table ) );

		$this->assertSame( 1, $this->revert( 1 ) );
		$this->assertSame( array( "The journal table {$rows_table} is missing. Run 'wp undo enable' to create it. Nothing was changed." ), $this->output_of_kind( 'error' ) );
	}

	public function test_restored_rows_reach_the_object_cache() {
		global $wpdb;
		update_option( 'undo_restorer_option', 'before' );
		$entry_id = $this->record(
			static function () {
				update_option( 'undo_restorer_option', 'after' );
			}
		);
		$this->assertSame( 'after', get_option( 'undo_restorer_option' ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->joined_output() );
		$this->assertSame( 'before', get_option( 'undo_restorer_option' ) );
		delete_option( 'undo_restorer_option' );
		unset( $wpdb );
	}
}
