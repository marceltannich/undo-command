<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * The after-hash describes the row as the before-image does: UTF-8 text as
 * utf8mb4 results return it. A command that changes the results character
 * set after its last write (wpdb::set_charset(), which passes no filter)
 * leaves no after-hash of other bytes: rows are read only with utf8mb4
 * results, so the entry is partial with `charset` and its rows keep no
 * after-hash. The command itself runs as it does without the package.
 */
final class After_Hash_Results_Character_Set_Test extends Recording_Test_Case {

	public function data_lossless_results() {
		return array(
			'binary' => array( 'binary' ),
			'latin1' => array( 'latin1' ),
		);
	}

	/**
	 * Updates row 1 and switches the results character set; returns what the command saw and left.
	 */
	private function update_and_switch( $table_name, $results_character_set ) {
		global $wpdb;
		$updated = $wpdb->query( "UPDATE {$table_name} SET v = 'cr\u{e8}me' WHERE id = 1" );
		// Past the filter, after the last write, as a plugin's own reads might do.
		$wpdb->set_charset( $wpdb->dbh, $results_character_set );
		$read_back = $wpdb->get_var( "SELECT HEX(v) FROM {$table_name} WHERE id = 1" );
		return array( $updated, $read_back );
	}

	/**
	 * @dataProvider data_lossless_results
	 */
	public function test_a_results_character_set_other_than_utf8mb4_at_close_gives_charset_and_no_after_hash( $results_character_set ) {
		global $wpdb;
		$table_name = $this->create_table( 'hash_cs', 'id int NOT NULL, v varchar(32) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'caf\u{e9}'), (2, 'na\u{ef}ve')" ) );
		$without_the_package = $this->update_and_switch( $table_name, $results_character_set );
		$wpdb->set_charset( $wpdb->dbh );
		$this->assertNotFalse( $wpdb->query( "UPDATE {$table_name} SET v = 'caf\u{e9}' WHERE id = 1" ) );

		$recorder         = $this->started_recorder();
		$with_the_package = $this->update_and_switch( $table_name, $results_character_set );
		$recorder->close();
		$wpdb->set_charset( $wpdb->dbh );

		$this->assertSame( $without_the_package, $with_the_package, 'The command saw other results or left another value than without the package.' );
		$this->assertSame( 1, $with_the_package[0] );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertSame( array( 'charset' ), $this->reasons_of( $entry ) );
		$journal_rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $journal_rows );
		$this->assertSame( "caf\u{e9}", $journal_rows[0]['before']['v'] );
		$this->assertNull( $journal_rows[0]['after_hash'] );
	}
}
