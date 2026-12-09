<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Row_Image;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * A command that makes a small row large, such as an option that receives a
 * value of 9 MB. Its before-image is small and complete. The after-image is
 * only hashed, never encoded or stored, so the row's size at the end does
 * not make the before-image any less exact, and recording did not stop.
 */
final class Grown_Row_After_Image_Test extends Recording_Test_Case {

	public function test_a_row_the_command_grew_past_8_mb_keeps_a_ready_entry_with_its_after_hash() {
		global $wpdb;
		$table_name = $this->create_table( 'grown', 'id int NOT NULL, v longtext NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'small')" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = '" . str_repeat( 'a', 9000000 ) . "' WHERE id = 1" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$rows  = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows, (string) $entry['partial_reasons'] );
		$this->assertSame( 'small', $rows[0]['before']['v'] );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ), 'Recording did not stop: every row the command touched is in the entry.' );
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( 'U', $rows[0]['operation'] );
		$row_now = $wpdb->get_row( "SELECT id, v FROM {$table_name} WHERE id = 1", ARRAY_A );
		$this->assertSame( bin2hex( Row_Image::after_hash( $row_now ) ), bin2hex( (string) $rows[0]['after_hash'] ) );
	}
}
