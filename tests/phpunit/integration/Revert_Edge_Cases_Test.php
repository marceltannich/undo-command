<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test statements on test tables named by the test itself.

/**
 * Attempts to make wp undo revert overwrite newer data or restore something
 * it should not: keys that the server compares by collation, rows that
 * WordPress reads by a column other than the primary key, rows changed
 * after the command in ways a careless comparison would miss, large entries,
 * column types whose text a careless restore would change, and concurrent
 * writers.
 */
final class Revert_Edge_Cases_Test extends Recording_Test_Case {

	private $posts_to_delete = array();

	public function tear_down() {
		foreach ( $this->posts_to_delete as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->posts_to_delete = array();
		parent::tear_down();
	}

	private function record( callable $writes ) {
		$recorder = $this->started_recorder();
		$writes();
		$this->stop_recorder( $recorder );
		$entries = $this->entries();
		return (int) end( $entries )['id'];
	}

	private function revert( $entry_id, $dry_run = false ) {
		global $wpdb;

		$this->output = array();
		return ( new Restorer( $wpdb, $this->collector() ) )->revert(
			$entry_id,
			$dry_run,
			static function () {
				return true;
			}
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
				return $entry['status'];
			}
		}
		$this->fail( 'No entry ' . $entry_id );
	}

	private function diagnostics() {
		return print_r( $this->output, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
	}

	/*
	 * Keys compared by collation.
	 */

	public function test_a_deleted_row_whose_key_came_back_in_another_case_is_a_key_reused_conflict() {
		global $wpdb;
		$table_name = $this->create_table( 'ci_key', 'k varchar(32) NOT NULL, v varchar(32) NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('abc', 'old'), ('other', 'x')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE k = 'abc'" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		// Another process adds the row again, spelled in upper case. Under the
		// column's collation this is the same key as the deleted row.
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('ABC', 'newer')" );
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertSame( 2, $exit_code, 'The key is taken again, which design.md "Conflicts" calls key reused: exit code 2, not a failed write. ' . $this->diagnostics() );
		$this->assertContains( "Conflict: {$table_name} {\"k\":\"abc\"}: a row with this key was added after the command.", $this->output_of_kind( 'warning' ), $this->diagnostics() );
	}

	public function test_a_deleted_row_whose_key_came_back_with_a_trailing_space_is_a_key_reused_conflict() {
		global $wpdb;
		$table_name = $this->create_table( 'pad_key', 'k varchar(32) NOT NULL, v varchar(32) NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('abc', 'old')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE k = 'abc'" );
			}
		);
		// utf8mb4_unicode_ci pads: 'abc ' and 'abc' are one key.
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('abc ', 'newer')" );
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 2, $exit_code, $this->diagnostics() );
	}

	public function test_an_updated_row_whose_key_changed_case_after_the_command_is_a_conflict() {
		global $wpdb;
		$table_name = $this->create_table( 'ci_upd', 'k varchar(32) NOT NULL, v varchar(32) NULL, PRIMARY KEY (k)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('abc', 'old')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE k = 'abc'" );
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET k = 'ABC' WHERE k = 'abc'" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ABC', $this->rows_of( $table_name, 'k' )[0]['k'] );
	}

	/*
	 * Rows WordPress finds by a column other than the primary key.
	 */

	public function test_a_deleted_post_meta_row_is_not_put_back_in_front_of_a_newer_value_for_the_same_key() {
		global $wpdb;
		$post_id                 = self::factory()->post->create();
		$this->posts_to_delete[] = $post_id;
		add_post_meta( $post_id, 'undo_colour', 'red' );

		$entry_id = $this->record(
			function () use ( $post_id ) {
				delete_post_meta( $post_id, 'undo_colour' );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		// Later, an editor sets the field again: a new meta row, a new meta_id.
		add_post_meta( $post_id, 'undo_colour', 'blue' );
		wp_cache_delete( $post_id, 'post_meta' );
		$this->assertSame( 'blue', get_post_meta( $post_id, 'undo_colour', true ) );

		$exit_code = $this->revert( $entry_id );
		wp_cache_delete( $post_id, 'post_meta' );

		// The re-inserted row has the lower meta_id, so get_post_meta( ..., true )
		// returns it and the editor's newer value is hidden: newer data lost to
		// every reader of the field. Either the undo refuses, or the newer
		// value stays what WordPress reads.
		$this->assertTrue(
			0 !== $exit_code || 'blue' === get_post_meta( $post_id, 'undo_colour', true ),
			sprintf( 'The undo exited %d and get_post_meta() now returns %s instead of the newer value blue. %s', $exit_code, var_export( get_post_meta( $post_id, 'undo_colour', true ), true ), $this->diagnostics() ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test diagnostics.
		);
		$this->assertCount( 1, get_post_meta( $post_id, 'undo_colour', false ), 'A single-valued field must not end up with two rows.' );
	}

	public function test_a_deleted_row_that_collides_on_a_unique_key_with_a_newer_row_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_table( 'uniq', 'id int unsigned NOT NULL AUTO_INCREMENT, name varchar(32) NOT NULL, v varchar(32) NULL, PRIMARY KEY (id), UNIQUE KEY name (name)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, name, v) VALUES (1, 'a', 'old')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
			}
		);
		$wpdb->query( "INSERT INTO {$table_name} (name, v) VALUES ('a', 'newer')" );
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$this->assertNotSame( 0, $exit_code );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
	}

	public function test_a_swap_of_unique_values_within_one_command_is_refused_by_the_database_and_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_table( 'swap', 'id int unsigned NOT NULL, name varchar(32) NOT NULL, PRIMARY KEY (id), UNIQUE KEY name (name)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, name) VALUES (1, 'a'), (2, 'b')" );
		$before   = $this->rows_of( $table_name );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET name = 'tmp' WHERE id = 1" );
				$wpdb->query( "UPDATE {$table_name} SET name = 'a' WHERE id = 2" );
				$wpdb->query( "UPDATE {$table_name} SET name = 'b' WHERE id = 1" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$checksums = $this->checksums( array( $table_name ) );

		// Rows are written back in reverse order of first touch, one at a time:
		// row 2 back to 'b' collides with row 1, which still holds 'b'. A
		// documented limitation of 0.1.0 (design.md "Restore"): the database
		// refuses the write, everything rolls back, and the entry stays ready.
		$this->assertSame( 1, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertNotSame( $before, $this->rows_of( $table_name ) );
		$error = implode( "\n", $this->output_of_kind( 'error' ) );
		$this->assertStringContainsString( "A restore write to table {$table_name} failed: the database refused a duplicate key in index name", $error );
		$this->assertStringNotContainsString( "'b'", $error, 'The message names the index, never the value.' );
	}

	/*
	 * Changes after the command that a careless comparison would miss.
	 */

	public function test_a_row_the_command_inserted_and_someone_then_changed_is_a_conflict() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'ins_changed', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (7, 'from the command')" );
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET v = 'edited later' WHERE id = 7" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
		$this->assertContains( "Conflict: {$table_name} {\"id\":\"7\"}: changed after the command.", $this->output_of_kind( 'warning' ) );
	}

	/**
	 * @dataProvider provide_changes_that_compare_equal_in_sql
	 */
	public function test_a_change_after_the_command_that_sql_compares_as_equal_is_still_a_conflict( $after_command, $later ) {
		global $wpdb;
		$table_name = $this->create_table( 'subtle', 'id int unsigned NOT NULL, v varchar(32) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'start')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name, $after_command ) {
				$wpdb->query( "UPDATE {$table_name} SET v = {$after_command} WHERE id = 1" );
			}
		);
		$wpdb->query( "UPDATE {$table_name} SET v = {$later} WHERE id = 1" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
	}

	public function provide_changes_that_compare_equal_in_sql() {
		return array(
			'empty string, then NULL' => array( "''", 'NULL' ),
			'NULL, then empty string' => array( 'NULL', "''" ),
			'trailing space added'    => array( "'x'", "'x '" ),
			'case changed'            => array( "'abc'", "'ABC'" ),
			'accent changed'          => array( "'e'", "'é'" ),
		);
	}

	/*
	 * Column types whose text a restore could change.
	 */

	public function test_columns_of_many_types_are_restored_exactly_for_updated_and_deleted_rows() {
		global $wpdb;
		$table_name = $this->create_table(
			'types',
			'id int unsigned NOT NULL, f float NULL, d double NULL, n decimal(20,6) NULL, j json NULL, y year NULL, s set(\'a\',\'b\',\'c\') NULL, e enum(\'x\',\'y\') NULL, t time(6) NULL, dt datetime(3) NULL, z datetime NULL, l text CHARACTER SET latin1 NULL, vb varbinary(16) NULL, PRIMARY KEY (id)'
		);
		$wpdb->query( "SET SESSION sql_mode = ''" );
		$this->assertNotFalse(
			$wpdb->query(
				"INSERT INTO {$table_name} VALUES
				(1, 0.1, 0.30000000000000004, 12345678901234.123456, '{\"b\": [1, 2.50, \"x\"], \"a\": null}', 2024, 'a,c', 'y', '-838:59:59.000001', '2024-02-29 23:59:59.999', '0000-00-00 00:00:00', 'caf\\xE9', UNHEX('00C3A9FF')),
				(2, -3.4028235e38, 1e-300, -0.000001, '[]', 1901, '', 'x', '00:00:00', '1000-01-01 00:00:00.000', '2024-00-10 00:00:00', '', UNHEX(''))"
			),
			$wpdb->last_error
		);
		$wpdb->query( "UPDATE {$table_name} SET l = CONVERT(UNHEX('636166C3A9') USING utf8mb4) WHERE id = 1" );
		$before   = $wpdb->get_results( "SELECT id, CAST(f AS DOUBLE) AS f, d, n, j, y, s, e, t, dt, z, HEX(l) AS l, HEX(vb) AS vb FROM {$table_name} ORDER BY id", ARRAY_A );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET f = 2, d = 2, n = 2, j = '{}', y = 2000, s = 'b', e = 'x', t = '01:00:00', dt = NOW(), z = NOW(), l = 'plain', vb = 'x' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ), print_r( $this->entries(), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT id, CAST(f AS DOUBLE) AS f, d, n, j, y, s, e, t, dt, z, HEX(l) AS l, HEX(vb) AS vb FROM {$table_name} ORDER BY id", ARRAY_A ) );
	}

	public function test_bit_columns_are_restored_for_updated_and_deleted_rows() {
		global $wpdb;
		$table_name = $this->create_table( 'bits', 'id int unsigned NOT NULL, b bit(9) NULL, one bit(1) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "INSERT INTO {$table_name} VALUES (1, b'101010101', b'1'), (2, b'0', b'0')" );
		$before   = $wpdb->get_results( "SELECT id, HEX(b) AS b, HEX(one) AS one FROM {$table_name} ORDER BY id", ARRAY_A );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET b = b'1', one = b'0' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		// mysqli returns a BIT value as its decimal text ('341', '0'), and the
		// before-image keeps that text. Written back as a string, '0' becomes
		// the byte 0x30, so the restore can never verify: a ready entry that
		// cannot be undone.
		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT id, HEX(b) AS b, HEX(one) AS one FROM {$table_name} ORDER BY id", ARRAY_A ) );
	}

	public function test_a_composite_key_of_text_and_integer_is_restored() {
		global $wpdb;
		$table_name = $this->create_table( 'composite', 'a varchar(16) NOT NULL, b int NOT NULL, v varchar(16) NULL, PRIMARY KEY (a, b)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
		$wpdb->query( "INSERT INTO {$table_name} (a, b, v) VALUES ('x', 1, 'one'), ('x', 2, 'two'), ('X''y', -5, 'three'), ('ü', 0, 'four')" );
		$before   = $this->rows_of( $table_name, 'a, b' );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE b <> 2" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE a = 'x' AND b = 2" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->rows_of( $table_name, 'a, b' ) );
	}

	/*
	 * Large entries.
	 */

	public function test_an_entry_of_more_than_500_rows_is_restored() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'many', 1300 );
		$before     = $this->rows_of( $table_name );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = CONCAT('changed ', id) WHERE id <= 1100" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id > 1100" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_one_conflict_on_the_last_page_of_a_large_entry_blocks_every_row() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'many_conflict', 1300 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		// seq 1 is read last: the journal is read newest first.
		$wpdb->query( "UPDATE {$table_name} SET v = 'newer' WHERE id = 1" );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $entry_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
	}

	public function test_before_images_of_more_than_4_mb_are_restored_in_batches() {
		global $wpdb;
		$table_name = $this->create_table( 'wide', 'id int unsigned NOT NULL, data longblob NULL, PRIMARY KEY (id)' );
		for ( $id = 1; $id <= 6; ++$id ) {
			// Random bytes do not compress, so each before-image stays near 1.5 MB.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, data) VALUES (%d, UNHEX(%s))", $id, bin2hex( random_bytes( 1536 * 1024 ) ) ) );
		}
		$before   = $wpdb->get_results( "SELECT id, SHA1(data) AS h FROM {$table_name} ORDER BY id", ARRAY_A );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET data = 'small' WHERE id <= 4" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id > 4" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ), print_r( $this->entries(), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT id, SHA1(data) AS h FROM {$table_name} ORDER BY id", ARRAY_A ) );
	}

	/*
	 * Entries that overlap.
	 */

	public function test_an_older_entry_is_refused_while_a_later_partial_entry_holds_the_same_row() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'later_partial', 2 );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id = 1" );
			}
		);
		$second_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'second' WHERE id = 1" );
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( 'COMMIT' );
			}
		);
		$this->assertSame( 'partial', $this->status_of( $second_id ) );
		$checksums = $this->checksums( array( $table_name ) );

		$this->assertSame( 2, $this->revert( $first_id ) );
		$this->assertSame( $checksums, $this->checksums( array( $table_name ) ) );
	}

	public function test_an_older_entry_on_other_rows_is_restored_while_a_later_entry_stays() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'later_other', 3 );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
			}
		);
		$this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'second' WHERE id = 2" );
			}
		);

		$this->assertSame( 0, $this->revert( $first_id ), $this->diagnostics() );
		$this->assertSame(
			array(
				array(
					'id' => '1',
					'v'  => 'value 1',
				),
				array(
					'id' => '2',
					'v'  => 'second',
				),
				array(
					'id' => '3',
					'v'  => 'value 3',
				),
			),
			$this->rows_of( $table_name )
		);
	}

	public function test_a_key_the_command_deleted_and_a_later_entry_inserted_must_be_undone_in_order() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'reinsert', 2 );
		$before     = $this->rows_of( $table_name );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
			}
		);
		$second_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'reinserted')" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $second_id ) );

		$this->assertSame( 2, $this->revert( $first_id ) );
		$this->assertSame( 0, $this->revert( $second_id ), $this->diagnostics() );
		$this->assertSame( 0, $this->revert( $first_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	/*
	 * Concurrent writers.
	 */

	public function test_a_row_locked_by_another_connection_makes_the_undo_wait_and_then_change_nothing() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'locked', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$other      = $this->second_connection();
		$this->assertTrue( $other->query( 'START TRANSACTION' ) );
		$this->assertNotFalse( $other->query( "SELECT * FROM {$table_name} WHERE id = 2 FOR UPDATE" ) );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$checksums_before = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = DEFAULT' );
		$this->assertTrue( $other->query( 'ROLLBACK' ) );
		$other->close();
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( $checksums_before, $this->checksums( array( $table_name ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
	}

	public function test_a_deleted_row_with_the_auto_increment_key_zero_is_restored_with_key_zero() {
		global $wpdb;
		$table_name = $this->create_table( 'ai_zero', 'id int unsigned NOT NULL AUTO_INCREMENT, v varchar(16) NULL, PRIMARY KEY (id)' );
		$wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (0, 'zero'), (5, 'five')" );
		$wpdb->query( "SET SESSION sql_mode = ''" );
		$before   = $this->rows_of( $table_name );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 0" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		// In the SQL modes WordPress sets, an INSERT of 0 into an
		// AUTO_INCREMENT column takes the next value instead.
		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->rows_of( $table_name ) );
	}

	public function test_a_table_dropped_after_the_command_refuses_with_exit_code_one_and_names_it() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dropped', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$wpdb->query( "DROP TABLE {$table_name}" );

		$this->assertSame( 1, $this->revert( $entry_id ) );
		$this->assertStringContainsString( $table_name, implode( "\n", $this->output_of_kind( 'error' ) ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
	}

	public function test_a_revert_run_inside_a_recorded_command_makes_that_entry_partial() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'nested', 1 );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$outer_id   = $this->record(
			function () use ( $first_id ) {
				$this->assertSame( 0, $this->revert( $first_id ), $this->diagnostics() );
			}
		);

		$this->assertNotSame( $first_id, $outer_id, 'The command around the revert has an entry of its own.' );
		$this->assertSame( 'partial', $this->status_of( $outer_id ), 'The revert writes inside a transaction; the command around it must not claim it can be undone.' );
	}
}
