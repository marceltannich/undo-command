<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Undo_Command;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Reader;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test statements on tables named by the test itself or by wpdb.

/**
 * What keeps a revert from writing what it did not check: rows checked
 * again inside the transaction, tables and rows an undo never writes, the
 * journal's own structure, the session it runs in, errors of any kind
 * inside the transaction, locking reads for the verification, and large
 * entries with rows that depend on each other across pages.
 */
final class Revert_Safety_Test extends Recording_Test_Case {

	private $cleanups = array();

	public function tear_down() {
		global $wpdb;
		foreach ( $this->cleanups as $cleanup ) {
			$wpdb->query( $cleanup );
		}
		$this->cleanups = array();
		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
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

	private function errors() {
		return implode( "\n", $this->output_of_kind( 'error' ) );
	}

	private function diagnostics() {
		return print_r( $this->output, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
	}

	private function rows_table() {
		global $wpdb;
		return ( new Journal( $wpdb ) )->rows_table();
	}

	/**
	 * Runs $change on a second connection when the restore sends START TRANSACTION, after every check outside it.
	 */
	private function at_start_of_transaction( callable $change ) {
		$other = $this->second_connection();
		$done  = false;
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $other, $change, &$done ) {
				if ( ! $done && 0 === strpos( $query, 'START TRANSACTION' ) ) {
					$done = true;
					$change( $other );
				}
				return $query;
			}
		);
	}

	private function assert_nothing_changed( $exit_code, $entry_id, array $checksums, array $table_names ) {
		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( $checksums, $this->checksums( $table_names ), $this->diagnostics() );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
	}

	/*
	 * Rows checked again inside the transaction.
	 */

	public function test_a_journal_row_changed_after_the_checks_is_checked_again_before_it_is_written() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'recheck', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		// A before-image that decodes, but for the other row's key.
		$wrong_image = Row_Image::before_data(
			array(
				'id' => '2',
				'v'  => 'not the recorded row',
			)
		);
		$rows_table  = $this->rows_table();
		$this->at_start_of_transaction(
			function ( $other ) use ( $rows_table, $entry_id, $wrong_image ) {
				$this->assertTrue( $other->query( sprintf( "UPDATE {$rows_table} SET before_data = UNHEX('%s') WHERE entry_id = %d AND pk_json = '{\"id\":\"1\"}'", bin2hex( $wrong_image ), $entry_id ) ) );
				$this->assertSame( 1, $other->affected_rows );
			}
		);
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( "Table {$table_name} cannot be restored: a recorded row does not match its key. The transaction was rolled back. Nothing was changed.", $this->errors() );
		$this->assertSame( array( 'changed', 'changed' ), $wpdb->get_col( "SELECT v FROM {$table_name} ORDER BY id" ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertNotSame( $checksums, $this->checksums( array( $table_name ) ), 'Only the journal row changed by the other connection differs.' );
	}

	public function test_a_table_the_checks_did_not_see_is_refused_inside_the_transaction() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'seen', 1 );
		$other_name = $this->create_numbered_table( 'unseen', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$rows_table = $this->rows_table();
		$this->at_start_of_transaction(
			function ( $other ) use ( $rows_table, $entry_id, $other_name ) {
				$this->assertTrue( $other->query( sprintf( "UPDATE {$rows_table} SET table_name = UNHEX('%s') WHERE entry_id = %d", bin2hex( $other_name ), $entry_id ) ) );
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( "Table {$other_name} cannot be restored: the checks before the restore did not see it. The transaction was rolled back. Nothing was changed.", $this->errors() );
		$this->assertSame( array( 'value 1' ), $wpdb->get_col( "SELECT v FROM {$other_name}" ) );
		$this->assertSame( array( 'changed' ), $wpdb->get_col( "SELECT v FROM {$table_name}" ) );
	}

	/*
	 * Tables and rows an undo never writes.
	 */

	public function test_a_journal_row_that_names_a_journal_table_is_refused() {
		global $wpdb;
		$table_name    = $this->create_numbered_table( 'journal_target', 1 );
		$entry_id      = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$entries_table = ( new Journal( $wpdb ) )->entries_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->rows_table()} SET table_name = %s WHERE entry_id = %d", $entries_table, $entry_id ) );
		$checksums = $this->checksums( array( $table_name ) );

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertSame( "Table {$entries_table} cannot be restored: it is a journal table of wp undo, which an undo never writes. Nothing was changed.", $this->errors() );
	}

	public function test_a_recorded_row_of_the_option_that_turns_recording_on_is_refused() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->options} WHERE option_name = 'undo_test_option'";
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('undo_test_option', 'a', 'no')" );
		$option_id = (int) $wpdb->insert_id;
		$entry_id  = $this->record(
			function () use ( $wpdb, $option_id ) {
				$wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'b' WHERE option_id = {$option_id}" );
			}
		);
		// The recorder never records this option; a journal changed by hand could.
		$before_image = Row_Image::before_data(
			array(
				'option_id'    => (string) $option_id,
				'option_name'  => strtoupper( Undo_Command::ENABLED_OPTION ),
				'option_value' => '1',
				'autoload'     => 'no',
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->rows_table()} SET before_data = UNHEX(%s) WHERE entry_id = %d", bin2hex( $before_image ), $entry_id ) );
		$checksums = $this->checksums( array( $wpdb->options ) );

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $wpdb->options ) );
		$this->assertSame( "Table {$wpdb->options} cannot be restored: a recorded row is the option undo_command_enabled, which only wp undo enable and wp undo disable change. Nothing was changed.", $this->errors() );
	}

	public function test_a_rename_of_options_that_left_the_option_that_turns_recording_on_unchanged_is_restored() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ('undo_test_option', 'undo_best_option', %s)", Undo_Command::ENABLED_OPTION );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('undo_test_option', 'a', 'no'), (%s, '1', 'no')", Undo_Command::ENABLED_OPTION ) );
		$before = $wpdb->get_results( "SELECT * FROM {$wpdb->options} ORDER BY option_id", ARRAY_A );
		// As wp search-replace does: every row is read before, the enabled option among them.
		$entry_id = $this->record(
			function () use ( $wpdb ) {
				$wpdb->query( "UPDATE {$wpdb->options} SET option_name = REPLACE(option_name, 'undo_test', 'undo_best')" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT * FROM {$wpdb->options} ORDER BY option_id", ARRAY_A ) );
	}

	public function test_an_inserted_options_row_that_is_now_the_option_that_turns_recording_on_is_refused() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ('undo_test_option', %s)", Undo_Command::ENABLED_OPTION );
		$entry_id         = $this->record(
			function () use ( $wpdb ) {
				$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('undo_test_option', '1', 'no')" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = %s WHERE option_name = 'undo_test_option'", Undo_Command::ENABLED_OPTION ) );
		$checksums = $this->checksums( array( $wpdb->options ) );

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $wpdb->options ) );
		$this->assertStringContainsString( 'a recorded row is the option undo_command_enabled', $this->errors() );
	}

	/*
	 * The journal's own structure.
	 */

	public function data_journal_changes() {
		return array(
			'rows table without the key pk_table' => array( 'rows', 'DROP INDEX pk_table', 'missing key pk_table' ),
			'entries table in MyISAM'             => array( 'entries', 'ENGINE=MyISAM', 'engine is MyISAM, expected InnoDB' ),
		);
	}

	/**
	 * @dataProvider data_journal_changes
	 */
	public function test_a_journal_table_that_differs_from_its_definition_refuses_the_revert( $journal_table, $alteration, $difference ) {
		global $wpdb;
		$table_name    = $this->create_numbered_table( 'journal_structure', 1 );
		$entry_id      = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$journal       = new Journal( $wpdb );
		$altered_table = 'rows' === $journal_table ? $journal->rows_table() : $journal->entries_table();
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$altered_table} {$alteration}" ), $wpdb->last_error );

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( 1, $exit_code, $this->diagnostics() );
		$this->assertSame( "The journal table {$altered_table} does not match the journal definition: {$difference}. Nothing was changed.", $this->errors() );
		$this->assertSame( array( 'changed' ), $wpdb->get_col( "SELECT v FROM {$table_name}" ) );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
	}

	public function test_the_later_entry_query_uses_the_key_pk_table() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'explain', 400 );
		$entry_ids  = array();
		foreach ( array( 'first', 'second', 'third' ) as $value ) {
			$entry_ids[] = $this->record(
				function () use ( $wpdb, $table_name, $value ) {
					$wpdb->query( "UPDATE {$table_name} SET v = '{$value}'" );
				}
			);
		}
		$wpdb->query( "ANALYZE TABLE {$this->rows_table()}" );
		$reader                 = new Journal_Reader( $wpdb, new Journal( $wpdb ) );
		$lower_case_table_names = (int) $wpdb->get_var( 'SELECT @@lower_case_table_names' );

		foreach ( array( $lower_case_table_names, 1 ) as $names ) {
			$plan = $wpdb->get_results( 'EXPLAIN ' . $reader->later_entry_query( $entry_ids[0], $names ), ARRAY_A );
			$keys = array();
			foreach ( $plan as $step ) {
				$keys[ $step['table'] ] = (string) $step['key'];
			}
			// Either side of the join may be read through the key; the other side is then probed by it.
			$this->assertContains( 'pk_table', array( $keys['later'], $keys['recorded'] ), 'lower_case_table_names ' . $names . ': ' . print_r( $plan, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
			$this->assertNotSame( '', $keys['later'], 'The later rows are not read in a full table scan.' );
			$this->assertNotSame( '', $keys['recorded'], 'The recorded rows are not read in a full table scan.' );
		}
	}

	/*
	 * The session the revert runs in.
	 */

	public function test_an_isolation_level_that_does_not_lock_a_missing_key_refuses_the_revert() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'isolation', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );
		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertStringContainsString( 'The connection uses the transaction isolation level READ-COMMITTED.', $this->errors() );
	}

	public function test_empty_string_is_null_refuses_the_revert_and_names_the_mode() {
		global $wpdb;
		if ( ! self::is_mariadb() ) {
			$this->markTestSkipped( 'Only MariaDB has the SQL mode EMPTY_STRING_IS_NULL.' );
		}
		$table_name = $this->create_numbered_table( 'empty_string', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = '' WHERE id = 1" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );
		$wpdb->query( "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',EMPTY_STRING_IS_NULL')" );

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertStringContainsString( 'EMPTY_STRING_IS_NULL', $this->errors() );
	}

	public function test_the_sql_mode_is_set_back_after_a_restore_and_after_a_rollback() {
		global $wpdb;
		$table_name = $this->create_table( 'sql_mode', 'id int unsigned NOT NULL, name varchar(32) NOT NULL, PRIMARY KEY (id), UNIQUE KEY name (name)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'c')" );
		$sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$this->assertStringNotContainsString( 'NO_AUTO_VALUE_ON_ZERO', $sql_mode );
		$swap_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET name = 'tmp' WHERE id = 1" );
				$wpdb->query( "UPDATE {$table_name} SET name = 'a' WHERE id = 2" );
				$wpdb->query( "UPDATE {$table_name} SET name = 'b' WHERE id = 1" );
			}
		);
		$this->assertSame( 1, $this->revert( $swap_id ), $this->diagnostics() );
		$this->assertSame( $sql_mode, $wpdb->get_var( 'SELECT @@SESSION.sql_mode' ), 'After the rollback.' );

		$delete_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
			}
		);
		$this->assertSame( 0, $this->revert( $delete_id ), $this->diagnostics() );
		$this->assertSame( $sql_mode, $wpdb->get_var( 'SELECT @@SESSION.sql_mode' ), 'After the commit.' );
	}

	/*
	 * Errors of any kind inside the transaction.
	 */

	public function test_an_error_thrown_inside_the_transaction_rolls_back_and_exits_with_one() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'thrown', 2 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );
		$writes     = 0;
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name, &$writes ) {
				if ( 0 === strpos( $query, 'UPDATE ' ) && false !== strpos( $query, $table_name ) ) {
					++$writes;
					if ( 2 === $writes ) {
						// The first write went through; a plugin's filter fails on the second.
						throw new \Error( 'a filter failed' );
					}
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertSame( 'The undo stopped on an unexpected Error: a filter failed. The transaction was rolled back. Nothing was changed.', $this->errors() );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()' ), 'The transaction was rolled back, not left open.' );
	}

	public function test_a_restore_write_that_would_reach_the_memory_limit_rolls_back_and_exits_with_one() {
		global $wpdb;
		$table_name = $this->create_table( 'wide_restore', 'id int unsigned NOT NULL, v longtext NOT NULL, PRIMARY KEY (id)' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, v) VALUES (1, %s)", str_repeat( 'w', 2097152 ) ) );
		$entry_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'narrow'" );
			}
		);
		$checksums = $this->checksums( array( $table_name ) );
		// 8 MB below the guard's threshold: room for the reads of the narrow current row, not for writing the 2 MB row back.
		$limits = new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () {
				return Recording_Limits::memory_threshold( 1073741824 ) - 8388608;
			},
			static function () {
				return '1G';
			}
		);

		$this->output = array();
		$exit_code    = ( new Restorer( $wpdb, $this->collector(), $limits ) )->revert(
			$entry_id,
			false,
			static function () {
				return true;
			}
		);

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertSame( "PHP's memory limit is too close to write a row of table {$table_name} back. The transaction was rolled back. Nothing was changed.", $this->errors() );
	}

	public function test_a_recorded_row_whose_decoding_would_reach_the_memory_limit_rolls_back_and_exits_with_one() {
		global $wpdb;
		$table_name = $this->create_table( 'wide_decode', 'id int unsigned NOT NULL, v longtext NOT NULL, PRIMARY KEY (id)' );
		// Random text compresses to about three quarters, so ten times its compressed size is far above the 4 MB of room below.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, v) VALUES (1, %s)", base64_encode( random_bytes( 786432 ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Text that does not compress.
		$entry_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'narrow'" );
			}
		);
		$checksums = $this->checksums( array( $table_name ) );
		$limits    = new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () {
				return Recording_Limits::memory_threshold( 1073741824 ) - 4194304;
			},
			static function () {
				return '1G';
			}
		);

		$this->output = array();
		$exit_code    = ( new Restorer( $wpdb, $this->collector(), $limits ) )->revert(
			$entry_id,
			false,
			static function () {
				return true;
			}
		);

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertSame( "PHP's memory limit is too close to decode a recorded row of table {$table_name}. The transaction was rolled back. Nothing was changed.", $this->errors() );
	}

	public function test_an_error_thrown_before_the_transaction_exits_with_one() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'thrown_early', 1 );
		$entry_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed'" );
			}
		);
		$checksums  = $this->checksums( array( $table_name ) );
		$this->add_filter_after_the_recorder(
			function ( $query ) {
				if ( false !== strpos( $query, '@@SESSION.sql_mode AS sql_mode' ) ) {
					throw new \TypeError( 'a filter got the wrong type' );
				}
				return $query;
			}
		);

		$exit_code = $this->revert( $entry_id );

		$this->assert_nothing_changed( $exit_code, $entry_id, $checksums, array( $table_name ) );
		$this->assertSame( 'The undo stopped on an unexpected TypeError: a filter got the wrong type. Nothing was changed.', $this->errors() );
	}

	/*
	 * The verification and later entries.
	 */

	public function test_the_verification_reads_lock_the_rows() {
		global $wpdb;
		$table_name        = $this->create_numbered_table( 'verification', 3 );
		$entry_id          = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id = 1" );
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 2" );
				$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (9, 'new')" );
			}
		);
		$after_first_write = array();
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $table_name, &$after_first_write ) {
				if ( array() !== $after_first_write || 1 === preg_match( '/^(?:UPDATE|INSERT INTO|DELETE FROM) \S*' . preg_quote( $table_name, '/' ) . '/', $query ) ) {
					$after_first_write[] = $query;
				}
				return $query;
			}
		);

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );

		$reads = array_values(
			array_filter(
				$after_first_write,
				static function ( $query ) use ( $table_name ) {
					return 0 === strpos( $query, 'SELECT ' ) && false !== strpos( $query, $table_name );
				}
			)
		);
		$this->assertNotEmpty( $reads );
		foreach ( $reads as $read ) {
			$this->assertStringContainsString( ' FOR UPDATE', $read );
		}
	}

	public function test_a_later_partial_entry_is_named_with_its_status_and_not_as_one_to_undo_first() {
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
				$wpdb->query( "UPDATE {$table_name} SET v = 'limited' WHERE id = 2 LIMIT 1" );
			}
		);
		$this->assertSame( 'partial', $this->status_of( $second_id ) );

		$this->assertSame( 2, $this->revert( $first_id ) );
		$this->assertSame( "Entry {$first_id} was not restored: entry {$second_id}, which has status partial, changed some of the same rows later. Entry {$second_id} cannot be undone while it has this status, so entry {$first_id} cannot be undone either. Nothing was changed.", $this->errors() );
	}

	/**
	 * A killed command leaves its entry `recording`; docs/limitations.md says that such an entry blocks the undo of older entries on its rows.
	 */
	public function test_a_later_entry_left_recording_blocks_the_undo_of_an_older_entry_on_the_same_rows() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'later_recording', 1 );
		$first_id   = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'first' WHERE id = 1" );
			}
		);
		$second_id  = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "UPDATE {$table_name} SET v = 'second' WHERE id = 1" );
			}
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . " SET status = 'recording', finished_at = NULL WHERE id = %d", $second_id ) );

		$this->assertSame( 2, $this->revert( $first_id ) );
		$this->assertStringContainsString( "entry {$second_id}, which has status recording, changed some of the same rows later", $this->errors() );
		$this->assertSame( 'second', $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 1" ) );
	}

	/*
	 * A large entry with a dependency across pages.
	 */

	public function test_a_large_entry_with_a_dependent_pair_across_pages_and_large_before_images_is_restored() {
		global $wpdb;
		$table_name = $this->create_table( 'large', 'id int unsigned NOT NULL, name varchar(32) NULL, data longblob NULL, PRIMARY KEY (id), UNIQUE KEY name (name)' );
		for ( $first = 1; $first <= 1100; $first += 500 ) {
			$values = array();
			$last   = min( 1100, $first + 499 );
			for ( $id = $first; $id <= $last; ++$id ) {
				$values[] = sprintf( "(%d, 'name %d', NULL)", $id, $id );
			}
			$wpdb->query( "INSERT INTO {$table_name} (id, name, data) VALUES " . implode( ', ', $values ) );
		}
		for ( $id = 700; $id <= 703; ++$id ) {
			// Random bytes do not compress: four before-images of about 1.5 MB each.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table_name} SET data = UNHEX(%s) WHERE id = %d", bin2hex( random_bytes( 1536 * 1024 ) ), $id ) );
		}
		$before = $wpdb->get_results( "SELECT id, name, SHA1(data) AS data FROM {$table_name} ORDER BY id", ARRAY_A );

		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				// seq 1: the row that holds the unique name 'name 1' is deleted.
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
				// seq 2 to 601.
				$wpdb->query( "UPDATE {$table_name} SET name = CONCAT('renamed ', id) WHERE id BETWEEN 2 AND 601" );
				// seq 602: a new row takes the deleted row's unique name. It has to be
				// deleted before the old row returns, two pages of 500 rows later.
				$wpdb->query( "INSERT INTO {$table_name} (id, name) VALUES (5000, 'name 1')" );
				// seq 603 to 1101, with the large before-images.
				$wpdb->query( "UPDATE {$table_name} SET data = 'small' WHERE id BETWEEN 602 AND 1100" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ), print_r( $this->entries(), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
		$this->assertSame( 1101, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->rows_table()} WHERE entry_id = %d", $entry_id ) ) );
		$this->assertGreaterThan( 4 * 1024 * 1024, (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(LENGTH(before_data)) FROM {$this->rows_table()} WHERE entry_id = %d", $entry_id ) ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT id, name, SHA1(data) AS data FROM {$table_name} ORDER BY id", ARRAY_A ) );
		$this->assertSame( 'undone', $this->status_of( $entry_id ) );
	}
}
