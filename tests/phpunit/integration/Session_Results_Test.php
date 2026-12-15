<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Before_Image;
use Tannich\Undo_Command\Key_Queries;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Statement;
use Tannich\Undo_Command\Table_Details;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand, WordPress.WP.AlternativeFunctions.rand_mt_rand -- Test statements on test tables named by the test itself; repeatable fixture data.

/**
 * Row reads, result checks and session results on MariaDB 10.6: what the
 * command reads after a recorded statement, time zones, packet sizes,
 * MariaDB table kinds and exact float values.
 */
final class Session_Results_Test extends Recording_Test_Case {

	private $time_zone_before = null;

	private $other_wpdb = null;

	public function tear_down() {
		global $wpdb;
		if ( null !== $this->time_zone_before ) {
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $this->time_zone_before ) );
			$this->time_zone_before = null;
		}
		if ( null !== $this->other_wpdb ) {
			$this->other_wpdb->close();
			$this->other_wpdb = null;
		}
		parent::tear_down();
	}

	private function keep_time_zone() {
		global $wpdb;
		$this->time_zone_before = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
	}

	private function entry_is_ready( $entry ) {
		return Journal::STATUS_READY === $entry['status'];
	}

	// FOUND_ROWS() that the command reads after a recorded statement.

	public function data_selects_that_calculate_found_rows() {
		return array(
			'leading block comment' => array( '/* list */ SELECT SQL_CALC_FOUND_ROWS * FROM %s ORDER BY id LIMIT 1' ),
			'leading hash comment'  => array( "# list\nSELECT SQL_CALC_FOUND_ROWS * FROM %s ORDER BY id LIMIT 1" ),
			'in parentheses'        => array( '(SELECT SQL_CALC_FOUND_ROWS * FROM %s ORDER BY id LIMIT 1)' ),
		);
	}

	/**
	 * @dataProvider data_selects_that_calculate_found_rows
	 */
	public function test_found_rows_after_a_recorded_update_is_the_count_of_a_select_written_with_a_comment_or_parentheses( $select_template ) {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name = $this->create_numbered_table( 'fr', 3 );
		$select     = sprintf( $select_template, $table_name );

		$wpdb->get_results( $select );
		$wpdb->query( "UPDATE {$table_name} SET v = 'a' WHERE id = 1" );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT FOUND_ROWS()' ), 'Fixture: without recording, FOUND_ROWS() is the count of the SELECT.' );

		$this->started_recorder();
		$wpdb->get_results( $select );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$found = $wpdb->get_var( 'SELECT FOUND_ROWS()' );

		$this->assertSame( '3', $found, 'A package query between the SELECT and FOUND_ROWS() replaced the count the command reads.' );
	}

	public function test_found_rows_survives_a_read_through_a_second_wpdb_object_and_a_recorded_update() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL resets FOUND_ROWS() after an UPDATE by itself.' );
		}
		$table_name       = $this->create_numbered_table( 'fro', 3 );
		$this->other_wpdb = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $this->other_wpdb->get_var( 'SELECT 1' ) );

		$this->started_recorder();
		$wpdb->get_results( "SELECT SQL_CALC_FOUND_ROWS * FROM {$table_name} ORDER BY id LIMIT 1" );
		// Another object's SELECT leaves FOUND_ROWS() of $wpdb's connection alone.
		$this->other_wpdb->get_var( 'SELECT 2' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$found = $wpdb->get_var( 'SELECT FOUND_ROWS()' );

		$this->assertSame( '3', $found, 'A package query on $wpdb replaced the FOUND_ROWS() count after a SELECT of another wpdb object.' );
	}

	// Warnings that the command reads after a recorded statement.

	public function test_show_warnings_after_a_recorded_delete_and_a_statement_without_tables_shows_the_warnings_of_the_delete() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'MySQL clears the warnings at a statement without tables by itself.' );
		}
		$table_name = $this->create_numbered_table( 'wrn', 4 );

		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 0 AND id = 4" );
		$wpdb->get_var( 'SELECT 1' );
		$this->assertNotEmpty( $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A ), 'Fixture: without recording, a statement without tables keeps the warnings of the DELETE.' );

		$this->started_recorder();
		// Comparing the text column with a number warns for every row that is not a number.
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 0 AND id = 1" );
		$wpdb->get_var( 'SELECT 1' );
		$warnings = $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A );

		$this->assertNotEmpty( $warnings, 'A package query that reads a table ran in the filter of SELECT 1 and cleared the warnings the command reads.' );
	}

	// TIMESTAMP values and the session time zone.

	public function test_a_ready_entry_s_timestamp_before_image_names_the_instant_the_row_held_also_in_another_session() {
		global $wpdb;
		$this->keep_time_zone();
		$table_name = $this->create_table( 'tsz', 'id int NOT NULL, ts timestamp NULL DEFAULT NULL, PRIMARY KEY (id)' );
		$wpdb->query( "SET time_zone = '+00:00'" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, ts) VALUES (1, '2026-07-01 10:00:00')" ) );
		$instant = (string) $wpdb->get_var( "SELECT UNIX_TIMESTAMP(ts) FROM {$table_name} WHERE id = 1" );

		// A plugin sets the session time zone while WordPress loads, before recording starts.
		$wpdb->query( "SET time_zone = '+02:00'" );
		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET ts = NULL WHERE id = 1" );
		$this->recorders[0]->close();
		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->assertNotSame( array(), $this->reasons_of( $entry ) );
			return;
		}
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertCount( 1, $rows );

		// A later command, wp undo revert for instance, runs in a session with another time zone.
		$wpdb->query( "SET time_zone = '+00:00'" );
		$restored_instant = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT UNIX_TIMESTAMP(%s)', $rows[0]['before']['ts'] ) );

		$this->assertSame( $instant, $restored_instant, 'The entry is ready, but its TIMESTAMP before-image is local text of a time zone the journal does not keep.' );
	}

	// After-images and the connection's character set at close.

	public function test_after_images_read_after_set_charset_changed_the_results_are_true_or_the_entry_is_partial() {
		global $wpdb;
		$table_name = $this->create_table( 'csa', 'k varchar(32) NOT NULL, v varchar(32) NULL, PRIMARY KEY (k)' );
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (k, v) VALUES (%s, %s), (%s, %s)", "caf\u{e9}", "\u{1F600}", 'plain', "\u{1F601}" ) ) );

		$this->started_recorder();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET v = %s", "\u{1F602}" ) );
		// A plugin switches the connection past the query filter after the command's last write.
		$wpdb->set_charset( $wpdb->dbh, 'latin1' );
		$this->recorders[0]->close();
		$wpdb->set_charset( $wpdb->dbh );

		$entry = $this->only_entry();
		if ( ! $this->entry_is_ready( $entry ) ) {
			$this->assertNotSame( array(), $this->reasons_of( $entry ) );
			return;
		}
		$queries = new Package_Queries( $wpdb, new Journal( $wpdb ) );
		$details = ( new Table_Details( $wpdb, $queries ) )->of( $table_name, DB_NAME, 0 );
		$current = array();
		foreach ( $wpdb->get_results( 'SELECT ' . Key_Queries::column_list( $details ) . " FROM {$table_name}", ARRAY_A ) as $row ) {
			$current[ $row['k'] ] = \Tannich\Undo_Command\Row_Image::after_hash( $row );
		}
		foreach ( $this->journal_rows( $entry['id'] ) as $row ) {
			$key = $row['before']['k'];
			$this->assertSame( 'U', $row['operation'], 'The entry is ready and says the row ' . $key . ' is gone, but it exists.' );
			$this->assertSame( bin2hex( $current[ $key ] ), bin2hex( (string) $row['after_hash'] ), 'The entry is ready, but the after-hash of ' . $key . ' is not the hash of the row as it is.' );
		}
	}

	// Journal statements and max_allowed_packet.

	public function test_a_journal_write_with_long_keys_stays_below_the_max_allowed_packet_it_was_sized_for() {
		global $wpdb;
		$max_allowed_packet = 4194304;
		// 64 characters, the longest table name.
		$suffix     = str_pad( 'pkt', 64 - strlen( $wpdb->prefix . 'undo_t_' ), 'x' );
		$table_name = $this->create_table( $suffix, 'id varchar(240) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, v mediumtext CHARACTER SET ascii NULL, PRIMARY KEY (id)' );

		// Rows whose compressed images fill one journal batch of 500 rows, sized for this packet.
		$batch_bytes  = intdiv( $max_allowed_packet - 262144, 2 );
		$target_bytes = intdiv( $batch_bytes, 500 ) - 20;
		$length       = 2000;
		mt_srand( 7 );
		$sample = static function ( $length ) {
			$text = '';
			for ( $index = 0; $index < $length; ++$index ) {
				$text .= dechex( mt_rand( 0, 15 ) );
			}
			return $text;
		};
		do {
			$length      += 20;
			$sample_row   = array(
				'id' => str_repeat( 'k', 240 ),
				'v'  => $sample( $length ),
			);
			$sample_bytes = strlen( \Tannich\Undo_Command\Row_Image::before_data( $sample_row ) );
		} while ( $sample_bytes < $target_bytes );
		for ( $first = 0; $first < 500; $first += 50 ) {
			$values = array();
			for ( $index = $first; $index < $first + 50; ++$index ) {
				$values[] = $wpdb->prepare( '(%s, %s)', str_repeat( 'k', 230 ) . sprintf( '%010d', $index ), $sample( $length - 40 ) );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Values prepared above.
			$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES " . implode( ', ', $values ) ) );
		}

		$journal = new Journal( $wpdb );
		$queries = new Package_Queries( $wpdb, $journal );
		$rows    = new Before_Image( $wpdb, $journal, $queries, new Recording_Limits() );
		$details = ( new Table_Details( $wpdb, $queries ) )->of( $table_name, DB_NAME, 0 );
		$rows->use_session( 'utf8mb4', $max_allowed_packet );
		$result = $rows->read(
			null,
			Statement::quote_identifier( $table_name ),
			$details,
			'D',
			false,
			static function () {
			}
		);
		$this->assertSame( 500, $result['recorded'] );

		$lengths = array();
		$this->add_probe(
			function ( $query ) use ( &$lengths, $journal ) {
				if ( 0 === strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, $journal->rows_table() ) ) {
					$lengths[] = strlen( $query );
				}
				return $query;
			}
		);
		$rows->write_held( 999999 );

		$this->assertNotEmpty( $lengths );
		$this->assertLessThanOrEqual( $max_allowed_packet, max( $lengths ), 'A journal INSERT is longer than the max_allowed_packet its batch was sized for; the server would drop the connection.' );
	}

	// Rows that grow during the command.

	public function test_an_after_image_larger_than_the_fetch_budget_does_not_claim_that_memory_is_close() {
		global $wpdb;
		$table_name = $this->create_table( 'grow', 'id int NOT NULL, v longtext NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'small'), (2, 'small')" ) );

		$this->started_recorder(
			new Recording_Limits(
				Recording_Limits::SIZE_LIMIT,
				null,
				static function () {
					return '8G';
				}
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET v = %s WHERE id = 1", str_repeat( 'x', 9437184 ) ) );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], 'The after-image is only hashed, so its size stops nothing.' );
		$this->assertNotContains( Recording_Limits::MEMORY_WARNING, $this->output_of_kind( 'warning' ), 'With 8 GB of memory, a 9 MB after-image printed that the memory limit is close. Reasons: ' . $entry['partial_reasons'] );
	}

	// UPDATE IGNORE and "Rows matched".

	public function test_an_update_ignore_that_skips_rows_on_duplicate_keys_is_ready_with_the_row_it_changed() {
		global $wpdb;
		$table_name = $this->create_table( 'ign', 'id int NOT NULL, u int NULL, v varchar(8) NULL, PRIMARY KEY (id), UNIQUE KEY u (u)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, u, v) VALUES (1, 1, 'a'), (2, 2, 'b'), (3, 3, 'c'), (4, 4, 'd')" ) );

		$this->started_recorder();
		$wpdb->query( "UPDATE IGNORE {$table_name} SET u = 3, v = 'z' WHERE id IN (1, 2, 3)" );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		// Rows 1 and 2 matched and were skipped on the duplicate key: unchanged, so dropped at close.
		$this->assertSame(
			array( 'c' ),
			array_map(
				static function ( $row ) {
					return $row['before']['v'];
				},
				$rows
			)
		);
	}

	// MariaDB table kinds.

	public function test_an_application_time_table_with_a_without_overlaps_key_records_exact_rows() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'WITHOUT OVERLAPS is a MariaDB feature.' );
		}
		$table_name = $this->create_table( 'appt', 'id int NOT NULL, s date NOT NULL, e date NOT NULL, v varchar(8) NULL, PERIOD FOR p(s, e), PRIMARY KEY (id, p WITHOUT OVERLAPS)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, s, e, v) VALUES (1, '2020-01-01', '2021-01-01', 'a'), (1, '2021-01-01', '2022-01-01', 'b'), (2, '2020-01-01', '2030-01-01', 'c')" ) );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'z' WHERE id = 1" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame(
			array(
				array( 'U', '1', '2020-01-01', 'a' ),
				array( 'U', '1', '2021-01-01', 'b' ),
				array( 'D', '2', '2020-01-01', 'c' ),
			),
			array_map(
				static function ( $row ) {
					return array( $row['operation'], $row['before']['id'], $row['before']['s'], $row['before']['v'] );
				},
				$rows
			)
		);
		foreach ( $rows as $row ) {
			if ( 'U' === $row['operation'] ) {
				$this->assertNotNull( $row['after_hash'] );
			}
		}
	}

	public function test_a_system_versioned_table_with_explicit_row_start_and_end_columns_is_partial_and_the_update_runs() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'System-versioned tables are a MariaDB feature.' );
		}
		$table_name = $this->create_table( 'svx', 'id int NOT NULL, v varchar(8) NULL, rs timestamp(6) GENERATED ALWAYS AS ROW START, re timestamp(6) GENERATED ALWAYS AS ROW END, PERIOD FOR SYSTEM_TIME(rs, re), PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 WITH SYSTEM VERSIONING' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a'), (2, 'b')" ) );

		$this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'z' WHERE id = 1" ) );
		$this->assertSame( 1, $wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" ) );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( Statement::REASON_UNSUPPORTED_STATEMENT, $this->reasons_of( $entry ) );
		$this->assertSame( 'z', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 1" ) );
	}

	public function test_writes_to_a_sequence_make_the_entry_partial_and_fail_as_without_recording() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'Sequences are a MariaDB feature here.' );
		}
		$sequence_name       = $wpdb->prefix . 'undo_t_seq';
		$this->test_tables[] = $sequence_name;
		$this->assertNotFalse( $wpdb->query( 'CREATE SEQUENCE ' . Statement::quote_identifier( $sequence_name ) ) );
		$suppressed = $wpdb->suppress_errors( true );
		$without    = $wpdb->query( 'UPDATE ' . Statement::quote_identifier( $sequence_name ) . ' SET increment = 2' );
		$error      = $wpdb->last_error;

		$this->started_recorder();
		$with       = $wpdb->query( 'UPDATE ' . Statement::quote_identifier( $sequence_name ) . ' SET increment = 2' );
		$with_error = $wpdb->last_error;
		$this->recorders[0]->close();
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( $without, $with );
		$this->assertSame( $error, $with_error );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( 'no_primary_key', $this->reasons_of( $entry ) );
	}

	// FLOAT and DOUBLE values at the edges of their range.

	public function test_float_and_double_extremes_in_a_before_image_write_back_to_the_same_stored_values() {
		global $wpdb;
		$definition = 'id int NOT NULL, f float NULL, d double NULL, fd float(7,3) NULL, dd double(12,4) NULL, PRIMARY KEY (id)';
		$table_name = $this->create_table( 'fx', $definition );
		$snapshot   = $this->create_table( 'fxs', $definition );
		$restored   = $this->create_table( 'fxr', $definition );
		$values     = array(
			'(1, 3.4028234663852886e38, 1.7976931348623157e308, 9999.999, 99999999.9999)',
			'(2, -3.4028234663852886e38, -1.7976931348623157e308, -9999.999, -99999999.9999)',
			'(3, 1.401298464324817e-45, 4.9e-324, 0.001, 0.0001)',
			'(4, 1.1754943508222875e-38, 2.2250738585072014e-308, 1.5, 1.5)',
			'(5, 0.1, 0.1e0 + 0.2e0, 0.1, 0.1)',
			'(6, -0e0, -0e0, -0.0, -0.0)',
			'(7, 16777217, 9007199254740993, 123.456, 12345678.1234)',
			'(8, 1e-7, 123456789012345678, NULL, NULL)',
		);
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, f, d, fd, dd) VALUES " . implode( ', ', $values ) ), $wpdb->last_error );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$snapshot} SELECT * FROM {$table_name}" ) );

		$this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET f = 0, d = 0, fd = 0, dd = 0" );
		$this->recorders[0]->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$rows = $this->journal_rows( $entry['id'] );
		// MariaDB stores -0 as 0, so SET ... = 0 leaves row 6 as it was and the close drops it as unchanged; MySQL keeps -0, a change.
		$expected_ids = self::is_mariadb() ? array( '1', '2', '3', '4', '5', '7', '8' ) : array( '1', '2', '3', '4', '5', '6', '7', '8' );
		$this->assertSame( $expected_ids, array_map( 'strval', array_column( array_column( $rows, 'before' ), 'id' ) ), 'Row 6 holds -0: kept where the server stores -0, dropped as unchanged where it stores 0.' );
		foreach ( $rows as $row ) {
			$before = $row['before'];
			$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$restored} (id, f, d, fd, dd) VALUES (%s, %s, %s, %s, %s)", $before['id'], $before['f'], $before['d'], $before['fd'], $before['dd'] ) ), $wpdb->last_error );
		}
		// NULL values are written back as NULL.
		$wpdb->query( "UPDATE {$restored} r JOIN {$snapshot} s ON s.id = r.id SET r.fd = NULL, r.dd = NULL WHERE s.fd IS NULL" );

		if ( self::is_mariadb() ) {
			// Row 6 was not part of the entry; it is still as it was in the table itself.
			$this->assertNotFalse( $wpdb->query( "INSERT INTO {$restored} SELECT * FROM {$table_name} WHERE id = 6" ) );
		}
		$this->assertSame( '8', $wpdb->get_var( "SELECT COUNT(*) FROM {$restored}" ) );
		$differences = $wpdb->get_results( "SELECT s.id FROM {$snapshot} s JOIN {$restored} r ON r.id = s.id WHERE NOT (s.f <=> r.f AND s.d <=> r.d AND s.fd <=> r.fd AND s.dd <=> r.dd AND CAST(s.f AS DOUBLE) <=> CAST(r.f AS DOUBLE) AND CAST(s.d AS DOUBLE) <=> CAST(r.d AS DOUBLE))", ARRAY_A );
		$this->assertSame( array(), $differences );
	}
}
