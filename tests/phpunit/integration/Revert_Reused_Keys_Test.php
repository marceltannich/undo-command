<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Restorer;
use Tannich\Undo_Command\Statement;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.SlowDBQuery -- Test statements on tables named by the test itself or by wpdb; meta rows written by hand.

/**
 * design.md "Conflicts": a deleted row is not put back when a newer row
 * holds its primary key, a unique index or the logical key of a core table,
 * compared with the column's collation. Rows the same entry recorded as
 * updated or inserted do not count. Each refusal leaves every table as it was.
 */
final class Revert_Reused_Keys_Test extends Recording_Test_Case {

	const OBJECT_ID = 987654;

	private $cleanups = array();

	public function tear_down() {
		global $wpdb;
		foreach ( $this->cleanups as $cleanup ) {
			$wpdb->query( $cleanup );
		}
		$this->cleanups = array();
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

	private function diagnostics() {
		return print_r( $this->output, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
	}

	private function insert_row( $table_name, array $row ) {
		global $wpdb;
		$this->assertNotFalse( $wpdb->insert( $table_name, $row ), $wpdb->last_error );
		return (int) $wpdb->insert_id;
	}

	private function assert_refused_with_conflict( $entry_id, array $table_names, $expected_warning ) {
		$checksums = $this->checksums( $table_names );

		$exit_code = $this->revert( $entry_id );

		$this->assertSame( 2, $exit_code, $this->diagnostics() );
		$this->assertSame( $checksums, $this->checksums( $table_names ), 'Nothing is written on a conflict.' );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertContains( $expected_warning, $this->output_of_kind( 'warning' ), $this->diagnostics() );
	}

	public function data_meta_tables() {
		return array(
			'postmeta'    => array( 'postmeta', 'meta_id', 'post_id' ),
			'usermeta'    => array( 'usermeta', 'umeta_id', 'user_id' ),
			'termmeta'    => array( 'termmeta', 'meta_id', 'term_id' ),
			'commentmeta' => array( 'commentmeta', 'meta_id', 'comment_id' ),
		);
	}

	/**
	 * @dataProvider data_meta_tables
	 */
	public function test_a_deleted_meta_row_whose_object_and_key_were_added_again_is_a_logical_key_conflict( $table, $key_column, $object_column ) {
		global $wpdb;
		$table_name       = $wpdb->$table;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$table_name} WHERE {$object_column} = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$table_name,
			array(
				$object_column => self::OBJECT_ID,
				'meta_key'     => 'undo_colour',
				'meta_value'   => 'red',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $table_name, $key_column, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE {$key_column} = {$deleted_id}" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$newer_id = $this->insert_row(
			$table_name,
			array(
				$object_column => self::OBJECT_ID,
				'meta_key'     => 'undo_colour',
				'meta_value'   => 'blue',
			)
		);

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $table_name ),
			"Conflict: {$table_name} {\"{$key_column}\":\"{$deleted_id}\"}: logical key reused: row {\"{$key_column}\":\"{$newer_id}\"}, added after the command, has the same {$object_column}, meta_key."
		);
	}

	public function data_meta_keys_equal_under_the_collation() {
		return array(
			'other case'     => array( 'UNDO_Colour' ),
			'trailing space' => array( 'undo_colour ' ),
		);
	}

	/**
	 * @dataProvider data_meta_keys_equal_under_the_collation
	 */
	public function test_a_meta_key_that_the_collation_compares_as_equal_is_a_logical_key_conflict( $newer_meta_key ) {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'red',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = {$deleted_id}" );
			}
		);
		$newer_id         = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => $newer_meta_key,
				'meta_value' => 'blue',
			)
		);

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->postmeta ),
			"Conflict: {$wpdb->postmeta} {\"meta_id\":\"{$deleted_id}\"}: logical key reused: row {\"meta_id\":\"{$newer_id}\"}, added after the command, has the same post_id, meta_key."
		);
	}

	private function insert_user( $login, $email ) {
		global $wpdb;
		return $this->insert_row(
			$wpdb->users,
			array(
				'user_login'      => $login,
				'user_pass'       => 'hash of ' . $login,
				'user_nicename'   => $login,
				'user_email'      => $email,
				'user_registered' => '2024-01-01 00:00:00',
				'display_name'    => $login,
			)
		);
	}

	private function record_user_delete( $user_id ) {
		global $wpdb;
		return $this->record(
			function () use ( $wpdb, $user_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID = {$user_id}" );
			}
		);
	}

	public function test_a_deleted_user_whose_login_was_registered_again_is_a_logical_key_conflict() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->users} WHERE user_login LIKE 'undo\\_%'";
		$deleted_id       = $this->insert_user( 'undo_bob', 'bob@example.com' );
		$entry_id         = $this->record_user_delete( $deleted_id );
		$newer_id         = $this->insert_user( 'undo_bob', 'bob@example.org' );

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->users ),
			"Conflict: {$wpdb->users} {\"ID\":\"{$deleted_id}\"}: logical key reused: row {\"ID\":\"{$newer_id}\"}, added after the command, has the same user_login."
		);
	}

	public function test_a_deleted_user_whose_email_alone_was_registered_again_is_a_logical_key_conflict() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->users} WHERE user_login LIKE 'undo\\_%'";
		$deleted_id       = $this->insert_user( 'undo_bob', 'bob@example.com' );
		$entry_id         = $this->record_user_delete( $deleted_id );
		$newer_id         = $this->insert_user( 'undo_robert', 'bob@example.com' );

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->users ),
			"Conflict: {$wpdb->users} {\"ID\":\"{$deleted_id}\"}: logical key reused: row {\"ID\":\"{$newer_id}\"}, added after the command, has the same user_email."
		);
	}

	public function test_an_empty_email_on_the_deleted_and_the_newer_user_is_no_conflict() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->users} WHERE user_login LIKE 'undo\\_%'";
		$deleted_id       = $this->insert_user( 'undo_bob', '' );
		$entry_id         = $this->record_user_delete( $deleted_id );
		$this->insert_user( 'undo_robert', '' );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( 'undo_bob', $wpdb->get_var( "SELECT user_login FROM {$wpdb->users} WHERE ID = {$deleted_id}" ) );
	}

	public function test_a_deleted_term_whose_slug_was_used_again_is_a_logical_key_conflict() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->terms} WHERE slug LIKE 'undo-%'";
		$deleted_id       = $this->insert_row(
			$wpdb->terms,
			array(
				'name' => 'Undo tag',
				'slug' => 'undo-tag',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id = {$deleted_id}" );
			}
		);
		$newer_id         = $this->insert_row(
			$wpdb->terms,
			array(
				'name' => 'Undo tag again',
				'slug' => 'undo-tag',
			)
		);

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->terms ),
			"Conflict: {$wpdb->terms} {\"term_id\":\"{$deleted_id}\"}: logical key reused: row {\"term_id\":\"{$newer_id}\"}, added after the command, has the same slug."
		);
	}

	public function test_a_deleted_option_added_again_under_a_new_id_is_a_unique_index_conflict() {
		global $wpdb;
		$this->cleanups[] = "DELETE FROM {$wpdb->options} WHERE option_name = 'undo_test_colour'";
		$deleted_id       = $this->insert_row(
			$wpdb->options,
			array(
				'option_name'  => 'undo_test_colour',
				'option_value' => 'red',
				'autoload'     => 'no',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_id = {$deleted_id}" );
			}
		);
		$newer_id         = $this->insert_row(
			$wpdb->options,
			array(
				'option_name'  => 'undo_test_colour',
				'option_value' => 'blue',
				'autoload'     => 'no',
			)
		);

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->options ),
			"Conflict: {$wpdb->options} {\"option_id\":\"{$deleted_id}\"}: key reused: row {\"option_id\":\"{$newer_id}\"}, added after the command, has the same option_name."
		);
	}

	public function test_a_logical_key_row_added_by_another_connection_after_the_unlocked_check_is_a_conflict() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'red',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = {$deleted_id}" );
			}
		);
		$other            = $this->second_connection();
		$inserted         = false;
		$this->add_filter_after_the_recorder(
			function ( $query ) use ( $other, $wpdb, &$inserted ) {
				if ( ! $inserted && 0 === strpos( $query, 'START TRANSACTION' ) ) {
					$inserted = true;
					$this->assertTrue( $other->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, 'undo_colour', 'blue')", self::OBJECT_ID ) ) );
				}
				return $query;
			}
		);
		$before_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID ) );

		$exit_code = $this->revert( $entry_id );
		$other->close();

		$this->assertTrue( $inserted );
		$this->assertSame( 2, $exit_code, $this->diagnostics() );
		$this->assertSame( $before_rows + 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID ) ), 'Only the other connection\'s row was added.' );
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertStringContainsString( 'logical key reused', implode( "\n", $this->output_of_kind( 'warning' ) ) );
	}

	public function test_a_meta_row_the_same_command_deleted_and_added_again_is_restored() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'red',
			)
		);
		$before           = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", self::OBJECT_ID ), ARRAY_A );
		$checksums        = $this->checksums( array( $wpdb->postmeta ) );
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = {$deleted_id}" );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, 'undo_colour', 'blue')", self::OBJECT_ID ) );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( $before, $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", self::OBJECT_ID ), ARRAY_A ) );
		$journal_less = $this->checksums( array( $wpdb->postmeta ) );
		$this->assertSame( $checksums[0], $journal_less[0], 'The postmeta checksum is as before the command.' );
	}

	/**
	 * docs/design.md "Conflicts": a meta row deleted while another row with the same key existed before the command conflicts.
	 * The other row was read by the same command but left unchanged, so it is dropped from the entry and is no recorded row of it.
	 */
	public function test_a_deleted_meta_row_beside_an_unchanged_row_of_the_same_key_that_the_command_read_is_a_logical_key_conflict() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'red',
			)
		);
		$kept_id          = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'blue',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = REPLACE(meta_value, 'absent', 'present') WHERE post_id = %d", self::OBJECT_ID ) );
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = {$deleted_id}" );
			}
		);
		$this->assertSame( 'ready', $this->status_of( $entry_id ) );
		$this->assertSame( array( "{\"meta_id\":\"{$deleted_id}\"}" ), array_column( $this->journal_rows( $entry_id ), 'pk_json' ), 'The unchanged row is not part of the entry.' );

		$this->assert_refused_with_conflict(
			$entry_id,
			array( $wpdb->postmeta ),
			"Conflict: {$wpdb->postmeta} {\"meta_id\":\"{$deleted_id}\"}: logical key reused: row {\"meta_id\":\"{$kept_id}\"}, added after the command, has the same post_id, meta_key."
		);
	}

	public function test_a_plugin_table_without_a_unique_index_on_its_item_gets_the_row_back_beside_the_newer_one() {
		global $wpdb;
		// Pins the limitation in design.md "Conflicts": plugin tables have no logical key.
		$table_name = $this->create_table( 'plugin_meta', 'id int unsigned NOT NULL AUTO_INCREMENT, item_id int unsigned NOT NULL, name varchar(32) NOT NULL, value varchar(32) NULL, PRIMARY KEY (id), KEY item (item_id, name)' );
		$wpdb->query( "INSERT INTO {$table_name} (id, item_id, name, value) VALUES (1, 7, 'colour', 'red')" );
		$entry_id = $this->record(
			function () use ( $wpdb, $table_name ) {
				$wpdb->query( "DELETE FROM {$table_name} WHERE id = 1" );
			}
		);
		$wpdb->query( "INSERT INTO {$table_name} (item_id, name, value) VALUES (7, 'colour', 'blue')" );

		$this->assertSame( 0, $this->revert( $entry_id ), $this->diagnostics() );
		$this->assertSame( array( 'red', 'blue' ), $wpdb->get_col( "SELECT value FROM {$table_name} WHERE item_id = 7 ORDER BY id" ) );
	}

	public function test_dry_run_reports_a_logical_key_conflict_with_exit_code_two_and_writes_nothing() {
		global $wpdb;
		$this->cleanups[] = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", self::OBJECT_ID );
		$deleted_id       = $this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'red',
			)
		);
		$entry_id         = $this->record(
			function () use ( $wpdb, $deleted_id ) {
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = {$deleted_id}" );
			}
		);
		$this->insert_row(
			$wpdb->postmeta,
			array(
				'post_id'    => self::OBJECT_ID,
				'meta_key'   => 'undo_colour',
				'meta_value' => 'blue',
			)
		);
		$checksums = $this->checksums( array( $wpdb->postmeta ) );

		$this->assertSame( 2, $this->revert( $entry_id, true ), $this->diagnostics() );
		$this->assertSame( $checksums, $this->checksums( array( $wpdb->postmeta ) ) );
		$this->assertStringContainsString( 'logical key reused', implode( "\n", $this->output_of_kind( 'warning' ) ) );
	}
}
