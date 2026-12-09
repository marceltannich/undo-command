<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on rows named by the test itself.

/**
 * A row that only updates of the command touched and that is gone at close.
 * When the command itself deleted it with a statement the recorder saw and
 * excluded, the close-time check cannot tell that delete from one it did
 * not see, so the entry is partial with `rows_mismatch`. The command itself
 * runs and ends as it does without the package.
 */
final class Rows_Gone_After_Updates_Test extends Recording_Test_Case {

	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('undo_test_renamed', '_transient_undo_test_renamed')" );
		parent::tear_down();
	}

	private function insert_option() {
		global $wpdb;
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('undo_test_renamed', 'kept', 'no')" ) );
	}

	/**
	 * Renames the option to a transient and deletes it; returns what the command saw and left.
	 */
	private function rename_and_delete() {
		global $wpdb;
		$results = array(
			$wpdb->query( "UPDATE {$wpdb->options} SET option_name = '_transient_undo_test_renamed' WHERE option_name = 'undo_test_renamed'" ),
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = '_transient_undo_test_renamed'" ),
		);
		$left    = $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name IN ('undo_test_renamed', '_transient_undo_test_renamed')" );
		return array( $results, $left );
	}

	public function test_an_option_renamed_to_a_transient_and_then_deleted_by_the_command_is_partial_with_rows_mismatch_and_runs_as_without_the_package() {
		$this->insert_option();
		$without_the_package = $this->rename_and_delete();

		$this->insert_option();
		$recorder         = $this->started_recorder();
		$with_the_package = $this->rename_and_delete();
		$recorder->close();

		$this->assertSame( array( array( 1, 1 ), array() ), $without_the_package, 'Fixture: the command renames and deletes one row.' );
		$this->assertSame( $without_the_package, $with_the_package, 'The command saw other results or left another option value than without the package.' );
		$entry = $this->only_entry();
		$rows  = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'D', $rows[0]['operation'] );
		$this->assertSame( 'undo_test_renamed', $rows[0]['before']['option_name'] );
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertSame( array( 'rows_mismatch' ), $this->reasons_of( $entry ) );
	}
}
