<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself or by the journal.

/**
 * Attacks on the unchanged-row rule and the row-count check: values whose
 * text is equal while the stored value is not, statements that fail
 * halfway, the memory guard partway through the after-images, newer entries
 * that changed a row and changed it back, and journal rows added between the
 * checks of a revert.
 */
final class Unchanged_Rows_Edge_Cases_Test extends Recording_Test_Case {

	private function record( callable $writes, $limits = null ) {
		$recorder = $this->started_recorder( $limits );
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

	private function entry_of( $entry_id ) {
		foreach ( $this->entries() as $entry ) {
			if ( (int) $entry['id'] === (int) $entry_id ) {
				return $entry;
			}
		}
		$this->fail( 'No entry ' . $entry_id );
	}

	private function keys_and_operations( $entry_id ) {
		$keys = array();
		foreach ( $this->journal_rows( $entry_id ) as $row ) {
			$keys[] = $row['table_name'] . ' ' . $row['pk_json'] . ' ' . $row['operation'];
		}
		return $keys;
	}

	private function assert_counts_match_the_journal( array $entry ) {
		$journal_rows = $this->journal_rows( $entry['id'] );
		$this->assertSame( (string) count( $journal_rows ), (string) $entry['row_count'], 'row_count names rows the journal does not hold.' );
		$this->assertSame( (string) array_sum( array_map( 'strlen', array_filter( array_column( $journal_rows, 'before_data' ) ) ) ), (string) $entry['byte_count'], 'byte_count counts rows the journal does not hold.' );
	}

	private function diagnostics() {
		return print_r( $this->output, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
	}

	private function rows_table() {
		global $wpdb;
		return Statement::quote_identifier( ( new Journal( $wpdb ) )->rows_table() );
	}

	private function dump( $table_name, $columns = '*' ) {
		global $wpdb;
		return $wpdb->get_results( "SELECT {$columns} FROM {$table_name} ORDER BY id", ARRAY_A );
	}

	/*
	 * Values whose text reads back the same while the stored value differs.
	 * Before this goal the row stayed in the entry as `U` and the restore
	 * wrote the text back, which gave the original stored value again. Now
	 * the row is dropped as unchanged and the undo leaves the new value.
	 */

	public function test_an_enum_set_to_its_error_value_is_put_back_by_the_undo() {
		global $wpdb;
		$table_name = $this->create_table( 'enum_error', "id int NOT NULL, e enum('', 'a') NULL, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, e) VALUES (1, '')" ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT e + 0 FROM {$table_name} WHERE id = 1" ), 'Fixture: the empty string member has index 1.' );
		$before = $this->dump( $table_name, 'id, e, e + 0 AS e_index' );

		// WordPress turns strict mode off, so an invalid value becomes the error value '' with index 0 and a warning.
		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET e = 'not a member' WHERE id = 1" );
			}
		);
		$this->assertSame( '0', $wpdb->get_var( "SELECT e + 0 FROM {$table_name} WHERE id = 1" ), 'Fixture: the command stored the error value.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'], 'The entry claims to hold every change.' );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name, 'id, e, e + 0 AS e_index' ), 'The undo of a ready entry left the ENUM at its error value.' );
	}

	// SET('', 'a'): adding the member '' to the empty set prints '' before and after, so the row must not be taken as unchanged.
	public function test_a_set_that_gained_its_empty_string_member_is_put_back_by_the_undo() {
		global $wpdb;
		$table_name = $this->create_table( 'set_gain', "id int NOT NULL, s set('', 'a') NULL, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, s) VALUES (1, 0)" ) );
		$before = $this->dump( $table_name, 'id, s, s + 0 AS s_bits' );
		$this->assertSame( '0', $before[0]['s_bits'], 'Fixture: the row holds the empty set.' );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET s = 1 WHERE id = 1" );
			}
		);
		$this->assertSame( '1', $wpdb->get_var( "SELECT s + 0 FROM {$table_name} WHERE id = 1" ), 'Fixture: the command added the empty-string member.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name, 'id, s, s + 0 AS s_bits' ), 'The undo of a ready entry left the empty-string member the command added.' );
	}

	/**
	 * docs/limitations.md "The empty-string member of a SET column": SET('', 'a') holds the member '' as bit 1 and the empty set as 0.
	 * Both print as ''. The row stays in the entry (a table with a SET column), and the restore writes '' back, which stores 0.
	 */
	public function test_a_set_whose_empty_string_member_was_removed_keeps_the_empty_set_after_the_undo() {
		global $wpdb;
		$table_name = $this->create_table( 'set_empty', "id int NOT NULL, s set('', 'a') NULL, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, s) VALUES (1, 1)" ) );
		$before = $this->dump( $table_name, 'id, s, s + 0 AS s_bits' );
		$this->assertSame( '1', $before[0]['s_bits'], 'Fixture: the row holds the member that prints as an empty string.' );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET s = 0 WHERE id = 1" );
			}
		);
		$this->assertSame( '0', $wpdb->get_var( "SELECT s + 0 FROM {$table_name} WHERE id = 1" ), 'Fixture: the command stored the empty set.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
		$this->assertSame( array( $table_name . ' {"id":"1"} U' ), $this->keys_and_operations( $entry_id ), 'Rows of a table with a SET column are never dropped.' );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( array( '1', '', '0' ), array_values( $this->dump( $table_name, 'id, s, s + 0 AS s_bits' )[0] ), 'As documented, the empty-string member is not put back.' );
	}

	public function test_rows_of_a_table_with_an_enum_column_that_a_command_left_alone_are_kept_and_restored_unchanged() {
		global $wpdb;
		$table_name = $this->create_table( 'enum_kept', "id int NOT NULL, e enum('x', 'y') NOT NULL, v varchar(16) NOT NULL, PRIMARY KEY (id)" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, e, v) VALUES (1, 'x', 'needle'), (2, 'y', 'plain'), (3, 'x', 'plain')" ) );
		$before = $this->dump( $table_name, 'id, e, e + 0 AS e_index, v' );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'needle', 'haystack')" );
			}
		);
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
		$this->assertCount( 3, $this->journal_rows( $entry_id ), 'Rows of a table with an ENUM column are never dropped as unchanged.' );
		$this->assert_counts_match_the_journal( $this->entry_of( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name, 'id, e, e + 0 AS e_index, v' ) );
	}

	/**
	 * docs/limitations.md "JSON number types on MySQL": when the text of every value is as before the command, the row is dropped as
	 * unchanged and the undo does not write it, so the number keeps the type the command gave it.
	 */
	public function test_a_json_number_whose_type_changed_from_double_to_decimal_keeps_its_new_type_after_the_undo() {
		global $wpdb;
		if ( self::is_mariadb() ) {
			$this->markTestSkipped( 'MariaDB stores JSON as text, so the text is the value.' );
		}
		$table_name = $this->create_table( 'json_type', 'id int NOT NULL, j json NULL, v varchar(8) NOT NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, j, v) VALUES (1, '1.0', 'a')" ) );
		$before = $this->dump( $table_name, 'id, j, v' );
		$this->assertSame( 'DOUBLE', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ) );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				// The server compares JSON 1.0 with 1.0 as equal and skips a row where only j changes, so v changes with it and goes back afterwards.
				$wpdb->query( "UPDATE {$table_name} SET j = CAST(1.0 AS JSON), v = 'x' WHERE id = 1" );
				$wpdb->query( "UPDATE {$table_name} SET v = 'a' WHERE id = 1" );
			}
		);
		$this->assertSame( 'DECIMAL', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ), 'Fixture: the command changed the stored type.' );
		$entry = $this->entry_of( $entry_id );
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( '0', (string) $entry['row_count'] );
		$this->assertSame( array(), $this->journal_rows( $entry_id ), 'Every value prints as before, so the row is dropped as unchanged.' );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name, 'id, j, v' ), 'The text of every value is as before the command.' );
		$this->assertSame( 'DECIMAL', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ), 'As documented, the type of the JSON number is not put back.' );
	}

	/**
	 * docs/limitations.md "JSON number types on MySQL": when another column of the row changed, the row is kept, the undo
	 * writes the whole row back, and MySQL parses the printed text '1.0' again as a DOUBLE, so the type is put back.
	 */
	public function test_a_json_number_whose_type_changed_in_a_row_that_really_changed_gets_its_type_back_after_the_undo() {
		global $wpdb;
		if ( self::is_mariadb() ) {
			$this->markTestSkipped( 'MariaDB stores JSON as text, so the text is the value.' );
		}
		$table_name = $this->create_table( 'json_kept', 'id int NOT NULL, j json NULL, v varchar(8) NOT NULL, PRIMARY KEY (id)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, j, v) VALUES (1, '1.0', 'a')" ) );
		$before = $this->dump( $table_name, 'id, j, v' );
		$this->assertSame( 'DOUBLE', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ) );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET j = CAST(1.0 AS JSON), v = 'x' WHERE id = 1" );
			}
		);
		$this->assertSame( 'DECIMAL', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ), 'Fixture: the command changed the stored type.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
		$this->assertSame( array( $table_name . ' {"id":"1"} U' ), $this->keys_and_operations( $entry_id ), 'v changed, so the row is kept.' );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name, 'id, j, v' ), 'The text of every value is as before the command.' );
		$this->assertSame( 'DOUBLE', $wpdb->get_var( "SELECT JSON_TYPE(j) FROM {$table_name} WHERE id = 1" ), 'The undo wrote the row, so the JSON number has its type from before the command again.' );
	}

	/*
	 * Statements that fail halfway.
	 */

	public function test_a_myisam_update_that_fails_halfway_keeps_the_row_it_changed() {
		global $wpdb;
		$table_name = $this->create_table( 'myisam_half', 'id int NOT NULL, u int NOT NULL, PRIMARY KEY (id), UNIQUE KEY u (u)', 'ENGINE=MyISAM DEFAULT CHARSET=utf8mb4' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, u) VALUES (1, 100), (2, 10), (3, 20)" ) );

		// Row 1 becomes 110; row 2 would become 20, which row 3 still holds, so the statement stops there. MyISAM keeps row 1.
		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$suppressed = $wpdb->suppress_errors( true );
				$wpdb->query( "UPDATE {$table_name} SET u = u + 10" );
				$wpdb->suppress_errors( $suppressed );
			}
		);
		$this->assertSame( array( '110', '10', '20' ), $wpdb->get_col( "SELECT u FROM {$table_name} ORDER BY id" ), 'Fixture: MyISAM kept the first row of the failed statement.' );

		$entry = $this->entry_of( $entry_id );
		$keys  = $this->keys_and_operations( $entry_id );
		$this->assertContains( $table_name . ' {"id":"1"} U', $keys, 'The row the failed statement did change was dropped. Entry: ' . print_r( $entry, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
		$this->assertNotContains( $table_name . ' {"id":"2"} U', $keys );
		$this->assertNotContains( $table_name . ' {"id":"3"} U', $keys );
		$this->assert_counts_match_the_journal( $entry );
	}

	public function test_an_innodb_update_that_fails_halfway_records_no_row_and_its_undo_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_table( 'innodb_half', 'id int NOT NULL, u int NOT NULL, PRIMARY KEY (id), UNIQUE KEY u (u)' );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (id, u) VALUES (1, 100), (2, 10), (3, 20)" ) );
		$before = $this->dump( $table_name );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$suppressed = $wpdb->suppress_errors( true );
				$wpdb->query( "UPDATE {$table_name} SET u = u + 10" );
				$wpdb->suppress_errors( $suppressed );
			}
		);
		$this->assertSame( $before, $this->dump( $table_name ), 'Fixture: InnoDB rolled the failed statement back.' );

		$entry = $this->entry_of( $entry_id );
		$this->assertSame( array(), $this->journal_rows( $entry_id ), 'Rows a failed statement left as they were are unchanged.' );
		$this->assert_counts_match_the_journal( $entry );
		if ( Journal::STATUS_READY === $entry['status'] ) {
			$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
			$this->assertSame( $before, $this->dump( $table_name ) );
		}
	}

	/*
	 * The memory guard partway through the after-images.
	 */

	public function test_the_memory_guard_partway_through_the_after_images_drops_only_rows_it_read() {
		global $wpdb;
		$first    = $this->create_numbered_table( 'guard_first', 4 );
		$second   = $this->create_numbered_table( 'guard_second', 3 );
		$journal  = new Journal( $wpdb );
		$in_close = false;
		$at_limit = false;
		$limits   = new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () use ( &$at_limit ) {
				return $at_limit ? Recording_Limits::memory_threshold( 1073741824 ) : 0;
			},
			static function () {
				return '1G';
			}
		);

		$recorder = $this->started_recorder( $limits );
		$wpdb->query( "UPDATE {$first} SET v = REPLACE(v, 'value 2', 'two')" );
		$wpdb->query( "UPDATE {$second} SET v = REPLACE(v, 'value 3', 'three')" );
		// After the journal insert at close, the first read of the second table is its after-image key read: the guard fires before its rows are read.
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $journal, $second, &$in_close, &$at_limit ) {
				if ( 0 === strpos( $query, 'INSERT INTO ' ) && false !== strpos( $query, $journal->rows_table() ) ) {
					$in_close = true;
				} elseif ( $in_close && 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, $second ) ) {
					$at_limit = true;
				}
				return $query;
			}
		);
		$recorder->close();

		$this->assertTrue( $at_limit, 'Fixture: the guard fired at the second table.' );
		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
		$this->assertContains( 'size_limit', $this->reasons_of( $entry ) );
		$rows = $this->journal_rows( $entry['id'] );
		$this->assertSame(
			array(
				$first . ' {"id":"2"} U',
				$second . ' {"id":"1"} U',
				$second . ' {"id":"2"} U',
				$second . ' {"id":"3"} U',
			),
			$this->keys_and_operations( $entry['id'] ),
			'Unchanged rows of the table read are dropped; rows never read are kept.'
		);
		$this->assertNotNull( $rows[0]['after_hash'] );
		$this->assertSame( array( null, null, null ), array_column( array_slice( $rows, 1 ), 'after_hash' ) );
		$this->assert_counts_match_the_journal( $entry );
	}

	/*
	 * Counts from memory over several journal batches.
	 */

	public function test_counts_from_memory_match_the_journal_after_drops_across_batches() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'batches', 1203 );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = IF(MOD(id, 3) = 0, CONCAT(v, ' changed'), v)" );
			}
		);

		$entry = $this->entry_of( $entry_id );
		$this->assertSame( Journal::STATUS_READY, $entry['status'] );
		$this->assertSame( '401', (string) $entry['row_count'] );
		$this->assert_counts_match_the_journal( $entry );
		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name} WHERE v LIKE '% changed'" ) );
	}

	/*
	 * Upserts and REPLACE that leave a row as it was.
	 */

	public function test_an_upsert_that_writes_the_same_values_is_dropped_and_one_that_changes_a_row_is_kept() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'upsert', 3 );
		$before     = $this->dump( $table_name );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'value 1') ON DUPLICATE KEY UPDATE v = 'value 1'" );
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'x') ON DUPLICATE KEY UPDATE v = 'upserted'" );
			}
		);

		$entry = $this->entry_of( $entry_id );
		$this->assertSame( Journal::STATUS_READY, $entry['status'], $this->diagnostics() );
		$this->assertSame( array( $table_name . ' {"id":"2"} U' ), $this->keys_and_operations( $entry_id ) );
		$this->assert_counts_match_the_journal( $entry );
		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name ) );
	}

	public function test_a_replace_with_the_same_values_is_dropped_and_its_undo_changes_nothing() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'replace_same', 3 );
		$before     = $this->dump( $table_name );

		$entry_id = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "REPLACE INTO {$table_name} (id, v) VALUES (2, 'value 2')" );
			}
		);

		$entry = $this->entry_of( $entry_id );
		$this->assert_counts_match_the_journal( $entry );
		if ( Journal::STATUS_READY === $entry['status'] ) {
			$this->assertSame( array(), $this->journal_rows( $entry_id ) );
			$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		}
		$this->assertSame( $before, $this->dump( $table_name ) );
	}

	/*
	 * Older entries undone after a newer one touched the same rows.
	 */

	public function test_a_newer_entry_that_changed_a_row_and_changed_it_back_does_not_block_the_older_entry() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'older', 3 );
		$before     = $this->dump( $table_name );

		$older = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'older' WHERE id = 1" );
			}
		);
		$newer = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'newer' WHERE id = 1" );
				$wpdb->query( "UPDATE {$table_name} SET v = 'newer' WHERE id = 2" );
				$wpdb->query( "UPDATE {$table_name} SET v = 'older' WHERE id = 1" );
			}
		);
		$this->assertSame( array( $table_name . ' {"id":"2"} U' ), $this->keys_and_operations( $newer ) );

		$this->assertSame( 0, $this->revert( $older ), $this->diagnostics() );
		$this->assertSame( 'value 1', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 1" ) );
		$this->assertSame( 0, $this->revert( $newer ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name ) );
	}

	public function test_undoing_the_newer_entry_after_the_older_one_restores_every_table() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'both', 3 );
		$before     = $this->dump( $table_name );

		$older = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'older' WHERE id IN (1, 2)" );
			}
		);
		$newer = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'older', 'newer')" );
			}
		);
		$this->assertSame( array( $table_name . ' {"id":"1"} U', $table_name . ' {"id":"2"} U' ), $this->keys_and_operations( $newer ) );

		$this->assertSame( 2, $this->revert( $older ), 'The newer entry changed both rows, so the older one waits. ' . $this->diagnostics() );
		$this->assertSame( 0, $this->revert( $newer ), $this->diagnostics() );
		$this->assertSame( 0, $this->revert( $older ), $this->diagnostics() );
		$this->assertSame( $before, $this->dump( $table_name ) );
	}

	/*
	 * Journal rows added between the checks of a revert.
	 */

	private function two_row_entry( $table_name ) {
		global $wpdb;
		return $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id IN (1, 2)" );
			}
		);
	}

	private function journal_row_of_id_3_sql( $entry_id, $table_name ) {
		global $wpdb;
		$row     = $wpdb->get_row( "SELECT * FROM {$table_name} WHERE id = 3", ARRAY_A );
		$planted = array(
			'id' => '3',
			'v'  => 'planted',
		);
		return $wpdb->prepare( "INSERT INTO {$this->rows_table()} (entry_id, seq, table_name, pk_json, operation, before_data, after_hash) VALUES (%d, 100, %s, %s, 'U', UNHEX(%s), UNHEX(%s))", $entry_id, $table_name, Row_Image::pk_json( $row, array( 'id' ) ), bin2hex( Row_Image::before_data( $planted ) ), bin2hex( Row_Image::after_hash( $row ) ) );
	}

	public function test_a_journal_row_added_between_the_count_and_the_row_checks_is_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'added_between', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$other      = $this->second_connection();
		$insert     = $this->journal_row_of_id_3_sql( $entry_id, $table_name );
		$done       = false;
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $other, $insert, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'SELECT id, seq, table_name' ) ) {
					$done = true;
					$other->query( $insert );
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assertTrue( $done, 'Fixture: the row checks read the journal.' );
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertStringContainsString( 'its row count is 2', implode( "\n", $this->output_of_kind( 'error' ) ) );
		$this->assertSame( array( 'changed', 'changed', 'value 3' ), $wpdb->get_col( "SELECT v FROM {$table_name} ORDER BY id" ), 'The revert wrote a row.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}

	public function test_a_journal_row_added_before_the_transaction_reads_the_rows_rolls_the_restore_back() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'added_in_tx', 3 );
		$entry_id   = $this->two_row_entry( $table_name );
		$other      = $this->second_connection();
		$insert     = $this->journal_row_of_id_3_sql( $entry_id, $table_name );
		$done       = false;
		$this->add_filter_after_the_recorder(
			static function ( $query ) use ( $other, $insert, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'START TRANSACTION' ) ) {
					$done = true;
					$other->query( $insert );
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assertTrue( $done, 'Fixture: the restore started its transaction.' );
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( array( 'changed', 'changed', 'value 3' ), $wpdb->get_col( "SELECT v FROM {$table_name} ORDER BY id" ), 'The planted row was written, or a row was restored.' );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}

	public function test_a_row_count_raised_by_hand_on_a_zero_row_entry_is_refused() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'zero_raised', 3 );
		$entry_id   = $this->record(
			static function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = REPLACE(v, 'absent', 'present')" );
			}
		);
		$this->assertSame( '0', (string) $this->entry_of( $entry_id )['row_count'] );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . ' SET row_count = 5 WHERE id = %d', $entry_id ) );

		$this->assertSame( 1, $this->revert( null, true ), $this->diagnostics() );
		$this->assertStringContainsString( 'has 0 rows in the journal, but its row count is 5', implode( "\n", $this->output_of_kind( 'error' ) ) );
		$this->assertSame( 1, $this->revert( null ), $this->diagnostics() );
		$this->assertSame( Journal::STATUS_READY, $this->entry_of( $entry_id )['status'] );
	}
}
