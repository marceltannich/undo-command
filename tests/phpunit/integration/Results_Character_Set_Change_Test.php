<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Row_Image;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * A command that changes `character_set_results` between two recorded
 * statements. Every results character set the recorder accepts returns the
 * rows of a `latin1` table without loss, but not as the same bytes: `utf8mb4`
 * returns UTF-8, `binary` and `latin1` return the stored bytes. The journal
 * keeps the bytes as they came, so two different stored values can look
 * alike in it.
 */
final class Results_Character_Set_Change_Test extends Recording_Test_Case {

	/**
	 * A latin1 table with a text primary key and two rows whose keys are
	 * different values: `é` (stored as 0xE9) and `Ã©` (stored as 0xC3 0xA9).
	 */
	private function latin1_table_with_look_alike_keys() {
		global $wpdb;
		$table_name = $this->create_table( 'csk', 'k varchar(20) NOT NULL, v varchar(20) NOT NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES (CONVERT(X'E9' USING latin1), 'a'), (CONVERT(X'C3A9' USING latin1), 'b')" ), $wpdb->last_error );
		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(DISTINCT HEX(k)) FROM {$table_name}" ), 'Fixture: two different keys.' );
		return $table_name;
	}

	public function data_results_character_sets_that_return_stored_bytes() {
		return array(
			'latin1' => array( 'latin1' ),
		);
	}

	/**
	 * @dataProvider data_results_character_sets_that_return_stored_bytes
	 */
	public function test_two_rows_whose_keys_read_alike_in_two_results_character_sets_both_get_a_before_image( $results_charset ) {
		global $wpdb;
		$table_name = $this->latin1_table_with_look_alike_keys();

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'a2' WHERE v = 'a'" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->set_charset( $wpdb->dbh, $results_charset );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b2' WHERE v = 'b'" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->set_charset( $wpdb->dbh, 'utf8mb4' );
		$recorder->close();

		$entry = $this->only_entry();
		if ( Journal::STATUS_READY !== $entry['status'] ) {
			$this->assertNotContains( 'unsupported_statement', $this->reasons_of( $entry ), 'Fixture: the statements themselves are recordable.' );
			return;
		}
		$recorded_values = array();
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$recorded_values[] = $row['before']['v'];
		}
		sort( $recorded_values );
		$this->assertSame( array( 'a', 'b' ), $recorded_values, 'The entry is ready, but the second row was taken for the first one and its before-image is missing.' );
	}

	/**
	 * @dataProvider data_results_character_sets_that_return_stored_bytes
	 */
	public function test_before_images_of_two_different_values_read_in_two_results_character_sets_differ( $results_charset ) {
		global $wpdb;
		$table_name = $this->create_table( 'csv', 'id int NOT NULL, v varchar(20) NOT NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, CONVERT(X'E9' USING latin1)), (2, CONVERT(X'C3A9' USING latin1))" ), $wpdb->last_error );
		$this->assertNotSame( $wpdb->get_var( "SELECT HEX(v) FROM {$table_name} WHERE id = 1" ), $wpdb->get_var( "SELECT HEX(v) FROM {$table_name} WHERE id = 2" ), 'Fixture: two different values.' );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'x' WHERE id = 1" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->set_charset( $wpdb->dbh, $results_charset );
		$wpdb->query( "UPDATE {$table_name} SET v = 'y' WHERE id = 2" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->set_charset( $wpdb->dbh, 'utf8mb4' );
		$recorder->close();

		$entry = $this->only_entry();
		if ( Journal::STATUS_READY !== $entry['status'] ) {
			$this->assertNotContains( 'unsupported_statement', $this->reasons_of( $entry ), 'Fixture: the statements themselves are recordable.' );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 2, $rows );
		$this->assertNotSame(
			$rows[0]['before']['v'],
			$rows[1]['before']['v'],
			'The entry is ready, and two rows that held different values have the same before-image: no undo can tell which value to write back.'
		);
	}

	public function test_a_single_results_character_set_keeps_look_alike_keys_apart() {
		global $wpdb;
		$table_name = $this->latin1_table_with_look_alike_keys();

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'a2' WHERE v = 'a'" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b2' WHERE v = 'b'" );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ) );
	}

	public function test_the_after_hash_of_a_row_read_after_the_results_character_set_changed_is_the_hash_of_that_row() {
		global $wpdb;
		$table_name = $this->latin1_table_with_look_alike_keys();

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'a2' WHERE v = 'a'" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->set_charset( $wpdb->dbh, 'latin1' );
		$recorder->close();
		$wpdb->set_charset( $wpdb->dbh, 'utf8mb4' );

		$entry = $this->only_entry();
		if ( Journal::STATUS_READY !== $entry['status'] ) {
			$this->assertNotContains( 'unsupported_statement', $this->reasons_of( $entry ), 'Fixture: the statement itself is recordable.' );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );

		$hashes_of_the_updated_row = array();
		foreach ( array( 'utf8mb4', 'latin1' ) as $results_charset ) {
			$wpdb->set_charset( $wpdb->dbh, $results_charset );
			$hashes_of_the_updated_row[] = Row_Image::after_hash( $wpdb->get_row( "SELECT * FROM {$table_name} WHERE v = 'a2'", ARRAY_A ) );
		}
		$wpdb->set_charset( $wpdb->dbh, 'utf8mb4' );

		$this->assertContains( $rows[0]['after_hash'], $hashes_of_the_updated_row, 'The entry is ready, but its after-hash is not the hash of the updated row in either character set: the key read in utf8mb4 is sent back in latin1 and can find the look-alike row.' );
	}
}
