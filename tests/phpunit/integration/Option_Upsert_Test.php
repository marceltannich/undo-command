<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Recorder;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.RestrictedFunctions -- Test statements on the options table, and second connections.

/**
 * The options API against the real wpdb: add_option() and update_option()
 * write with an upsert, transients are excluded, and the `cron` option is
 * checked when it is first added (docs/design.md "Upserts", "Scheduled events").
 */
final class Option_Upsert_Test extends Recording_Test_Case {

	const OPTION = 'undo_test_upsert_option';

	private $cron_before = null;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->cron_before = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'" );
		$this->forget_options();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s, %s)", self::OPTION, '_transient_undo_test_transient', '_transient_timeout_undo_test_transient', 'undo_test_secret_option' ) );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'cron'" );
		if ( null !== $this->cron_before ) {
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => 'cron',
					'option_value' => $this->cron_before,
					'autoload'     => 'yes',
				)
			);
		}
		$this->forget_options();
		parent::tear_down();
	}

	private function forget_options() {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'cron', 'options' );
	}

	private function journal_of_only_entry() {
		$entry = $this->only_entry();
		return array( $entry, $this->journal_rows( $entry['id'] ) );
	}

	private function stored_option_id( $option_name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
	}

	public function test_add_option_of_a_new_name_is_ready_with_one_inserted_row() {
		$recorder = $this->started_recorder();
		add_option( self::OPTION, 'value', '', false );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'I', $rows[0]['operation'] );
		$this->assertSame( '{"option_id":"' . $this->stored_option_id( self::OPTION ) . '"}', $rows[0]['pk_json'] );
	}

	public function test_add_option_of_a_name_that_exists_updates_it_and_keeps_the_first_row() {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => self::OPTION,
				'option_value' => 'stored',
				'autoload'     => 'off',
			)
		);
		// WordPress believes the option does not exist, so add_option() sends its upsert.
		wp_cache_set( 'notoptions', array( self::OPTION => true ), 'options' );

		$recorder = $this->started_recorder();
		add_option( self::OPTION, 'added', '', false );
		$recorder->close();

		$this->assertSame( 'added', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ), 'Fixture: the upsert updated the existing row.' );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'U', $rows[0]['operation'] );
		$this->assertSame( 'stored', $rows[0]['before']['option_value'] );
	}

	public function test_update_option_of_an_existing_name_is_ready() {
		add_option( self::OPTION, 'before', '', false );

		$recorder = $this->started_recorder();
		update_option( self::OPTION, 'after' );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'U' ), array_column( $rows, 'operation' ) );
	}

	public function test_update_option_of_a_new_name_is_ready_with_one_inserted_row() {
		$recorder = $this->started_recorder();
		update_option( self::OPTION, 'new' );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
	}

	public function test_a_non_ascii_value_which_wpdb_checks_first_is_ready() {
		$recorder = $this->started_recorder();
		add_option( self::OPTION, "Z\u{FC}rich \u{1F600}", '', false );
		$recorder->close();

		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
		$this->assertSame( "Z\u{FC}rich \u{1F600}", get_option( self::OPTION ) );
	}

	public function test_a_transient_set_through_set_transient_is_excluded_by_statement() {
		$recorder = $this->started_recorder();
		set_transient( 'undo_test_transient', 'x' );
		$recorder->close();

		$this->assertSame( array(), $this->entries() );
		$this->assertGreaterThan( 0, $recorder->excluded_count() );
	}

	public function test_the_values_deprecation_warning_of_mysql_does_not_make_the_entry_partial() {
		global $wpdb;

		$recorder = $this->started_recorder();
		add_option( self::OPTION, 'value', '', false );
		$warnings = mysqli_warning_count( $wpdb->dbh );
		$recorder->close();

		if ( ! self::is_mariadb() ) {
			$this->assertGreaterThan( 0, $warnings, 'Fixture: MySQL 8.0 warns about VALUES() in ON DUPLICATE KEY UPDATE.' );
		}
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
	}

	public function test_rows_stay_held_when_the_statement_that_opens_a_transaction_may_not_run_package_queries_and_the_closer_writes_them() {
		global $wpdb;
		if ( self::is_mariadb() ) {
			$this->markTestSkipped( 'Needs the VALUES() deprecation warning of MySQL 8.0, which MariaDB does not give.' );
		}

		$observer = $this->second_connection();
		$recorder = $this->started_recorder();
		add_option( self::OPTION, 'value', '', false );
		$this->assertGreaterThan( 0, mysqli_warning_count( $wpdb->dbh ), 'Fixture: the upsert leaves a warning the next statement could read.' );
		$wpdb->query( 'START TRANSACTION' );
		$journal_rows = (int) $observer->query( 'SELECT COUNT(*) FROM ' . ( new \Tannich\Undo_Command\Journal( $wpdb ) )->rows_table() )->fetch_row()[0];
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		$this->assertSame( 0, $journal_rows, 'No package query runs in the filter of a statement that may read the warnings: the row stays held.' );
		list( $entry, $rows ) = $this->journal_of_only_entry();
		$this->assertSame( 'partial', $entry['status'] );
		$this->assertSame( array( 'transaction' ), $this->reasons_of( $entry ) );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
		$this->assertSame( array( '{"option_id":"' . $this->stored_option_id( self::OPTION ) . '"}' ), array_column( $rows, 'pk_json' ) );
		$observer->close();
	}

	public function test_a_secret_option_value_is_absent_from_debug_output() {
		$recorder = $this->started_recorder();
		add_option( 'undo_test_secret_option', 'SECRETVALUE', '', false );
		update_option( 'undo_test_secret_option', 'SECRETAFTER' );
		$recorder->close();

		$debug = implode( "\n", $this->output_of_kind( 'debug' ) );
		$this->assertStringContainsString( 'upsert on ' . $GLOBALS['wpdb']->options, $debug );
		$this->assertStringNotContainsString( 'SECRET', $debug );
	}

	// The cron option first added during the command (criterion 8).

	private function schedule_with_cron_deleted( $other_process_writes ) {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'cron'" );
		$this->forget_options();

		$recorder = $this->started_recorder();
		wp_schedule_single_event( time() + 3600, 'undo_test_cron_hook' );
		if ( $other_process_writes ) {
			$other = $this->second_connection();
			$other->query( "UPDATE {$wpdb->options} SET option_value = 'a:1:{s:7:\"version\";i:2;}' WHERE option_name = 'cron'" );
			$other->close();
		}
		$recorder->close();
		return $this->journal_of_only_entry();
	}

	public function test_cron_added_through_add_option_is_ready_when_nobody_else_writes_it() {
		list( $entry, $rows ) = $this->schedule_with_cron_deleted( false );

		$this->assertSame( 'ready', $entry['status'], (string) $entry['partial_reasons'] );
		$this->assertSame( array( 'I' ), array_column( $rows, 'operation' ) );
	}

	public function test_cron_added_through_add_option_and_written_by_another_process_before_close_is_partial() {
		list( $entry ) = $this->schedule_with_cron_deleted( true );

		$this->assertSame( array( Recorder::REASON_CRON_CHANGED ), $this->reasons_of( $entry ) );
	}
}
