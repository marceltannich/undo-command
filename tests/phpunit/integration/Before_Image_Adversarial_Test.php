<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test statements on test tables named by the test itself.

/**
 * Adversarial checks of the core promise: an entry that closes `ready`
 * holds, for every row the command changed, a before-image equal to the
 * row before the command and an after-hash of the row as the command left
 * it. Each test takes a snapshot of the table, runs statements through the
 * real wpdb, and compares the journal with both snapshots.
 */
final class Before_Image_Adversarial_Test extends Recording_Test_Case {

	/**
	 * Every row of a table, keyed by its pk_json.
	 */
	private function snapshot( $table_name, array $primary_key ) {
		$rows = array();
		foreach ( $this->rows_of( $table_name, implode( ', ', array_map( array( Statement::class, 'quote_identifier' ), $primary_key ) ) ) as $row ) {
			$rows[ Row_Image::pk_json( $row, $primary_key ) ] = $row;
		}
		return $rows;
	}

	/**
	 * When the entry is ready: every row that changed or is gone has a journal
	 * row with the whole row from before, the right operation and the hash of
	 * the row as it is now. A row that did not change may be in the journal
	 * too, but then with the same content.
	 */
	private function assert_ready_entry_holds_every_changed_row( array $entry, array $before, array $after ) {
		if ( Journal::STATUS_READY !== $entry['status'] ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$journal = array();
		foreach ( $this->journal_rows( $entry['id'] ) as $journal_row ) {
			$journal[ $journal_row['pk_json'] ] = $journal_row;
		}

		$missing = array();
		foreach ( $before as $pk_json => $row ) {
			$changed = ! isset( $after[ $pk_json ] ) || $after[ $pk_json ] !== $row;
			if ( ! isset( $journal[ $pk_json ] ) ) {
				if ( $changed ) {
					$missing[] = $pk_json;
				}
				continue;
			}
			$journal_row = $journal[ $pk_json ];
			$this->assertSame( $row, $journal_row['before'], 'Before-image of ' . $pk_json );
			if ( isset( $after[ $pk_json ] ) ) {
				$this->assertSame( 'U', $journal_row['operation'], 'Operation of ' . $pk_json . ', which still exists' );
				$this->assertSame( Row_Image::after_hash( $after[ $pk_json ] ), $journal_row['after_hash'], 'After-hash of ' . $pk_json );
			} else {
				$this->assertSame( 'D', $journal_row['operation'], 'Operation of ' . $pk_json . ', which is gone' );
				$this->assertNull( $journal_row['after_hash'] );
			}
		}
		$this->assertSame(
			array(),
			$missing,
			sprintf( 'The entry is ready, but %d changed rows have no before-image, first: %s', count( $missing ), implode( ' ', array_slice( $missing, 0, 3 ) ) )
		);
	}

	private function insert_rows( $table_name, array $value_lists ) {
		global $wpdb;
		foreach ( array_chunk( $value_lists, 300 ) as $chunk ) {
			$this->assertNotFalse( $wpdb->query( 'INSERT INTO ' . Statement::quote_identifier( $table_name ) . ' VALUES ' . implode( ', ', $chunk ) ), $wpdb->last_error );
		}
	}

	// Batching by primary key, with key types whose order and comparison differ.

	public function test_an_enum_column_in_the_primary_key_does_not_hide_rows_from_a_ready_entry() {
		global $wpdb;
		// ORDER BY sorts an ENUM by its index ('z' before 'a'); a comparison with a string literal sorts by text.
		$table_name = $this->create_table( 'enumpk', "kind enum('z','a') NOT NULL, id int unsigned NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (kind, id)" );
		$values     = array();
		for ( $id = 1; $id <= 600; ++$id ) {
			$values[] = "('z', {$id}, 'new')";
		}
		for ( $id = 1; $id <= 10; ++$id ) {
			$values[] = "('a', {$id}, 'old')";
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'kind', 'id' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 10, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'kind', 'id' ) ) );
	}

	public function test_a_decimal_primary_key_beyond_double_precision_does_not_hide_rows_from_a_ready_entry() {
		global $wpdb;
		// A DECIMAL compared with a string literal is compared as a double; 2^60 + n collide in groups of 256.
		$table_name = $this->create_table( 'decpk', 'id decimal(30,0) NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (id)' );
		$values     = array();
		for ( $offset = 0; $offset < 1100; ++$offset ) {
			$values[] = sprintf( "(1152921504606846976 + %d, '%s')", $offset, $offset < 500 ? 'new' : 'old' );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 600, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	public function test_a_float_primary_key_keeps_the_operation_and_after_hash_of_a_row_that_still_exists() {
		global $wpdb;
		// FLOAT 0.1 is returned as '0.1'; '0.1' as a double is not the stored float.
		$table_name = $this->create_table( 'floatpk', 'id float NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (id)' );
		$this->insert_rows( $table_name, array( "(0.1, 'old')", "(0.5, 'old')" ) );
		$before = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	public function test_a_bit_primary_key_with_more_than_500_rows_is_read_in_a_bounded_number_of_batches() {
		global $wpdb;
		// Every byte below 0x80, so each key is valid UTF-8 and is compared as a string with the BIT column.
		$table_name = $this->create_table( 'bitpk', 'k bit(24) NOT NULL, v varchar(8) NOT NULL, PRIMARY KEY (k)' );
		$values     = array();
		for ( $index = 0; $index < 600; ++$index ) {
			$values[] = sprintf( "(%d, 'old')", ( intdiv( $index, 128 ) << 8 ) | ( $index % 128 ) );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'k' ) );

		$reads = 0;
		$this->add_probe(
			static function ( $query ) use ( $table_name, &$reads ) {
				if ( 0 === strpos( $query, 'SELECT * FROM ' . Statement::quote_identifier( $table_name ) . ' ' ) ) {
					++$reads;
					if ( $reads > 10 ) {
						// Ends a read that would never end: the read fails and recording stops.
						return 'SELECT * FROM undo_test_a_no_such_table';
					}
				}
				return $query;
			}
		);
		$recorder = $this->started_recorder();
		$suppress = $wpdb->suppress_errors( true );
		$this->assertSame( 600, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$wpdb->suppress_errors( $suppress );
		$recorder->close();

		$this->assertLessThanOrEqual( 2, $reads, 'Two batches cover 600 rows; more reads mean the key comparison went back to the start.' );
		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'k' ) ) );
	}

	public function test_an_unsigned_bigint_composite_key_near_the_maximum_is_read_in_batches_and_hashed() {
		global $wpdb;
		$table_name = $this->create_table( 'bigpk', 'a bigint unsigned NOT NULL, b bigint NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (a, b)' );
		$values     = array();
		for ( $offset = 0; $offset < 1001; ++$offset ) {
			$values[] = sprintf( "(18446744073709551615 - %d, %d, 'old')", intdiv( $offset, 3 ), -9223372036854775807 + $offset );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'a', 'b' ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'new'" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE b % 7 = 0" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( '1001', $entry['row_count'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'a', 'b' ) ) );
	}

	public function test_a_case_insensitive_text_key_with_accents_is_read_in_batches_without_gaps() {
		global $wpdb;
		$table_name = $this->create_table( 'cipk', 'k varchar(32) NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci' );
		$values     = array();
		$prefixes   = array( 'B', 'a', 'é', 'Z', '_', ' x', 'ß' );
		for ( $index = 0; $index < 1050; ++$index ) {
			$values[] = $wpdb->prepare( '(%s, %s)', $prefixes[ $index % 7 ] . $index, 'old' );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'k' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1050, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( '1050', $entry['row_count'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'k' ) ) );
	}

	public function test_a_latin1_text_key_with_non_ascii_characters_is_read_in_batches_without_gaps() {
		global $wpdb;
		$table_name = $this->create_table( 'latinpk', 'k varchar(32) NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$values     = array();
		$prefixes   = array( 'Ä', 'a', 'é', 'Z', 'ÿ', 'E' );
		for ( $index = 0; $index < 1010; ++$index ) {
			$values[] = $wpdb->prepare( '(%s, %s)', $prefixes[ $index % 6 ] . $index, 'old' );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'k' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1010, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'k' ) ) );
	}

	public function test_a_binary_key_with_bytes_that_are_not_utf8_is_read_in_batches_and_hashed() {
		global $wpdb;
		$table_name = $this->create_table( 'binpk', 'k varbinary(16) NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (k)' );
		$values     = array();
		for ( $index = 0; $index < 700; ++$index ) {
			$values[] = sprintf( "(UNHEX('%s'), 'old')", bin2hex( pack( 'n', $index * 91 ) . "\xff\x00 \\'" ) );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'k' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 700, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$wpdb->query( "DELETE FROM {$table_name} WHERE HEX(k) LIKE '00%'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'k' ) ) );
	}

	public function test_two_rows_of_a_composite_key_with_an_unsigned_bigint_above_2_63_keep_operation_u() {
		global $wpdb;
		// One tuple per row in `(a, b) IN (...)` works; two tuples with DECIMAL casts find neither row on MySQL 8.0.37.
		$table_name = $this->create_table( 'u63', 'a bigint unsigned NOT NULL, b int NOT NULL, v varchar(8) NOT NULL, PRIMARY KEY (a, b)' );
		$this->insert_rows( $table_name, array( "(9223372036854775808, 1, 'old')", "(9223372036854775809, 2, 'old')" ) );
		$before = $this->snapshot( $table_name, array( 'a', 'b' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'a', 'b' ) ) );
	}

	public function test_a_delete_whose_row_is_back_under_an_unsigned_bigint_key_above_2_63_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_table( 'u63gone', 'a bigint unsigned NOT NULL, b int NOT NULL, v varchar(8) NOT NULL, PRIMARY KEY (a, b)' );
		$this->insert_rows( $table_name, array( "(9223372036854775808, 1, 'old')", "(9223372036854775809, 2, 'old')" ) );
		$second   = $this->second_connection();
		$recorder = $this->started_recorder();
		$this->add_probe(
			static function ( $query ) use ( $second, $table_name ) {
				if ( 'SELECT 1 /* next */' === $query ) {
					// After the delete ran, before the recorder's gone check at this statement.
					$second->query( "INSERT INTO {$table_name} VALUES (9223372036854775808, 1, 'back')" );
				}
				return $query;
			}
		);
		$this->assertSame( 2, $wpdb->query( "DELETE FROM {$table_name}" ) );
		$wpdb->query( 'SELECT 1 /* next */' );
		$this->stop_recorder( $recorder );
		$second->close();

		$this->assertCount( 1, $this->rows_of( $table_name, 'a' ), 'The other connection put one row back.' );
		$entry = $this->only_entry();
		$this->assertNotSame( Journal::STATUS_READY, $entry['status'], 'A row the delete read exists again, so the result check or the after-image must notice it.' );
	}

	// Columns that SELECT * does not return.

	public function test_a_delete_of_a_row_with_an_invisible_column_does_not_close_ready_without_that_column() {
		global $wpdb;
		$table_name = $this->create_table( 'invdel', 'id int NOT NULL, v varchar(10) NULL, hidden_value varchar(10) NULL INVISIBLE, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v, hidden_value) VALUES (1, 'a', 'kept')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( Journal::STATUS_READY === $entry['status'] ) {
			$rows = $this->journal_rows( $entry['id'] );
			$this->assertCount( 1, $rows );
			$this->assertSame( 'kept', isset( $rows[0]['before']['hidden_value'] ) ? $rows[0]['before']['hidden_value'] : null, 'The entry is ready, but the before-image lacks the invisible column, which an undo of the delete could not put back.' );
		} else {
			$this->assertNotSame( Journal::STATUS_READY, $entry['status'] );
		}
	}

	public function test_an_update_of_a_visible_column_does_not_hide_a_later_change_of_an_invisible_column_from_the_after_hash() {
		global $wpdb;
		$table_name = $this->create_table( 'invhash', 'id int NOT NULL, v varchar(10) NULL, hidden_value varchar(10) NULL INVISIBLE, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v, hidden_value) VALUES (1, 'a', 'kept')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( Journal::STATUS_READY !== $entry['status'] ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$after_hash = $this->journal_rows( $entry['id'] )[0]['after_hash'];
		// Another process changes only the invisible column after the command.
		$wpdb->query( "UPDATE {$table_name} SET hidden_value = 'other' WHERE id = 1" );
		// The undo reads the current row as the closer did, with SELECT *.
		$current = $wpdb->get_row( "SELECT * FROM {$table_name} WHERE id = 1", ARRAY_A );
		$this->assertNotSame( $after_hash, Row_Image::after_hash( $current ), 'The change of the invisible column after the command leaves the after-hash as it was, so an undo would see no conflict.' );
	}

	public function test_an_invisible_primary_key_column_makes_the_entry_partial_and_the_statement_still_runs() {
		global $wpdb;
		$table_name = $this->create_table( 'invpk', 'id int NOT NULL DEFAULT 0 INVISIBLE, v varchar(32) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'secret-row-value-31337'), (2, 'b')" );

		$recorder = $this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertNotSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( array( 'new', 'new' ), array_column( $this->rows_of( $table_name, 'v' ), 'v' ) );
		$this->assertStringNotContainsString( '31337', implode( "\n", array_column( $this->output, 1 ) ) );
	}

	// Temporary tables.

	public function test_a_temporary_table_that_shadows_a_table_does_not_give_a_ready_entry_of_its_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'shadow', 2 );
		// A plugin created it while WordPress loaded, before recording started.
		$this->assertNotFalse( $wpdb->query( "CREATE TEMPORARY TABLE {$table_name} (id int unsigned NOT NULL, v varchar(64) NULL, PRIMARY KEY (id))" ) );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'temporary 1'), (2, 'temporary 2')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
		$this->stop_recorder( $recorder );
		$wpdb->query( "DROP TEMPORARY TABLE {$table_name}" );

		$entry = $this->only_entry();
		$rows  = $this->journal_rows( $entry['id'] );
		$this->assertFalse(
			Journal::STATUS_READY === $entry['status'] && array() !== $rows && 'temporary 1' === $rows[0]['before']['v'],
			'The entry is ready with rows of a temporary table under the name of a real table; an undo in a later process would write them into the real table.'
		);
	}

	// Session settings made before recording started.

	public function test_sql_select_limit_set_while_wordpress_loaded_neither_stops_recording_nor_cuts_a_package_read() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'selectlimit', 3 );
		$before     = $this->snapshot( $table_name, array( 'id' ) );
		// A plugin sets it while WordPress loads, before the recorder starts.
		$wpdb->query( 'SET SESSION sql_select_limit = 1' );

		$recorder = $this->started_recorder();
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'new'" ) );
		$recorder->close();
		$wpdb->query( 'SET SESSION sql_select_limit = DEFAULT' );

		$this->assertSame( array(), $this->output_of_kind( 'warning' ), 'Recording works with the session as WordPress left it.' );
		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	// Values.

	public function test_null_empty_binary_zero_dates_and_four_byte_text_survive_in_the_before_image() {
		global $wpdb;
		$wpdb->query( "SET SESSION sql_mode = ''" );
		$table_name = $this->create_table( 'values', 'id int NOT NULL, a varchar(8) NULL, b varchar(8) NULL, d datetime NULL, dt date NULL, blob_value blob NULL, t text NULL, j json NULL, bits bit(9) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse(
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table_name} VALUES (1, NULL, '', '0000-00-00 00:00:00', '0000-00-00', UNHEX(%s), %s, '{\"k\": [1, null]}', b'100000001'), (2, '', NULL, NULL, NULL, '', '', NULL, NULL)",
					bin2hex( "\x00\x80\xfe\xff" . str_repeat( "\xc3", 3 ) ),
					"\u{1F600} s:5:\"a\\\"b\";"
				)
			),
			$wpdb->last_error
		);
		$before = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET a = 'x'" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	public function test_where_literals_with_percent_quotes_comment_markers_and_keywords_read_the_rows_the_statement_changes() {
		global $wpdb;
		$table_name = $this->create_table( 'literals', 'id int NOT NULL, v varchar(64) NOT NULL, PRIMARY KEY (id)' );
		$tricky     = array( '%s', '%%', "'%a%'", '-- x', '/* y */', '# z', "it's", 'a\\b', 'WHERE 1=1 LIMIT 1;', '?' );
		$values     = array();
		foreach ( $tricky as $index => $text ) {
			$values[] = $wpdb->prepare( '(%d, %s)', $index + 1, $text );
		}
		$this->insert_rows( $table_name, $values );
		$before = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = CONCAT(v, '!') WHERE v IN ('%s', '%%', '''%a%''', '-- x') OR v = \"/* y */\"" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = '# z' OR v LIKE 'it\\'s' OR v = 'a\\\\b'" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'done' WHERE v = 'WHERE 1=1 LIMIT 1;' OR v = '?'" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 10, $this->journal_rows( $entry['id'] ) );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	// Rows touched twice.

	public function test_a_row_updated_deleted_and_updated_again_in_a_bigger_set_keeps_its_first_image() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'thrice', 520 );
		$before     = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id > 10" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id BETWEEN 400 AND 510" );
		$wpdb->query( "UPDATE {$table_name} SET v = NULL" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE v IS NULL AND id < 3" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( '520', $entry['row_count'] );
		$this->assert_ready_entry_holds_every_changed_row( $entry, $before, $this->snapshot( $table_name, array( 'id' ) ) );
	}

	// Excluded rows.

	public function test_a_transient_row_renamed_to_an_ordinary_option_is_not_left_out_of_a_ready_entry() {
		global $wpdb;
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('_transient_undo_test_rename', 'cached', 'no')" );
		$before = $this->snapshot( $wpdb->options, array( 'option_id' ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$wpdb->options} SET option_name = 'undo_test_renamed_option' WHERE option_name LIKE '\\_transient\\_undo\\_test\\_%'" ) );
		$this->stop_recorder( $recorder );

		$after = $this->snapshot( $wpdb->options, array( 'option_id' ) );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('_transient_undo_test_rename', 'undo_test_renamed_option')" );
		$entries = $this->entries();
		$this->assertCount( 1, $entries, 'The command created an ordinary option, so it must leave an entry.' );
		$this->assert_ready_entry_holds_every_changed_row( $entries[0], $before, $after );
	}

	// Engines and failures.

	public function test_a_myisam_update_that_fails_halfway_keeps_true_before_images_and_after_hashes() {
		global $wpdb;
		$table_name = $this->create_table( 'myisam', 'id int NOT NULL, u int NOT NULL, PRIMARY KEY (id), UNIQUE KEY u (u)', 'ENGINE=MyISAM' );
		$this->insert_rows( $table_name, array( '(1, 10)', '(2, 20)', '(3, 21)', '(4, 40)' ) );
		$before = $this->snapshot( $table_name, array( 'id' ) );

		$recorder = $this->started_recorder();
		$suppress = $wpdb->suppress_errors( true );
		// Row 1 becomes 11, row 2 would become 21 and collides: MyISAM keeps row 1's change.
		$this->assertFalse( $wpdb->query( "UPDATE {$table_name} SET u = u + 1 ORDER BY id" ) );
		$wpdb->suppress_errors( $suppress );
		$recorder->close();

		$after = $this->snapshot( $table_name, array( 'id' ) );
		$this->assertNotSame( $before, $after, 'MyISAM keeps the rows changed before the error.' );
		$this->assert_ready_entry_holds_every_changed_row( $this->only_entry(), $before, $after );
	}

	// Other writers.

	public function test_a_row_inserted_by_another_connection_and_changed_by_an_update_that_left_other_rows_alone_is_not_missing_from_a_ready_entry() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'race_update', 3 );
		$wpdb->query( "UPDATE {$table_name} SET v = 'done' WHERE id IN (1, 2)" );
		$second   = $this->second_connection();
		$recorder = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $second, $table_name ) {
				if ( 0 === strpos( $query, "UPDATE {$table_name} SET v = 'done'" ) ) {
					$second->query( "INSERT INTO {$table_name} (id, v) VALUES (4, 'late')" );
				}
				return $query;
			}
		);
		// Found 3 rows, of which 1 changes; the late row changes too: 2 affected, not above 3.
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'done' WHERE id > 0" ) );
		$recorder->close();
		$second->close();

		$entry        = $this->only_entry();
		$journal_keys = array_column( $this->journal_rows( $entry['id'] ), 'pk_json' );
		$this->assertTrue(
			Journal::STATUS_READY !== $entry['status'] || in_array( '{"id":"4"}', $journal_keys, true ),
			'The entry is ready, but row 4, which the command changed, has no before-image.'
		);
	}
}
