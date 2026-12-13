<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Recorder;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions -- Test statements on test tables named by the test itself, and second connections.

/**
 * Single-row upserts against the real wpdb: the read of the row they may
 * collide with, the keys and collations it accepts, and the result check
 * (docs/design.md "Upserts").
 */
final class Upsert_Recording_Test extends Recording_Test_Case {

	/**
	 * A table `(id auto_increment, k <key column> UNIQUE, v varchar(64))`.
	 */
	private function create_keyed_table( $suffix, $key_definition, $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' ) {
		return $this->create_table( $suffix, 'id bigint unsigned NOT NULL AUTO_INCREMENT, k ' . $key_definition . ', v varchar(64) NULL, PRIMARY KEY (id), UNIQUE KEY k (k)', $options );
	}

	private function journal_of_only_entry() {
		$entry = $this->only_entry();
		return array( $entry, $this->journal_rows( $entry['id'] ) );
	}

	private function upsert( $table_name, $key_literal, $value = 'new' ) {
		global $wpdb;
		return $wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ({$key_literal}, '{$value}') ON DUPLICATE KEY UPDATE v = VALUES(v)" );
	}

	// The read and the result.

	public function test_an_upsert_that_updates_records_the_row_as_it_was_before_with_operation_u() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'update', 'varchar(32) NOT NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'old')" );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'U', $rows[0]['operation'] );
		$this->assertSame(
			array(
				'id' => '1',
				'k'  => 'a',
				'v'  => 'old',
			),
			$rows[0]['before']
		);
	}

	public function test_an_upsert_that_inserts_records_the_new_row_with_operation_i() {
		$table_name = $this->create_keyed_table( 'insert', 'varchar(32) NOT NULL', 'ENGINE=InnoDB AUTO_INCREMENT=30 DEFAULT CHARSET=utf8mb4' );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"30"}' ), array_column( $rows, 'pk_json' ) );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
		$this->assertNull( $rows[0]['before_data'] );
	}

	public function test_the_read_runs_in_the_upserts_own_filter_so_a_later_change_is_not_in_the_before_image() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'own', 'varchar(32) NOT NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'old')" );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$other = $this->second_connection();
		$other->query( "UPDATE {$table_name} SET v = 'other' WHERE k = 'a'" );
		$other->close();
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		list( , $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'old', $rows[0]['before']['v'] );
	}

	public function test_an_upsert_whose_colliding_row_another_connection_deletes_before_it_runs_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'race_delete', 'varchar(32) NOT NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'old')" );

		$recorder = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name ) {
				if ( 0 === strpos( $query, "INSERT INTO {$table_name}" ) ) {
					$other = $this->second_connection();
					$other->query( "DELETE FROM {$table_name} WHERE k = 'a'" );
					$other->close();
				}
				return $query;
			}
		);
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry ) = $this->journal_of_only_entry();
		$this->assertContains( Recorder::REASON_ROWS_MISMATCH, $this->reasons_of( $entry ) );
	}

	/**
	 * @dataProvider colliding_rows_another_connection_inserts
	 */
	public function test_a_colliding_row_another_connection_inserts_before_the_upsert_runs_gives_rows_mismatch( $value ) {
		$table_name = $this->create_keyed_table( 'race_insert', 'varchar(32) NOT NULL' );

		$recorder = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name, $value ) {
				if ( 0 === strpos( $query, "INSERT INTO {$table_name}" ) ) {
					$other = $this->second_connection();
					$other->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', '{$value}')" );
					$other->close();
				}
				return $query;
			}
		);
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry ) = $this->journal_of_only_entry();
		$this->assertSame( array( Recorder::REASON_ROWS_MISMATCH ), $this->reasons_of( $entry ) );
	}

	public function colliding_rows_another_connection_inserts() {
		return array(
			'with another value, so the upsert changes it (2)' => array( 'other' ),
			'with the same value, so the upsert changes nothing (0)' => array( 'new' ),
		);
	}

	public function test_an_upsert_whose_updated_row_another_connection_deletes_before_close_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'gone', 'varchar(32) NOT NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'old')" );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$wpdb->get_var( 'SELECT 1' );
		$other = $this->second_connection();
		$other->query( "DELETE FROM {$table_name} WHERE k = 'a'" );
		$other->close();
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( Recorder::REASON_ROWS_MISMATCH ), $this->reasons_of( $entry ) );
		$this->assertSame( array( 'D' ), array_column( $rows, 'operation' ) );
	}

	// What the read refuses.

	/**
	 * @dataProvider refused_keys
	 */
	public function test_an_upsert_whose_read_cannot_be_exact_gives_unsupported_statement_and_no_before_image( $key_definition, $existing_key, $upsert_key ) {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'refused', $key_definition );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ({$existing_key}, 'old')" );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, $upsert_key );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function refused_keys() {
		return array(
			'CHAR'                     => array( 'char(8) NOT NULL', "'a'", "'a'" ),
			'DECIMAL'                  => array( 'decimal(6,2) NOT NULL', '1.5', '1.5' ),
			'DATE'                     => array( 'date NOT NULL', "'2026-01-01'", "'2026-01-01'" ),
			'VARBINARY'                => array( 'varbinary(8) NOT NULL', "'a'", "'a'" ),
			'a VARCHAR value too long' => array( 'varchar(3) NOT NULL', "'abc'", "'abcd'" ),
			'a non-canonical integer'  => array( 'int NOT NULL', '7', "'007'" ),
			'an integer out of range'  => array( 'tinyint NOT NULL', '1', '300' ),
		);
	}

	public function test_a_unique_key_with_a_column_missing_from_the_list_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_table( 'missing', 'id int unsigned NOT NULL AUTO_INCREMENT, a varchar(8) NOT NULL, b varchar(8) NOT NULL DEFAULT \'\', v varchar(8) NULL, PRIMARY KEY (id), UNIQUE KEY ab (a, b)' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (a, v) VALUES ('x', 'v') ON DUPLICATE KEY UPDATE v = VALUES(v)" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_a_unique_key_on_a_column_prefix_gives_unsupported_statement() {
		$table_name = $this->create_table( 'prefix', 'id int unsigned NOT NULL AUTO_INCREMENT, k varchar(64) NOT NULL, v varchar(64) NULL, PRIMARY KEY (id), UNIQUE KEY k (k(8))' );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_two_rows_found_give_unsupported_statement_and_no_before_image() {
		global $wpdb;
		$table_name = $this->create_table( 'two', 'id int unsigned NOT NULL, k varchar(8) NOT NULL, v varchar(8) NULL, PRIMARY KEY (id), UNIQUE KEY k (k)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, k, v) VALUES (1, 'a', 'one'), (2, 'b', 'two')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (id, k, v) VALUES (1, 'b', 'new') ON DUPLICATE KEY UPDATE v = VALUES(v)" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_on_duplicate_key_update_that_names_a_primary_key_column_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'pkset', 'varchar(32) NOT NULL' );
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'old')" );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('a', 'new') ON DUPLICATE KEY UPDATE id = id + 100" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	// Collations: the read finds exactly the row the unique index finds.

	/**
	 * @dataProvider collations
	 */
	public function test_the_read_compares_as_the_unique_index_compares( $key_definition, $existing_key, $upsert_key, $collides, $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' ) {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'collation', $key_definition, $options );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ({$existing_key}, 'old')" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, $upsert_key );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( $collides ? 'U' : 'I' ), array_column( $rows, 'operation' ) );
		$this->assertCount( $collides ? 1 : 2, $this->rows_of( $table_name ) );
	}

	public function collations() {
		return array(
			'case-insensitive finds Foo for foo'     => array( 'varchar(32) COLLATE utf8mb4_unicode_520_ci NOT NULL', "'foo'", "'Foo'", true ),
			'utf8mb4_bin does not find Foo for foo'  => array( 'varchar(32) COLLATE utf8mb4_bin NOT NULL', "'foo'", "'Foo'", false ),
			'PAD SPACE finds a for a with a space'   => array( 'varchar(32) COLLATE utf8mb4_unicode_520_ci NOT NULL', "'a'", "'a '", true ),
			'accent-insensitive finds e for e acute' => array( 'varchar(32) COLLATE utf8mb4_unicode_520_ci NOT NULL', "'e'", "'\u{E9}'", true ),
			'a latin1 column with a utf8mb4 client'  => array( 'varchar(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL', "'\u{E4}'", "'\u{C4}'", true ),
		);
	}

	public function test_a_no_pad_collation_does_not_find_a_for_a_with_a_space() {
		if ( self::is_mariadb() ) {
			$this->markTestSkipped( 'utf8mb4_0900_ai_ci is a MySQL 8.0 collation.' );
		}
		$this->test_the_read_compares_as_the_unique_index_compares( 'varchar(32) COLLATE utf8mb4_0900_ai_ci NOT NULL', "'a'", "'a '", false );
	}

	// Triggers and foreign keys of both events (criterion 1).

	public function test_an_after_update_trigger_alone_makes_an_upsert_partial() {
		global $wpdb;
		$table_name = $this->create_keyed_table( 'trig', 'varchar(32) NOT NULL' );
		$this->assertNotFalse( $wpdb->query( "CREATE TRIGGER {$table_name}_au AFTER UPDATE ON {$table_name} FOR EACH ROW SET @undo_test_trigger = 1" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$this->upsert( $table_name, "'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'trigger' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_on_update_cascade_child_makes_an_upsert_into_the_parent_partial() {
		global $wpdb;
		$parent = $this->create_keyed_table( 'parent', 'varchar(32) NOT NULL' );
		$this->create_table( 'child', "id int unsigned NOT NULL, parent_id bigint unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (parent_id) REFERENCES {$parent} (id) ON UPDATE CASCADE" );

		$recorder = $this->started_recorder();
		$this->upsert( $parent, "'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'foreign_key' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}
}
