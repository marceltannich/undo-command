<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * An entry that closes `ready` must hold a before-image equal to every row
 * the command changed, byte for byte, and nothing else may close `ready`.
 * These cases attack the two-step read (keys, then rows by key), the key
 * literals and the paging, and the result check with "Rows matched".
 */
final class Row_Read_Exactness_Test extends Recording_Test_Case {

	private function is_ready( $entry ) {
		return Journal::STATUS_READY === $entry['status'];
	}

	private function hex_rows( $table_name, $columns, $order ) {
		global $wpdb;
		$select = array();
		foreach ( $columns as $column ) {
			$select[] = "HEX(`{$column}`) AS `{$column}`";
		}
		return $wpdb->get_results( 'SELECT ' . implode( ', ', $select ) . " FROM {$table_name} ORDER BY {$order}", ARRAY_A );
	}

	// Key values the server cannot send back exactly.

	public function test_a_cp932_key_that_reads_back_as_another_character_never_gives_a_ready_entry_without_its_row() {
		global $wpdb;
		$table_name = $this->create_table( 'cp932k', 'id varchar(10) CHARACTER SET cp932 COLLATE cp932_japanese_ci NOT NULL, flag int NOT NULL DEFAULT 0, PRIMARY KEY (id)' );
		// 0x8790 is the NEC form of U+2252; converted back from Unicode it becomes 0x81E0.
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id) VALUES (UNHEX('8790'))" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET flag = 1" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$this->assertCount(
			1,
			$this->journal_rows( $entry['id'] ),
			'The entry is ready, but it holds no before-image of the one row the UPDATE changed: the key page found the row, the read by key did not, and the row was skipped without a reason.'
		);
	}

	/**
	 * @dataProvider lossy_column_values
	 */
	public function test_a_ready_entry_holds_the_stored_bytes_of_a_text_column_that_the_results_character_set_cannot_return( $column_type, $stored_hex ) {
		global $wpdb;
		$table_name = $this->create_table( 'lossy', "id int NOT NULL, flag int NOT NULL DEFAULT 0, v {$column_type} NULL, PRIMARY KEY (id)" );
		$copy_name  = $this->create_table( 'lossy_copy', "id int NOT NULL, v {$column_type} NULL, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, v) VALUES (1, UNHEX(%s))", $stored_hex ) ) );
		$this->assertSame( $stored_hex, $wpdb->get_var( "SELECT HEX(v) FROM {$table_name}" ), 'Fixture: the bytes are stored as given.' );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET flag = 1 WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$copy_name} (id, v) VALUES (1, %s)", $rows[0]['before']['v'] ) );
		$this->assertSame(
			$stored_hex,
			$wpdb->get_var( "SELECT HEX(v) FROM {$copy_name}" ),
			'The entry is ready, but its before-image holds other bytes than the column: written back, the value differs from the row before the command.'
		);
	}

	public function lossy_column_values() {
		return array(
			'cp932 NEC character'     => array( 'varchar(10) CHARACTER SET cp932 COLLATE cp932_japanese_ci', '8790' ),
			'cp932 IBM roman numeral' => array( 'varchar(10) CHARACTER SET cp932 COLLATE cp932_japanese_ci', 'FA4A' ),
			'swe7 byte above 0x7F'    => array( 'varchar(10) CHARACTER SET swe7', '80' ),
		);
	}

	public function test_a_key_column_named_like_the_size_alias_never_gives_a_ready_entry_without_its_rows() {
		global $wpdb;
		$table_name = $this->create_table( 'alias', 'undo_command_row_bytes int NOT NULL, v varchar(16) NULL, PRIMARY KEY (undo_command_row_bytes)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'a'), (2, 'a'), (3, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'b'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$this->assertCount( 3, $this->journal_rows( $entry['id'] ), 'The entry is ready, but it misses before-images of rows the UPDATE changed.' );
	}

	public function test_a_date_key_with_a_zero_month_never_gives_a_ready_entry_without_its_row() {
		global $wpdb;
		$table_name = $this->create_table( 'zdate', 'd date NOT NULL, v varchar(16) NULL, PRIMARY KEY (d)' );
		$other      = $this->second_connection();
		$this->assertTrue( $other->query( "SET SESSION sql_mode = ''" ) );
		$this->assertTrue( $other->query( "INSERT INTO {$table_name} (d, v) VALUES ('2020-00-00', 'a'), ('2020-01-05', 'a')" ) );
		$other->close();
		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name} WHERE v = 'a'" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 2, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE v = 'a'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$this->assertCount( 2, $this->journal_rows( $entry['id'] ), 'The entry is ready, but it misses the row with the zero month.' );
	}

	// Paging over composite keys.

	/**
	 * @dataProvider composite_key_collations
	 */
	public function test_paging_over_a_mixed_composite_key_records_every_row_once_with_its_exact_values( $collation, $suffixes ) {
		global $wpdb;
		if ( 'utf8mb4_0900_ai_ci' === $collation && self::is_mariadb() ) {
			$this->markTestSkipped( 'MariaDB 10.6 has no utf8mb4_0900_ai_ci collation.' );
		}
		$table_name = $this->create_table(
			'ckey',
			"a decimal(6,2) NOT NULL, b varchar(20) COLLATE {$collation} NOT NULL, c date NOT NULL, v varchar(32) NULL, PRIMARY KEY (a, b, c)"
		);
		$expected   = 0;
		$values     = array();
		foreach ( array( '-0.50', '0.00', '1.25' ) as $first ) {
			for ( $base = 1; $base <= 67; ++$base ) {
				foreach ( $suffixes as $suffix ) {
					foreach ( array( '2024-02-29', '2024-03-01' ) as $date ) {
						$values[] = $wpdb->prepare( '(%s, %s, %s, %s)', $first, sprintf( 'k%03d', $base ) . $suffix, $date, 'before ' . $expected );
						++$expected;
					}
				}
			}
		}
		foreach ( array_chunk( $values, 400 ) as $chunk ) {
			$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (a, b, c, v) VALUES " . implode( ', ', $chunk ) ), $wpdb->last_error );
		}
		$this->assertSame( (string) $expected, $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" ), 'Fixture: every key is distinct under the collation.' );
		$before = array();
		foreach ( $wpdb->get_results( "SELECT a, HEX(b) AS b, c, v FROM {$table_name}", ARRAY_A ) as $row ) {
			$before[ $row['a'] . '|' . $row['b'] . '|' . $row['c'] ] = $row['v'];
		}

		$recorder = $this->started_recorder();
		$this->assertSame( $expected, $wpdb->query( "UPDATE {$table_name} SET v = 'after'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], 'Reasons: ' . (string) $entry['partial_reasons'] );
		$recorded = array();
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$key = $row['before']['a'] . '|' . strtoupper( bin2hex( $row['before']['b'] ) ) . '|' . $row['before']['c'];
			$this->assertArrayNotHasKey( $key, $recorded, 'A row was recorded twice.' );
			$recorded[ $key ] = $row['before']['v'];
		}
		ksort( $before );
		ksort( $recorded );
		$this->assertSame( $before, $recorded );
	}

	public function composite_key_collations() {
		return array(
			'NO PAD, trailing spaces'  => array( 'utf8mb4_0900_ai_ci', array( '', ' ', '  ' ) ),
			'PAD SPACE, tab and space' => array( 'utf8mb4_unicode_ci', array( '', "\t", ' !' ) ),
			'binary, case and accents' => array( 'utf8mb4_bin', array( '', 'K', "\u{e9}" ) ),
		);
	}

	public function test_paging_over_a_latin1_key_with_bytes_above_0x7f_records_every_row_once() {
		global $wpdb;
		$table_name = $this->create_table( 'l1key', 'k varchar(20) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL, v varchar(32) NULL, PRIMARY KEY (k)' );
		$values     = array();
		for ( $number = 0; $number < 1100; ++$number ) {
			$values[] = $wpdb->prepare( '(CONVERT(UNHEX(%s) USING latin1), %s)', bin2hex( chr( 0x80 + ( $number % 128 ) ) . sprintf( '%04d', $number ) ), 'before' );
		}
		foreach ( array_chunk( $values, 400 ) as $chunk ) {
			$this->assertNotFalse( $wpdb->query( "INSERT IGNORE INTO {$table_name} (k, v) VALUES " . implode( ', ', $chunk ) ), $wpdb->last_error );
		}
		$stored = $this->hex_rows( $table_name, array( 'k' ), 'k' );
		$this->assertGreaterThan( 1000, count( $stored ) );

		$recorder = $this->started_recorder();
		$this->assertSame( count( $stored ), $wpdb->query( "UPDATE {$table_name} SET v = 'after'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], 'Reasons: ' . (string) $entry['partial_reasons'] );
		$copy_name = $this->create_table( 'l1key_copy', 'k varchar(20) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, PRIMARY KEY (k)' );
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$copy_name} (k) VALUES (%s)", $row['before']['k'] ) ), 'A row was recorded twice.' );
		}
		$this->assertEqualsCanonicalizing( array_column( $stored, 'k' ), array_column( $this->hex_rows( $copy_name, array( 'k' ), 'k' ), 'k' ) );
	}

	// Another process swaps rows between the before-image read and the statement.

	private function swap_rows_after_the_read( $table_name, $statement_start ) {
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name, $statement_start ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, $statement_start ) ) {
					$done  = true;
					$other = $this->second_connection();
					$other->query( "INSERT INTO {$table_name} (id, grp, v) VALUES (4, 1, 'late row')" );
					$other->query( "DELETE FROM {$table_name} WHERE id = 3" );
					$other->close();
				}
				return $query;
			}
		);
	}

	public function test_an_update_after_another_process_swapped_a_matching_row_is_not_ready() {
		global $wpdb;
		$table_name = $this->create_table( 'swapu', 'id int NOT NULL, grp int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 1, 'a'), (2, 1, 'a'), (3, 1, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->swap_rows_after_the_read( $table_name, "UPDATE {$table_name}" );
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" ) );
		$recorder->close();

		$this->assertSame( 'b', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 4" ), 'Fixture: the late row was changed by the UPDATE.' );
		$entry = $this->only_entry();
		$this->assertNotSame(
			Journal::STATUS_READY,
			$entry['status'],
			'The entry is ready, but the UPDATE changed a row it holds no before-image of, and it holds a row another process deleted, which an undo would bring back.'
		);
	}

	private function recorded_ids( $entry ) {
		$ids = array_map(
			static function ( $row ) {
				return $row['before']['id'];
			},
			$this->journal_rows( $entry['id'] )
		);
		sort( $ids );
		return $ids;
	}

	// The swaps below cannot be seen under autocommit; they pin the documented limitation.

	public function test_a_delete_after_another_process_swapped_a_matching_row_is_ready_and_misses_the_late_row() {
		global $wpdb;
		$table_name = $this->create_table( 'swapd', 'id int NOT NULL, grp int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 1, 'a'), (2, 1, 'a'), (3, 1, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->swap_rows_after_the_read( $table_name, "DELETE FROM {$table_name}" );
		$this->assertSame( 3, $wpdb->query( "DELETE FROM {$table_name} WHERE grp = 1" ) );
		$recorder->close();

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" ), 'Fixture: the late row was deleted too.' );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '1', '2', '3' ), $this->recorded_ids( $entry ), 'The entry holds the row another process deleted and lacks the late row the DELETE removed.' );
	}

	public function test_an_update_after_another_process_changed_a_matching_row_out_of_the_match_is_ready_and_misses_the_late_row() {
		global $wpdb;
		$table_name = $this->create_table( 'swapc', 'id int NOT NULL, grp int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 1, 'a'), (2, 1, 'a'), (3, 1, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name ) {
				static $done = false;
				if ( ! $done && 0 === strpos( $query, "UPDATE {$table_name}" ) ) {
					$done  = true;
					$other = $this->second_connection();
					$other->query( "UPDATE {$table_name} SET grp = 2 WHERE id = 3" );
					$other->query( "INSERT INTO {$table_name} (id, grp, v) VALUES (4, 1, 'late row')" );
					$other->close();
				}
				return $query;
			}
		);
		$this->assertSame( 3, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE grp = 1" ) );
		$recorder->close();

		$this->assertSame( 'b', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 4" ), 'Fixture: the late row was changed by the UPDATE.' );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '1', '2', '3' ), $this->recorded_ids( $entry ), 'The entry holds the row the UPDATE did not change and lacks the late row it did.' );
	}

	// Rows matched.

	public function test_an_update_whose_rows_partly_hold_the_new_value_already_is_ready_and_holds_the_row_it_changed() {
		global $wpdb;
		$table_name = $this->create_table( 'same', 'id int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 'b'), (2, 'a'), (3, 'b'), (4, 'z')" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id <= 3" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], 'Reasons: ' . (string) $entry['partial_reasons'] );
		// Rows 1 and 3 matched and held the value already: unchanged, so dropped at close.
		$this->assertSame( array( '{"id":"2"}' ), array_column( $this->journal_rows( $entry['id'] ), 'pk_json' ) );
	}

	public function test_an_update_ignore_that_skips_a_duplicate_key_row_holds_every_row_it_changed() {
		global $wpdb;
		$table_name = $this->create_table( 'ign', 'id int NOT NULL, u int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id), UNIQUE KEY u (u)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} VALUES (1, 10, 'a'), (2, 11, 'a'), (3, 20, 'a')" ) );
		$before = $this->rows_of( $table_name );

		$recorder = $this->started_recorder();
		// Row 1 would collide with row 2 and is skipped; rows 2 and 3 change.
		$wpdb->query( "UPDATE IGNORE {$table_name} SET u = u + 1 ORDER BY id DESC" );
		$wpdb->query( "UPDATE IGNORE {$table_name} SET u = u + 1, v = 'b' WHERE id IN (1, 3)" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$changed = array();
		foreach ( $this->rows_of( $table_name ) as $index => $row ) {
			if ( $row !== $before[ $index ] ) {
				$changed[] = $row['id'];
			}
		}
		$recorded = array();
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$recorded[] = $row['before']['id'];
			$this->assertSame( $before[ (int) $row['before']['id'] - 1 ], $row['before'] );
		}
		sort( $recorded );
		$this->assertSame( array(), array_diff( $changed, $recorded ), 'The entry is ready, but rows the command changed have no before-image.' );
	}
}
