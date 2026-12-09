<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * Adversarial cases for before-images and after-hashes: an entry that closes
 * `ready` must hold, for every row the command touched, a before-image equal
 * to the row before the command and an after-hash that changes whenever the
 * row changes. Anything else must make the entry partial. Several cases use
 * types and behaviours of MariaDB 10.6.
 */
final class Row_Recording_Adversarial_Test extends Recording_Test_Case {

	private $options_to_delete = array();

	private $time_zone_before = null;

	public function tear_down() {
		global $wpdb;

		foreach ( $this->options_to_delete as $option_name ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
		}
		$this->options_to_delete = array();
		if ( null !== $this->time_zone_before ) {
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $this->time_zone_before ) );
			$this->time_zone_before = null;
		}
		parent::tear_down();
	}

	private function entry_is_ready( $entry ) {
		return Journal::STATUS_READY === $entry['status'];
	}

	// Values the server prints with less precision than it stores.

	public function test_a_ready_entry_holds_the_exact_stored_value_of_a_float_column() {
		global $wpdb;
		$table_name = $this->create_table( 'flt', 'id int NOT NULL, f float NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$copy_name  = $this->create_table( 'flt_copy', 'id int NOT NULL, f float NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, f, v) VALUES (1, 1.0000001, 'a'), (2, 16777217, 'a')" ) );
		$stored = $wpdb->get_col( "SELECT CAST(f AS DOUBLE) FROM {$table_name} ORDER BY id" );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$copy_name} (id, f) VALUES (%s, %s)", $row['before']['id'], $row['before']['f'] ) );
		}
		$written_back = $wpdb->get_col( "SELECT CAST(f AS DOUBLE) FROM {$copy_name} ORDER BY id" );
		$this->assertSame(
			$stored,
			$written_back,
			'The entry is ready, but the FLOAT values in its before-images are rounded: written back, they differ from the values the rows held before the command.'
		);
	}

	public function test_the_after_hash_changes_when_a_float_column_changes_by_less_than_the_printed_precision() {
		global $wpdb;
		$table_name = $this->create_table( 'flth', 'id int NOT NULL, f float NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, f, v) VALUES (1, 1.0000001, 'a')" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );

		// Another process changes the row after the command.
		$other = $this->second_connection();
		$this->assertTrue( $other->query( "UPDATE {$table_name} SET f = 1.0000002 WHERE id = 1" ) );
		$other->close();
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name} WHERE id = 1 AND f = CAST(1.0000001 AS FLOAT)" ), 'Fixture: the stored value changed.' );

		$current = $wpdb->get_row( "SELECT * FROM {$table_name} WHERE id = 1", ARRAY_A );
		$this->assertNotSame(
			$rows[0]['after_hash'],
			Row_Image::after_hash( $current ),
			'A later change to the FLOAT column gives the same after-hash, so an undo would not see the conflict and would overwrite it.'
		);
	}

	public function test_a_ready_entry_tells_apart_two_timestamps_that_print_the_same_in_the_session_time_zone() {
		global $wpdb;
		if ( null === $wpdb->get_var( "SELECT CONVERT_TZ('2024-10-27 00:30:00', '+00:00', 'Europe/Berlin')" ) ) {
			$this->markTestSkipped( 'The server has no time zone tables.' );
		}
		$this->time_zone_before = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
		$table_name             = $this->create_table( 'tz', 'id int NOT NULL, ts timestamp NULL DEFAULT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$copy_name              = $this->create_table( 'tz_copy', 'id int NOT NULL, ts timestamp NULL DEFAULT NULL, PRIMARY KEY (id)' );

		// Both rows show 02:30 in Berlin on the night the clocks go back; they are an hour apart.
		$wpdb->query( "SET time_zone = '+00:00'" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, ts, v) VALUES (1, '2024-10-27 00:30:00', 'a'), (2, '2024-10-27 01:30:00', 'a')" ) );
		$stored = $wpdb->get_col( "SELECT UNIX_TIMESTAMP(ts) FROM {$table_name} ORDER BY id" );

		// A server whose time zone is a local one with daylight saving time, as many hosts run.
		$wpdb->query( "SET time_zone = 'Europe/Berlin'" );
		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b'" );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$copy_name} (id, ts) VALUES (%s, %s)", $row['before']['id'], $row['before']['ts'] ) );
		}
		$this->assertSame(
			$stored,
			$wpdb->get_col( "SELECT UNIX_TIMESTAMP(ts) FROM {$copy_name} ORDER BY id" ),
			'The entry is ready, but the before-images hold the same local time for two different TIMESTAMP values.'
		);
	}

	// Keys that change without being named in the SET.

	public function test_an_update_that_changes_a_primary_key_column_through_on_update_current_timestamp_is_not_ready() {
		global $wpdb;
		$table_name = $this->create_table( 'onupd', 'id int NOT NULL, ts timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, v varchar(16) NULL, PRIMARY KEY (id, ts)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, ts, v) VALUES (1, '2001-01-01 00:00:00', 'a')" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$recorder->close();

		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name} WHERE id = 1" ), 'Fixture: the row still exists, under a new key.' );
		$entry = $this->only_entry();
		$rows  = $this->journal_rows( $entry['id'] );
		$this->assertNotSame(
			Journal::STATUS_READY,
			$entry['status'],
			sprintf( 'The entry is ready with operation %s for a row that still exists under another key: an undo would insert the old row next to it.', $rows ? $rows[0]['operation'] : 'none' )
		);
	}

	// Batches in primary key order.

	public function test_every_row_of_a_table_whose_primary_key_starts_with_an_enum_is_in_a_ready_entry() {
		global $wpdb;
		$table_name = $this->create_table( 'enumpk', "s enum('z','a') NOT NULL, id int NOT NULL, v varchar(16) NULL, PRIMARY KEY (s, id)" );
		$values     = array();
		for ( $id = 1; $id <= 600; ++$id ) {
			// The 'z' rows already hold the new value, so the update changes only the 'a' rows.
			$values[] = "('z', {$id}, 'x')";
			$values[] = "('a', {$id}, 'y')";
		}
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (s, id, v) VALUES " . implode( ', ', $values ) ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 600, $wpdb->query( "UPDATE {$table_name} SET v = 'x'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$recorded_a = 0;
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			if ( 'a' === $row['before']['s'] ) {
				++$recorded_a;
			}
		}
		$this->assertSame( 600, $recorded_a, 'The entry is ready, but the 600 rows the update changed have no before-image.' );
	}

	public function test_every_row_of_a_table_whose_primary_key_is_a_wide_decimal_is_in_a_ready_entry() {
		global $wpdb;
		$table_name = $this->create_table( 'decpk', 'id decimal(25,0) NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)' );
		$values     = array();
		for ( $offset = 1; $offset <= 600; ++$offset ) {
			// The first 500 rows already hold the new value, so the update changes only the last 100.
			$values[] = sprintf( "(100000000000000000000 + %d, '%s')", $offset, $offset <= 500 ? 'x' : 'y' );
		}
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES " . implode( ', ', $values ) ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 100, $wpdb->query( "UPDATE {$table_name} SET v = 'x'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$this->assertCount( 600, $this->journal_rows( $entry['id'] ), 'The entry is ready, but rows the update changed have no before-image: the next batch compared the key as a floating-point number.' );
	}

	public function test_a_float_primary_key_finds_its_row_again_at_close() {
		global $wpdb;
		$table_name = $this->create_table( 'fltpk', 'f float NOT NULL, v varchar(16) NULL, PRIMARY KEY (f)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (f, v) VALUES (1.0000001, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'b'" ) );
		$recorder->close();

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'U', $rows[0]['operation'], 'The row still exists, but its printed key finds no row: the entry says it was deleted, and an undo would insert a second row.' );
	}

	// Columns SELECT * leaves out.

	public function test_an_update_that_changes_an_invisible_column_through_on_update_current_timestamp_is_not_ready() {
		global $wpdb;
		$table_name = $this->create_table( 'invts', "id int NOT NULL, v varchar(16) NULL, ts timestamp NOT NULL DEFAULT '2001-01-01 00:00:00' ON UPDATE CURRENT_TIMESTAMP INVISIBLE, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a')" ) );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" ) );
		$recorder->close();

		$this->assertNotSame( '2001-01-01 00:00:00', $wpdb->get_var( "SELECT ts FROM {$table_name} WHERE id = 1" ), 'Fixture: the invisible column changed.' );
		$entry = $this->only_entry();
		$this->assertNotSame(
			Journal::STATUS_READY,
			$entry['status'],
			'The entry is ready, but the before-image has no value for the invisible column the update changed, so an undo cannot put the row back.'
		);
	}

	// What the command reads after its own statement.

	public function test_show_warnings_after_a_recorded_delete_shows_the_warnings_of_the_delete() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'warn', 3 );
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 0 AND id = 3" );
		$this->assertNotEmpty( $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A ), 'Fixture: without recording, the DELETE warns.' );

		$recorder = $this->started_recorder();
		// Comparing the text column with a number warns for every row that is not a number.
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 0 AND id = 1" );
		$warnings = $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A );
		$recorder->close();

		$this->assertNotEmpty( $warnings, 'A package query between the DELETE and SHOW WARNINGS cleared the warnings the command reads.' );
	}

	// Other connections.

	public function test_a_second_wpdb_object_that_connects_after_a_recorded_update_leaves_its_result_check_alone() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'conn', 2 );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" ) );
		// A plugin opens its own connection; wpdb::set_sql_mode() of that object applies the global filter.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( 'SELECT 1' ) );
		$wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 2" );
		$recorder->close();
		$other->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], 'The other object\'s connection made the entry partial: ' . $entry['partial_reasons'] );
	}

	// Rows excluded by name.

	public function test_renaming_a_transient_into_an_ordinary_option_is_recorded_or_partial() {
		global $wpdb;
		$this->options_to_delete = array( '_transient_undo_test_rename_two', 'undo_test_renamed' );
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", '_transient_undo_test_rename_two', 'kept' ) ) );

		$recorder = $this->started_recorder();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = %s WHERE option_name LIKE %s", 'undo_test_renamed', '\_transient\_undo\_test\_rename\_two' ) );
		$recorder->close();

		$this->assertSame( 'kept', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'undo_test_renamed' ) ), 'Fixture: the transient became an ordinary option.' );
		$entries = $this->entries();
		$this->assertCount( 1, $entries, 'The command turned a transient into an ordinary option, and no entry records it.' );
		$entry = $entries[0];
		if ( $this->entry_is_ready( $entry ) ) {
			$this->assertCount( 1, $this->journal_rows( $entry['id'] ), 'The entry is ready without the renamed row.' );
		} else {
			$this->assertNotSame( array(), $this->reasons_of( $entry ) );
		}
	}

	// What the command reads from the session.

	public function test_found_rows_after_a_recorded_update_is_the_count_of_the_command_s_own_select() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'found', 3 );

		$recorder = $this->started_recorder();
		$wpdb->get_results( "SELECT SQL_CALC_FOUND_ROWS * FROM {$table_name} ORDER BY id LIMIT 1" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$found = $wpdb->get_var( 'SELECT FOUND_ROWS()' );
		$recorder->close();

		$this->assertSame( '3', $found, 'The before-image read of the UPDATE replaced the FOUND_ROWS() value the command reads.' );
	}

	public function test_last_insert_id_above_the_php_integer_range_survives_a_recorded_update() {
		global $wpdb;
		$big_table  = $this->create_table( 'bigid', 'id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(16) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB AUTO_INCREMENT=18446744073709551000 DEFAULT CHARSET=utf8mb4' );
		$table_name = $this->create_numbered_table( 'lid', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$big_table} (v) VALUES ('a')" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$last_insert_id = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		$recorder->close();

		$this->assertSame( '18446744073709551000', $last_insert_id );
	}

	// MariaDB system-versioned tables.

	public function test_an_update_and_a_delete_on_a_system_versioned_table_record_the_current_rows() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'System-versioned tables are a MariaDB feature.' );
		}
		$table_name = $this->create_table( 'sysv', 'id int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 WITH SYSTEM VERSIONING' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a'), (2, 'b'), (3, 'c')" ) );
		$this->assertNotFalse( $wpdb->query( "UPDATE {$table_name} SET v = 'a0' WHERE id = 1" ) );
		$this->assertNotFalse( $wpdb->query( "UPDATE {$table_name} SET v = 'a' WHERE id = 1" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'z' WHERE id IN (1, 2)" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame(
			array(
				array(
					'U',
					array(
						'id' => '1',
						'v'  => 'a',
					),
				),
				array(
					'U',
					array(
						'id' => '2',
						'v'  => 'b',
					),
				),
				array(
					'D',
					array(
						'id' => '3',
						'v'  => 'c',
					),
				),
			),
			array_map(
				static function ( $row ) {
					return array( $row['operation'], $row['before'] );
				},
				$rows
			)
		);
	}

	public function test_a_delete_of_history_rows_is_not_ready() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'System-versioned tables are a MariaDB feature.' );
		}
		$table_name = $this->create_table( 'sysh', 'id int NOT NULL, v varchar(16) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 WITH SYSTEM VERSIONING' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a')" ) );
		$this->assertNotFalse( $wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "DELETE HISTORY FROM {$table_name}" );
		$recorder->close();

		$this->assertSame( Journal::STATUS_PARTIAL, $this->only_entry()['status'] );
	}

	// Comments at the end of a WHERE.

	public function data_trailing_comments() {
		return array(
			'hash comment'      => array( ' # note' ),
			'dash dash comment' => array( ' -- note' ),
			'block comment'     => array( ' /* note */' ),
		);
	}

	/**
	 * @dataProvider data_trailing_comments
	 */
	public function test_an_update_with_a_comment_after_its_where_is_recorded( $comment ) {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'cmt', 2 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" . $comment );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame(
			array(
				'id' => '1',
				'v'  => 'value 1',
			),
			$rows[0]['before']
		);
	}

	// Values in debug output.

	public function test_debug_lines_never_contain_a_value_of_a_row_or_of_the_where() {
		global $wpdb;
		$table_name = $this->create_table( 'dbg', 'id varchar(64) NOT NULL, v varchar(64) NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES ('key-SECRETPK', 'SECRETVALUE')" ) );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'SECRETNEW' WHERE id = 'key-SECRETPK' AND v = 'SECRETVALUE'" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 'key-SECRETPK'" );
		// A failing statement: its error message quotes the statement.
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( "UPDATE {$table_name} SET v = 'SECRETFAIL' WHERE no_such_column = 'SECRETWHERE'" );
		$wpdb->suppress_errors( $suppressed );
		$recorder->close();

		foreach ( $this->output as $line ) {
			$this->assertDoesNotMatchRegularExpression( '/SECRET/', $line[1], 'A ' . $line[0] . ' line names a value.' );
		}
	}
}
