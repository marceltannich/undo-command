<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Row_Image;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions -- Test statements on test tables named by the test itself, and session changes past the filter.

/**
 * Single-row inserts against the real wpdb: the checks before an insert
 * runs, its key, its result, and the operation of its row at close
 * (docs/design.md "Inserts", "Checking the result", "The operation of a row").
 */
final class Insert_Recording_Test extends Recording_Test_Case {

	private $temporary_tables = array();

	public function tear_down() {
		global $wpdb;
		foreach ( $this->temporary_tables as $table_name ) {
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$table_name}" );
		}
		$this->temporary_tables = array();
		mysqli_query( $wpdb->dbh, "SET time_zone = '+00:00'" );
		parent::tear_down();
	}

	private function create_auto_table( $suffix, $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' ) {
		return $this->create_table( $suffix, 'id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(64) NULL, PRIMARY KEY (id)', $options );
	}

	private function journal_of_only_entry() {
		$entry = $this->only_entry();
		return array( $entry, $this->journal_rows( $entry['id'] ) );
	}

	// Checks before an insert runs (criterion 2).

	public function test_an_insert_into_a_table_without_a_primary_key_gives_no_primary_key() {
		global $wpdb;
		$table_name = $this->create_table( 'nopk', 'id int NOT NULL, v varchar(8) NULL' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'no_primary_key' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_into_a_table_whose_primary_key_is_not_an_integer_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_table( 'textpk', 'k varchar(16) NOT NULL, v varchar(8) NULL, PRIMARY KEY (k)' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (k, v) VALUES ('42', 'a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function provide_zerofill_inserts() {
		return array(
			'explicit key'       => array( 'id int(5) unsigned zerofill NOT NULL, v varchar(8) NULL, PRIMARY KEY (id)', "INSERT INTO {table} (id, v) VALUES (42, 'a')" ),
			'generated key'      => array( 'id int(5) unsigned zerofill NOT NULL AUTO_INCREMENT, v varchar(8) NULL, PRIMARY KEY (id)', "INSERT INTO {table} (v) VALUES ('a')" ),
			'upsert, unique key' => array( 'id bigint unsigned NOT NULL AUTO_INCREMENT, code int(5) unsigned zerofill NOT NULL, v varchar(8) NULL, PRIMARY KEY (id), UNIQUE KEY code (code)', "INSERT INTO {table} (code, v) VALUES (42, 'a') ON DUPLICATE KEY UPDATE v = 'b'" ),
		);
	}

	/**
	 * A ZEROFILL integer prints with leading zeros, so the key taken from the values would not match the printed key.
	 *
	 * @dataProvider provide_zerofill_inserts
	 */
	public function test_an_insert_or_upsert_that_needs_a_zerofill_integer_key_gives_unsupported_statement( $definition, $statement ) {
		global $wpdb;
		$table_name = $this->create_table( 'zerofill', $definition );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( str_replace( '{table}', $table_name, $statement ) ) );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_into_a_table_with_an_invisible_column_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'invisible' );
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN hidden int NULL INVISIBLE" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_into_a_table_with_a_timestamp_column_outside_utc_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_table( 'stamp', 'id int unsigned NOT NULL AUTO_INCREMENT, t timestamp NULL, PRIMARY KEY (id)' );
		mysqli_query( $wpdb->dbh, "SET time_zone = '+02:00'" );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (t) VALUES ('2026-01-01 10:00:00')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_while_results_are_not_utf8mb4_gives_charset() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'results' );
		$wpdb->set_charset( $wpdb->dbh, 'latin1' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'charset' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_into_a_temporary_table_that_hides_the_table_gives_unsupported_statement() {
		global $wpdb;
		$table_name               = $this->create_auto_table( 'shadow' );
		$this->temporary_tables[] = $table_name;
		$this->assertNotFalse( $wpdb->query( "CREATE TEMPORARY TABLE {$table_name} (id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(64) NULL, PRIMARY KEY (id))" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_while_package_queries_must_wait_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'wait' );

		$recorder = $this->started_recorder();
		$wpdb->get_results( "SELECT SQL_CALC_FOUND_ROWS id FROM {$table_name} LIMIT 1" );
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$found_rows = $wpdb->get_var( 'SELECT FOUND_ROWS()' );
		$recorder->close();

		$this->assertSame( '0', $found_rows );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_into_another_database_after_select_gives_other_connection() {
		global $wpdb;
		$other_database = $this->create_other_database();
		$wpdb->query( "CREATE TABLE `{$other_database}`.t (id int unsigned NOT NULL AUTO_INCREMENT, v varchar(8) NULL, PRIMARY KEY (id))" );
		$this->create_auto_table( 'first' );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = option_value WHERE option_name = 'undo_test_none'" );
		$wpdb->get_var( 'SELECT 1' );
		$wpdb->select( $other_database );
		$wpdb->query( "INSERT INTO t (v) VALUES ('a')" );
		$wpdb->select( DB_NAME );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( Recorder::REASON_OTHER_CONNECTION ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_an_insert_inside_a_transaction_leaves_no_journal_row() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'transaction' );

		$recorder = $this->started_recorder();
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb->query( 'COMMIT' );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
		$this->assertCount( 1, $this->rows_of( $table_name ) );
	}

	// Triggers and foreign keys (criterion 1).

	public function test_a_before_insert_trigger_makes_an_insert_partial_and_leaves_an_update_of_the_table_recorded() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'trig' );
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$this->assertNotFalse( $wpdb->query( "CREATE TRIGGER {$table_name}_bi BEFORE INSERT ON {$table_name} FOR EACH ROW SET NEW.v = UPPER(NEW.v)" ), $wpdb->last_error );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE id = 1" );
		$this->stop_recorder( $recorder );
		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('c')" );
		$this->stop_recorder( $recorder );

		$entries = $this->entries();
		$this->assertCount( 2, $entries );
		$this->assertSame( array( 'ready', 'partial' ), array_column( $entries, 'status' ) );
		$this->assertSame( array( 'trigger' ), $this->reasons_of( $entries[1] ) );
		$this->assertSame( array(), $this->journal_rows( $entries[1]['id'] ) );
	}

	public function test_an_on_delete_cascade_child_leaves_an_insert_into_the_parent_recorded() {
		global $wpdb;
		$parent = $this->create_auto_table( 'parent' );
		$this->create_table( 'child', "id int unsigned NOT NULL, parent_id bigint unsigned NULL, PRIMARY KEY (id), FOREIGN KEY (parent_id) REFERENCES {$parent} (id) ON DELETE CASCADE" );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$parent} (v) VALUES ('a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
	}

	// The key (criterion 3).

	public function test_an_auto_increment_key_left_out_is_the_id_the_server_stored() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'auto', 'ENGINE=InnoDB AUTO_INCREMENT=77 DEFAULT CHARSET=utf8mb4' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( '1', $entry['row_count'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( '{"id":"' . $this->rows_of( $table_name )[0]['id'] . '"}', $rows[0]['pk_json'] );
		$this->assertSame( '{"id":"77"}', $rows[0]['pk_json'] );
		$this->assertSame( 'I', $rows[0]['operation'] );
		$this->assertNull( $rows[0]['before_data'] );
		$this->assertSame( Row_Image::after_hash( $this->rows_of( $table_name )[0] ), $rows[0]['after_hash'] );
	}

	public function test_an_explicit_value_after_an_insert_that_generated_another_id_is_taken_from_the_values() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'explicit' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('generated')" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1000, 'explicit')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"1"}', '{"id":"1000"}' ), array_column( $rows, 'pk_json' ) );
	}

	public function test_a_composite_integer_key_of_wp_term_relationships_is_taken_from_the_values() {
		global $wpdb;

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES (987654, 3, 0)" );
		$this->stop_recorder( $recorder );
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id = 987654" );

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"object_id":"987654","term_taxonomy_id":"3"}' ), array_column( $rows, 'pk_json' ) );
	}

	public function test_bigint_unsigned_keys_above_two_to_the_63_are_kept_as_decimal_text() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'big', 'ENGINE=InnoDB AUTO_INCREMENT=9223372036854775900 DEFAULT CHARSET=utf8mb4' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('generated')" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (18446744073709551000, 'explicit')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"9223372036854775900"}', '{"id":"18446744073709551000"}' ), array_column( $rows, 'pk_json' ) );
		$this->assertSame( array( 'I', 'I' ), array_column( $rows, 'operation' ) );
		$this->assertNotNull( $rows[0]['after_hash'] );
		$this->assertNotNull( $rows[1]['after_hash'] );
	}

	public function test_an_insert_then_an_update_of_the_same_row_gives_one_journal_row_with_operation_i() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'iu' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'b' WHERE v = 'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( '{"id":"1"}', $rows[0]['pk_json'] );
		$this->assertSame( 'I', $rows[0]['operation'] );
		$this->assertSame( Row_Image::after_hash( $this->rows_of( $table_name )[0] ), $rows[0]['after_hash'] );
	}

	public function test_an_insert_behind_a_leading_comment_gets_the_right_key_while_wpdb_insert_id_is_zero() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'comment', 'ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4' );

		$recorder = $this->started_recorder();
		$wpdb->query( "/* note */ INSERT INTO {$table_name} (v) VALUES ('a')" );
		$insert_id = $wpdb->insert_id;
		$recorder->close();

		$this->assertNotSame( 5, $insert_id, 'Fixture: wpdb does not report the id of a statement that does not start with INSERT.' );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"5"}' ), array_column( $rows, 'pk_json' ) );
	}

	// The result (criterion 4).

	public function test_a_duplicate_key_insert_as_the_only_write_records_nothing_and_creates_no_entry() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dup', 1 );

		$recorder   = $this->started_recorder();
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'again')" );
		$wpdb->suppress_errors( $suppressed );
		$recorder->close();

		$this->assertFalse( $result );
		$this->assertSame( array(), $this->entries() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
	}

	/**
	 * A process killed right after the statement must leave a `recording` entry, which shows that the command ran.
	 */
	public function test_the_entry_exists_before_the_first_recorded_insert_is_sent() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'entry_first' );
		$observer   = $this->second_connection();
		$entries    = null;
		$recorder   = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( &$entries, $observer, $table_name ) {
				if ( null === $entries && 0 === strpos( $query, "INSERT INTO {$table_name}" ) ) {
					$entries = $observer->query( 'SELECT status FROM ' . ( new \Tannich\Undo_Command\Journal( $GLOBALS['wpdb'] ) )->entries_table() )->fetch_all();
				}
				return $query;
			}
		);

		$this->assertSame( 1, $wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('new')" ) );
		$recorder->close();

		$this->assertSame( array( array( 'recording' ) ), $entries, 'The entry row is committed before the insert is sent.' );
		$this->assertSame( 'ready', $this->only_entry()['status'] );
		$observer->close();
	}

	public function test_two_failed_inserts_as_the_only_writes_leave_no_entry() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dup_after', 1 );

		$recorder   = $this->started_recorder();
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'again')" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'twice')" );
		$wpdb->suppress_errors( $suppressed );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		$this->assertSame( array(), $this->entries(), 'An entry created for an insert that failed is removed at close.' );
	}

	public function test_a_duplicate_key_insert_next_to_a_recorded_insert_adds_no_reason() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'dup2', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (2, 'new')" );
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'again')" );
		$wpdb->suppress_errors( $suppressed );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"2"}' ), array_column( $rows, 'pk_json' ) );
	}

	public function test_an_insert_wpdb_refuses_after_its_text_check_adds_no_row() {
		global $wpdb;
		$table_name = $this->create_table( 'refused', 'id int unsigned NOT NULL AUTO_INCREMENT, v varchar(64) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=ascii' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('plain')" );
		$refused = $wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('\u{6F22}')" );
		$recorder->close();

		$this->assertFalse( $refused, 'Fixture: wpdb refuses the statement.' );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"1"}' ), array_column( $rows, 'pk_json' ) );
	}

	public function test_an_insert_a_later_filter_empties_adds_no_row() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'emptied' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('kept')" );
		$this->add_filter_after_the_recorder(
			static function ( $query ) {
				return false !== strpos( $query, "'emptied'" ) ? '' : $query;
			}
		);
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('emptied')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( '{"id":"1"}' ), array_column( $rows, 'pk_json' ) );
		$this->assertCount( 1, $this->rows_of( $table_name ) );
		$this->assertNotContains( 'rows_mismatch', $this->reasons_of( $entry ) );
	}

	public function test_an_insert_a_later_filter_changes_gives_unsupported_statement() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'changed' );

		$recorder = $this->started_recorder();
		$this->add_filter_after_the_recorder(
			static function ( $query ) {
				return str_replace( "'before'", "'after'", $query );
			}
		);
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('before')" );
		$wpdb->get_var( 'SELECT 1' );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( 'unsupported_statement' ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
	}

	public function test_a_flush_between_two_inserts_keeps_both_rows() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'flush' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb->flush();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('b')" );
		$wpdb->flush();
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( '{"id":"1"}', '{"id":"2"}' ), array_column( $rows, 'pk_json' ) );
	}

	public function test_last_insert_id_and_wpdb_insert_id_give_the_users_id_and_the_row_is_written_later() {
		global $wpdb;
		$table_name               = $this->create_auto_table( 'lastid', 'ENGINE=InnoDB AUTO_INCREMENT=40 DEFAULT CHARSET=utf8mb4' );
		$journal_rows_before_read = null;

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb_insert_id = $wpdb->insert_id;
		$last_insert_id = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		$other          = $this->second_connection();
		$result         = $other->query( 'SELECT COUNT(*) FROM ' . ( new \Tannich\Undo_Command\Journal( $wpdb ) )->rows_table() );
		if ( false !== $result ) {
			$journal_rows_before_read = (int) $result->fetch_row()[0];
		}
		$other->close();
		$wpdb->get_var( 'SELECT 1' );
		$after_journal_write = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		$recorder->close();

		$this->assertSame( 40, $wpdb_insert_id );
		$this->assertSame( '40', $last_insert_id );
		$this->assertSame( '40', $after_journal_write );
		$this->assertSame( 0, $journal_rows_before_read, 'The row was written in the filter of the statement that reads LAST_INSERT_ID().' );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( '{"id":"40"}' ), array_column( $rows, 'pk_json' ) );
	}

	// Operations at close (criterion 5).

	public function test_an_insert_then_a_recorded_delete_of_the_row_leaves_no_journal_row_and_is_ready() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'idel' );
		$other      = $this->create_numbered_table( 'idel_other', 1 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$other} SET v = 'changed' WHERE id = 1" );
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE v = 'a'" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( '1', $entry['row_count'] );
		$this->assertSame( array( $other ), array_column( $rows, 'table_name' ) );
	}

	public function test_an_inserted_row_another_connection_deletes_before_close_leaves_no_journal_row_and_gives_rows_mismatch() {
		global $wpdb;
		$table_name = $this->create_auto_table( 'igone' );

		$recorder = $this->started_recorder();
		$wpdb->query( "INSERT INTO {$table_name} (v) VALUES ('a')" );
		$wpdb->get_var( 'SELECT 1' );
		$other = $this->second_connection();
		$other->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$other->close();
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( array( Recorder::REASON_ROWS_MISMATCH ), $this->reasons_of( $entry ) );
		$this->assertSame( array(), $rows );
		$this->assertSame( '0', $entry['row_count'] );
	}

	public function test_seq_follows_first_touch_across_inserts_updates_and_deletes() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'seq', 3 );

		$recorder = $this->started_recorder();
		$wpdb->query( "UPDATE {$table_name} SET v = 'u' WHERE id = 2" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (10, 'i')" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
		$wpdb->query( "UPDATE {$table_name} SET v = 'again' WHERE id IN (2, 10)" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (11, 'i')" );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $rows, 'seq' ) );
		$this->assertSame( array( '{"id":"2"}', '{"id":"10"}', '{"id":"1"}', '{"id":"11"}' ), array_column( $rows, 'pk_json' ) );
		$this->assertSame( array( 'U', 'I', 'D', 'I' ), array_column( $rows, 'operation' ) );
	}
}
