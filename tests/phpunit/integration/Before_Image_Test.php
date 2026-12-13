<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test statements on test tables named by the test itself.

/**
 * Before-images and after-images of single-table updates and deletes against
 * the real wpdb: table details, batches, encoding, character sets, the
 * columns a `SET` names, transactions, the close and the size limit.
 */
final class Before_Image_Test extends Recording_Test_Case {

	private function update_all( $table_name, $value = 'changed' ) {
		global $wpdb;

		return $wpdb->query( $wpdb->prepare( 'UPDATE ' . Statement::quote_identifier( $table_name ) . ' SET v = %s', $value ) );
	}

	private function count_queries_starting_with( $prefix, $callback ) {
		$count = 0;
		$this->add_probe(
			static function ( $query ) use ( $prefix, &$count ) {
				if ( 0 === strpos( $query, $prefix ) ) {
					++$count;
				}
				return $query;
			}
		);
		$callback();
		return $count;
	}

	// Table details.

	public function test_a_table_without_a_primary_key_makes_the_entry_partial_and_records_no_row() {
		global $wpdb;
		$table_name = $this->create_table( 'nopk', 'id int NOT NULL, v varchar(64) NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a')" );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'no_primary_key' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	public function test_a_before_update_trigger_makes_an_update_partial_and_leaves_a_delete_recorded() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'trig', 3 );
		$this->assertNotFalse( $wpdb->query( "CREATE TRIGGER {$table_name}_bu BEFORE UPDATE ON {$table_name} FOR EACH ROW SET NEW.v = CONCAT(NEW.v, '!')" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$this->stop_recorder( $recorder );
		$entry = $this->only_entry();
		$this->assertSame( array( 'trigger' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );

		$wpdb->query( 'DELETE FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) );
		$this->output = array();
		$recorder     = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
		$recorder->close();
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertCount( 1, $this->journal_rows( $entry['id'] ) );
	}

	public function test_an_on_delete_cascade_child_makes_a_delete_of_the_parent_partial() {
		global $wpdb;
		$parent = $this->create_numbered_table( 'parent', 2 );
		$this->create_table( 'child', "id int NOT NULL, pid int unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (pid) REFERENCES {$parent} (id) ON DELETE CASCADE" );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$parent} WHERE id = 1" );
		$recorder->close();

		$this->assertSame( array( 'foreign_key' ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_an_on_delete_restrict_child_leaves_a_delete_of_the_parent_recorded() {
		global $wpdb;
		$parent = $this->create_numbered_table( 'parent', 2 );
		$this->create_table( 'child', "id int NOT NULL, pid int unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (pid) REFERENCES {$parent} (id) ON DELETE RESTRICT" );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$parent} WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertCount( 1, $this->journal_rows( $entry['id'] ) );
	}

	public function test_an_on_update_cascade_child_makes_an_update_of_the_parent_partial() {
		global $wpdb;
		$parent = $this->create_numbered_table( 'parent', 2 );
		$this->create_table( 'child', "id int NOT NULL, pid int unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (pid) REFERENCES {$parent} (id) ON UPDATE CASCADE ON DELETE RESTRICT" );

		$recorder = $this->started_recorder();
		$this->update_all( $parent );
		$recorder->close();

		$this->assertSame( array( 'foreign_key' ), $this->reasons_of( $this->only_entry() ) );
	}

	// Batches.

	public function data_row_counts_and_batches() {
		return array(
			'499 rows'   => array( 499, 1 ),
			'500 rows'   => array( 500, 2 ),
			'501 rows'   => array( 501, 2 ),
			'1,001 rows' => array( 1001, 3 ),
		);
	}

	/**
	 * @dataProvider data_row_counts_and_batches
	 */
	public function test_every_row_is_read_once_in_batches_of_500_and_recorded_in_key_order( $count, $reads ) {
		$table_name = $this->create_numbered_table( 'many', $count );
		$recorder   = $this->started_recorder();

		// A key page: the keys and the estimated size of each row.
		$read_count = $this->count_queries_starting_with(
			'SELECT `id`, (IFNULL(LENGTH(`id`), 0)',
			function () use ( $table_name ) {
				$this->update_all( $table_name );
			}
		);
		$recorder->close();

		$this->assertSame( $reads, $read_count );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( (string) $count, $entry['row_count'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( $count, $rows );
		foreach ( $rows as $index => $row ) {
			$this->assertSame( $index + 1, $row['seq'] );
			$this->assertSame( sprintf( '{"id":"%d"}', $index + 1 ), $row['pk_json'] );
			$this->assertSame( 'value ' . ( $index + 1 ), $row['before']['v'] );
			$this->assertSame( 'U', $row['operation'] );
		}
	}

	public function test_a_composite_primary_key_is_read_in_batches_and_stored_in_key_order() {
		global $wpdb;
		$table_name = $this->create_table( 'composite', 'a int NOT NULL, b varchar(10) NOT NULL, v varchar(20) NULL, PRIMARY KEY (a, b)' );
		$values     = array();
		for ( $a = 1; $a <= 3; ++$a ) {
			for ( $b = 0; $b < 200; ++$b ) {
				$values[] = sprintf( "(%d, 'k%03d', 'x')", $a, $b );
			}
		}
		$wpdb->query( "INSERT INTO {$table_name} (a, b, v) VALUES " . implode( ', ', $values ) );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$recorder->close();

		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertCount( 600, $rows );
		$this->assertSame( '{"a":"1","b":"k000"}', $rows[0]['pk_json'] );
		$this->assertSame( '{"a":"3","b":"k100"}', $rows[500]['pk_json'] );
		$this->assertSame( '{"a":"3","b":"k199"}', $rows[599]['pk_json'] );
		$this->assertSame( 600, count( array_unique( array_column( $rows, 'pk_json' ) ) ) );
	}

	/**
	 * wpdb keeps every read's rows as objects in `last_result`. Left there, the rows of a fetch stay in memory
	 * next to their before-images until the command's statement runs, and the memory guard counts them twice.
	 */
	public function test_a_row_read_leaves_no_copy_of_its_rows_in_wpdb() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'no_copy', 3 );
		$recorder   = $this->started_recorder();
		$seen       = null;
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( &$seen, $table_name ) {
				if ( 0 === strpos( $query, "UPDATE {$table_name}" ) ) {
					$seen = $GLOBALS['wpdb']->last_result;
				}
				return $query;
			}
		);

		$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
		$recorder->close();

		$this->assertSame( array(), $seen );
		$this->assertCount( 3, $this->journal_rows( $this->only_entry()['id'] ) );
	}

	public function test_journal_writes_are_split_at_four_megabytes() {
		global $wpdb;
		$table_name = $this->create_table( 'big', 'id int NOT NULL, v longblob NULL, PRIMARY KEY (id)' );
		for ( $id = 1; $id <= 3; ++$id ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, v) VALUES (%d, UNHEX(%s))", $id, bin2hex( random_bytes( 1500000 ) ) ) );
		}
		$journal = new Journal( $wpdb );

		$recorder = $this->started_recorder();
		$inserts  = $this->count_queries_starting_with(
			'INSERT INTO ' . Statement::quote_identifier( DB_NAME ) . '.' . Statement::quote_identifier( $journal->rows_table() ),
			function () use ( $wpdb, $table_name, $recorder ) {
				$wpdb->query( "UPDATE {$table_name} SET v = NULL" );
				// A batch that is not full is written by the closer.
				$recorder->close();
			}
		);

		$this->assertSame( 2, $inserts );
		$this->assertCount( 3, $this->journal_rows( $this->only_entry()['id'] ) );
	}

	public function test_transient_rows_found_by_a_like_are_excluded_and_counted() {
		global $wpdb;
		foreach ( array( '_transient_undo_t_a', '_transient_undo_t_b', 'undo_t_x' ) as $option_name ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, 'v', 'off')", $option_name ) );
		}

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_undo\\_t\\_%' OR option_name = 'undo_t_x'" );
		$recorder->close();

		$entry = $this->only_entry();
		$rows  = $this->journal_rows( $entry['id'] );
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( '2', $entry['excluded_count'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'undo_t_x', $rows[0]['before']['option_name'] );
		$this->assertSame( 'D', $rows[0]['operation'] );
	}

	public function test_the_first_before_image_of_a_row_wins() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'twice', 2 );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name, 'first' );
		$this->update_all( $table_name, 'second' );
		$recorder->close();

		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'value 1', $rows[0]['before']['v'] );
	}

	// Encoding.

	public function test_every_column_of_the_before_image_equals_the_row_before_the_statement() {
		global $wpdb;
		$table_name = $this->create_table( 'kinds', 'id bigint unsigned NOT NULL, bin varbinary(16) NULL, blob_value longblob NULL, txt text NULL, empty_text varchar(5) NULL, missing varchar(5) NULL, d datetime NULL, f double NULL, dec_value decimal(10,3) NULL, PRIMARY KEY (id)' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} VALUES (18446744073709551615, UNHEX('00FF80'), UNHEX(%s), %s, '', NULL, '2026-12-05 10:11:12', 0.1, 12.5)", bin2hex( "a\x00\xffé" ), "multi-byte été \u{1F600} 'quote' \\ backslash" ) );
		$before = $this->rows_of( $table_name );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET txt = 'x', f = 2" );
		$recorder->close();

		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertSame( $before[0], $rows[0]['before'] );
		$this->assertSame( '{"id":"18446744073709551615"}', $rows[0]['pk_json'] );
		$this->assertSame( Row_Image::after_hash( $this->rows_of( $table_name )[0] ), $rows[0]['after_hash'] );
	}

	// Character sets.

	public function test_results_in_latin1_make_an_update_of_a_utf8mb4_table_partial_with_charset() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'utf', 1 );

		$recorder = $this->started_recorder();
		$wpdb->set_charset( $wpdb->dbh, 'latin1' );
		$this->update_all( $table_name );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'charset' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	public function data_results_character_sets_other_than_utf8mb4() {
		return array(
			'latin1' => array( 'latin1' ),
			'binary' => array( 'binary' ),
		);
	}

	/**
	 * @dataProvider data_results_character_sets_other_than_utf8mb4
	 */
	public function test_results_other_than_utf8mb4_make_an_update_of_a_latin1_table_partial_with_charset( $results_character_set ) {
		global $wpdb;
		$table_name = $this->create_table( 'latin', 'id int NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'caf\u{e9}')" );

		$recorder = $this->started_recorder();
		$wpdb->set_charset( $wpdb->dbh, $results_character_set );
		$this->update_all( $table_name );
		$recorder->close();
		$wpdb->set_charset( $wpdb->dbh );

		$entry = $this->only_entry();
		$this->assertSame( array( 'charset' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	public function test_results_in_utf8mb4_record_an_update_of_a_latin1_table_as_utf8() {
		global $wpdb;
		$table_name = $this->create_table( 'latin', 'id int NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'caf\u{e9}')" );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( "caf\u{e9}", $rows[0]['before']['v'] );
	}

	public function test_results_changed_to_latin1_after_the_last_write_give_charset_and_no_after_image() {
		global $wpdb;
		$table_name = $this->create_table( 'latin', 'id int NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'caf\u{e9}')" );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$wpdb->set_charset( $wpdb->dbh, 'latin1' );
		$recorder->close();
		$wpdb->set_charset( $wpdb->dbh );

		$entry = $this->only_entry();
		$this->assertSame( array( 'charset' ), $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( "caf\u{e9}", $rows[0]['before']['v'] );
		$this->assertNull( $rows[0]['after_hash'] );
	}

	// Columns a SET names.

	public function data_primary_key_columns_in_set() {
		return array(
			'as written' => array( 'id' ),
			'upper case' => array( 'ID' ),
		);
	}

	/**
	 * @dataProvider data_primary_key_columns_in_set
	 */
	public function test_a_primary_key_column_in_set_makes_the_entry_unsupported( $column_name ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'pkset', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET {$column_name} = id + 10" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	public function test_an_invisible_column_in_set_makes_the_entry_unsupported() {
		global $wpdb;
		$table_name = $this->create_table( 'invisible', 'id int NOT NULL, v varchar(10) NULL, hidden_value int NULL INVISIBLE, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v, hidden_value) VALUES (1, 'a', 5)" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET hidden_value = 6" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	// Transactions.

	public function test_an_update_inside_a_transaction_reads_no_rows_and_one_after_commit_is_recorded() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'tx', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( 'START TRANSACTION' );
		// Any read of the table's rows: a key page or a fetch by key.
		$reads = $this->count_queries_starting_with(
			'SELECT `id`, ',
			function () use ( $table_name ) {
				$this->update_all( $table_name, 'in the transaction' );
			}
		);
		$wpdb->query( 'COMMIT' );
		$this->update_all( $table_name, 'after the transaction' );
		$recorder->close();

		$this->assertSame( 0, $reads, 'A read inside the transaction would fix its snapshot early.' );
		$entry = $this->only_entry();
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'in the transaction', $rows[0]['before']['v'] );
		$this->assertSame( 'U', $rows[0]['operation'] );
		$this->assertContains( sprintf( 'update on %s: partial (transaction), a transaction may be open, no before-image.', $table_name ), $this->output_of_kind( 'debug' ) );
	}

	public function test_before_images_still_held_at_the_end_are_dropped() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'held', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( 'START TRANSACTION' );
		$this->update_all( $table_name );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertSame( 'value 1', $this->rows_of( $table_name )[0]['v'], 'The closer rolls back as the connection end would.' );
	}

	public function test_autocommit_off_found_by_the_session_check_adds_transaction() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'ac', 1 );
		$wpdb->query( 'SET autocommit = 0' );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$recorder->close();

		$this->assertSame( array( 'transaction' ), $this->reasons_of( $this->only_entry() ) );
	}

	public function test_no_before_image_is_read_once_the_transaction_state_is_unknown() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'unknown', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( 'DO 1' );
		$wpdb->query( "PREPARE undo_t_statement FROM 'SELECT 1'" );
		// Any read of the table's rows: a key page or a fetch by key.
		$reads = $this->count_queries_starting_with(
			'SELECT `id`, ',
			function () use ( $table_name ) {
				$this->update_all( $table_name );
			}
		);
		$recorder->close();

		$this->assertSame( 0, $reads );
		$entry = $this->only_entry();
		$this->assertSame( array( 'unsupported_statement', 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertContains( sprintf( 'update on %s: partial (transaction), the transaction state is unknown, no before-image.', $table_name ), $this->output_of_kind( 'debug' ) );
	}

	// Close.

	public function test_an_entry_of_updates_and_deletes_only_closes_ready() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'ready', 3 );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertNull( $entry['partial_reasons'] );
		$this->assertSame( '3', $entry['row_count'] );
		$this->assertGreaterThan( 0, (int) $entry['byte_count'] );
		$this->assertSame( array( sprintf( 'Recorded as undo entry %d.', $entry['id'] ) ), $this->output_of_kind( 'log' ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( array( 'U', 'U', 'D' ), array_column( $rows, 'operation' ) );
		$this->assertSame( Row_Image::after_hash( $this->rows_of( $table_name )[0] ), $rows[0]['after_hash'] );
		$this->assertNull( $rows[2]['after_hash'] );
		$this->assertSame( (int) $entry['byte_count'], array_sum( array_map( 'strlen', array_column( $rows, 'before_data' ) ) ) );
	}

	public function test_an_update_then_a_delete_of_the_same_row_gives_d_with_the_whole_first_row() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'ud', 1 );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$recorder->close();

		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'D', $rows[0]['operation'] );
		$this->assertSame(
			array(
				'id' => '1',
				'v'  => 'value 1',
			),
			$rows[0]['before']
		);
	}

	public function test_a_delete_then_a_re_insert_of_the_same_key_gives_u_with_the_whole_first_row_and_is_ready() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'di', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'new')" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array(), $this->reasons_of( $entry ) );
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'U', $rows[0]['operation'] );
		$this->assertSame(
			array(
				'id' => '1',
				'v'  => 'value 1',
			),
			$rows[0]['before']
		);
		$this->assertSame( Row_Image::after_hash( $this->rows_of( $table_name )[0] ), $rows[0]['after_hash'] );
	}

	public function test_after_images_are_read_for_a_partial_entry_too() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'partial', 1 );

		$recorder = $this->started_recorder();
		$this->update_all( $table_name );
		$wpdb->query( "ALTER TABLE {$table_name} COMMENT = 'x'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'schema' ), $this->reasons_of( $entry ) );
		$this->assertSame( array( sprintf( 'Recorded as undo entry %d (partial: schema).', $entry['id'] ) ), $this->output_of_kind( 'log' ) );
		$this->assertNotNull( $this->journal_rows( $entry['id'] )[0]['after_hash'] );
	}

	public function test_no_after_image_is_read_after_recording_error() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'error', 1 );
		$journal    = new Journal( $wpdb );
		$recorder   = $this->started_recorder();
		$this->update_all( $table_name );
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal ) {
				return false !== strpos( $query, $journal->entries_table() ) && 0 === strpos( $query, 'UPDATE' ) && false === strpos( $query, 'finished_at' ) ? 'SELECT broken FROM nowhere' : $query;
			}
		);
		$wpdb->query( 'ALTER TABLE ' . $table_name . " COMMENT = 'x'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertContains( 'recording_error', $this->reasons_of( $entry ) );
		$this->assertNull( $this->journal_rows( $entry['id'] )[0]['after_hash'] );
	}

	// Size limit.

	public function test_the_size_limit_stops_recording_with_one_warning_and_the_command_runs_on() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'size', 50 );

		$recorder = $this->started_recorder( $this->small_size_limit( 300 ) );
		$this->update_all( $table_name, 'first' );
		$this->update_all( $table_name, 'second' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'size_limit' ), $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertGreaterThan( 0, count( $rows ) );
		$this->assertLessThan( 50, count( $rows ) );
		$this->assertLessThanOrEqual( 300, array_sum( array_map( 'strlen', array_column( $rows, 'before_data' ) ) ) );
		$this->assertSame( array( 'The undo entry reached the size limit of 256 MB. Recording stopped; the entry is marked partial.' ), $this->output_of_kind( 'warning' ) );
		$this->assertSame( 'second', $this->rows_of( $table_name )[49]['v'] );
		$this->assertNotNull( $rows[0]['after_hash'], 'Rows already in the journal get their after-images.' );
	}

	public function test_an_update_inside_a_transaction_reads_no_rows_so_it_never_reaches_the_size_limit() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'sizeheld', 50 );

		$recorder = $this->started_recorder( $this->small_size_limit( 300 ) );
		$wpdb->query( 'START TRANSACTION' );
		$this->update_all( $table_name );
		$wpdb->query( 'COMMIT' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	// Debug output.

	public function test_debug_output_names_table_counts_and_decisions_but_never_a_row_value() {
		global $wpdb;
		$table_name = $this->create_table( 'debug', 'id int NOT NULL, v varchar(64) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'sk_live_secret_token_value')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'another_secret_value' WHERE v = 'sk_live_secret_token_value'" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 'another_secret_value'" );
		$recorder->close();

		$debug = implode( "\n", $this->output_of_kind( 'debug' ) );
		$this->assertStringContainsString( sprintf( 'update on %s: 1 row read, 1 recorded, 0 excluded, 0 recorded before.', $table_name ), $debug );
		$this->assertStringContainsString( sprintf( 'delete on %s: 1 row read, 0 recorded, 0 excluded, 1 recorded before.', $table_name ), $debug );
		$this->assertStringNotContainsString( 'secret', $debug );
	}

	// Wide rows, statements wpdb checks first, key order, time zones, generated columns and the journal's character set.

	public function test_a_single_row_larger_than_the_fetch_budget_gives_size_limit_without_being_read() {
		global $wpdb;
		$table_name = $this->create_table( 'huge', 'id int NOT NULL, v longtext NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, REPEAT('x', 9000000))" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$fetches  = $this->count_queries_starting_with(
			'SELECT `id`, `v` FROM',
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'small'" );
			}
		);
		$recorder->close();

		$this->assertSame( 0, $fetches );
		$this->assertSame( array( 'size_limit' ), $this->reasons_of( $this->only_entry() ) );
		$this->assertSame( array( 'A row larger than 8 MB cannot be recorded. Recording stopped; the entry is marked partial.' ), $this->output_of_kind( 'warning' ) );
	}

	public function data_non_ascii_statements() {
		return array(
			'update' => array( "UPDATE %s SET v = 'été' WHERE id = 1" ),
			'delete' => array( "DELETE FROM %s WHERE v = 'value 1' OR v = 'été'" ),
		);
	}

	/**
	 * @dataProvider data_non_ascii_statements
	 */
	public function test_a_non_ascii_statement_as_the_first_write_on_a_table_is_settled_with_its_own_counts( $template ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'nonascii', 2 );

		$recorder = $this->started_recorder();
		// wpdb runs SHOW FULL COLUMNS through the filter before it sends a statement that is not ASCII.
		$wpdb->query( sprintf( $template, $table_name ) );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 1, $this->journal_rows( $entry['id'] ) );
	}

	public function test_a_composite_key_is_read_in_one_key_page_per_500_rows() {
		global $wpdb;
		$table_name = $this->create_table( 'pages', 'a int NOT NULL, b varchar(10) NOT NULL, v varchar(20) NULL, PRIMARY KEY (a, b)' );
		$values     = array();
		for ( $a = 1; $a <= 3; ++$a ) {
			for ( $b = 0; $b < 200; ++$b ) {
				$values[] = sprintf( "(%d, 'k%03d', 'x')", $a, $b );
			}
		}
		$wpdb->query( "INSERT INTO {$table_name} (a, b, v) VALUES " . implode( ', ', $values ) );

		$recorder = $this->started_recorder();
		$pages    = $this->count_queries_starting_with(
			'SELECT `a`, `b`, (IFNULL',
			function () use ( $table_name ) {
				$this->update_all( $table_name );
			}
		);
		$recorder->close();

		$this->assertSame( 2, $pages );
		$this->assertCount( 600, $this->journal_rows( $this->only_entry()['id'] ) );
	}

	public function test_a_timestamp_column_in_a_utc_session_is_recorded_exactly() {
		global $wpdb;
		$time_zone_before = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
		$wpdb->query( "SET time_zone = '+00:00'" );
		$table_name = $this->create_table( 'tsfixed', 'id int NOT NULL, ts timestamp(6) NULL DEFAULT NULL, v varchar(8) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, '2024-10-27 02:30:00.123456', 'a')" );
		$before = $this->rows_of( $table_name );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$this->stop_recorder( $recorder );
		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $time_zone_before ) );

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( $before[0], $this->journal_rows( $entry['id'] )[0]['before'] );
	}

	public function test_a_timestamp_column_in_a_session_with_another_fixed_offset_makes_the_entry_partial() {
		global $wpdb;
		$time_zone_before = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
		$wpdb->query( "SET time_zone = '+02:00'" );
		$table_name = $this->create_table( 'tsoffset', 'id int NOT NULL, ts timestamp NULL DEFAULT NULL, v varchar(8) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, '2024-10-27 02:30:00', 'a')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$this->stop_recorder( $recorder );
		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $time_zone_before ) );

		$entry = $this->only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $this->journal_rows( $entry['id'] ) );
	}

	public function test_a_generated_column_outside_the_key_is_part_of_the_before_image() {
		global $wpdb;
		$table_name = $this->create_table( 'generated', 'id int NOT NULL, v varchar(8) NULL, g varchar(20) AS (CONCAT(v, "!")) VIRTUAL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame(
			array(
				'id' => '1',
				'v'  => 'a',
				'g'  => 'a!',
			),
			$this->journal_rows( $entry['id'] )[0]['before']
		);
	}

	public function test_a_journal_created_in_latin1_keeps_keys_and_table_names_that_latin1_cannot_hold() {
		global $wpdb;
		$journal = new Journal_Schema( $wpdb );
		foreach ( array( $journal->entries_table(), $journal->rows_table() ) as $journal_table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $journal_table ) );
		}
		list( $charset, $collate ) = array( $wpdb->charset, $wpdb->collate );
		$wpdb->charset             = 'latin1';
		$wpdb->collate             = 'latin1_swedish_ci';
		$journal->install();
		$wpdb->charset = $charset;
		$wpdb->collate = $collate;
		$this->assertSame( '', $journal->install_error() );

		$table_name = $this->create_table( 'keys', 'k varchar(16) NOT NULL, v varchar(8) NULL, PRIMARY KEY (k)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES ('zł😀', 'a')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$recorder->close();

		$rows = $this->journal_rows( $this->only_entry()['id'] );
		$this->assertSame( '{"k":"zł😀"}', $rows[0]['pk_json'] );
		$this->assertSame( 'zł😀', $rows[0]['before']['k'] );
		$this->assertSame( 'U', $rows[0]['operation'] );
	}
}
