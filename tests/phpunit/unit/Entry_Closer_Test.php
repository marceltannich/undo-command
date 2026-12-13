<?php

namespace Tannich\Undo_Command\Tests\Unit;

use RuntimeException;
use Tannich\Undo_Command\Before_Image;
use Tannich\Undo_Command\Entry;
use Tannich\Undo_Command\Entry_Closer;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Retention;
use Tannich\Undo_Command\Session;
use Tannich\Undo_Command\Transaction_State;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The two-step close on its own, with a fake database: when the closer rolls
 * back, writes, commits and prints the "Recorded as" line.
 */
final class Entry_Closer_Test extends TestCase {

	private $database;

	private $transactions;

	private $entry;

	private $closer;

	private $output;

	private $catch_up_calls;

	private $rows;

	public function set_up() {
		parent::set_up();
		$this->database       = new Fake_Database();
		$this->transactions   = new Transaction_State();
		$this->output         = array();
		$this->catch_up_calls = 0;
		$journal              = new Journal( $this->database );
		$queries              = new Package_Queries( $this->database, $journal );
		$output               = function ( $kind, $message ) {
			$this->output[] = array( $kind, $message );
		};
		$session              = new Session( $this->database, $journal, $this->transactions, $queries, $output );
		$rows                 = new Before_Image( $this->database, $journal, $queries, new Recording_Limits() );
		$this->entry          = new Entry( $this->database, $journal, $this->transactions, $session, $queries, $output, $rows );
		$this->entry->begin( 'post delete 1' );
		$this->closer = new Entry_Closer(
			$this->database,
			$journal,
			$this->entry,
			$this->transactions,
			$queries,
			$output,
			function () {
				++$this->catch_up_calls;
			},
			$rows,
			static function () {},
			new Retention()
		);
		$this->rows   = $rows;
	}

	private function output_of_kind( $kind ) {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( $kind === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	private function entry_closes() {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return 0 === strpos( $query, 'UPDATE `wp_undo_entries` SET finished_at' );
				}
			)
		);
	}

	public function test_an_entry_without_anything_to_record_writes_nothing_and_prints_nothing() {
		$this->closer->close();

		$this->assertSame( array(), $this->entry_closes() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertSame( 1, $this->catch_up_calls );
		$this->assertTrue( $this->entry->is_closed() );
	}

	public function test_close_settles_first_writes_the_entry_once_and_prints_the_recorded_line_once() {
		$this->entry->add_reasons( array( 'schema' ) );

		$this->closer->close();
		$this->closer->close();

		$this->assertCount( 1, $this->entry_closes() );
		$this->assertSame( array( 'Recorded as undo entry 1 (partial: schema).' ), $this->output_of_kind( 'log' ) );
		$this->assertSame( 1, $this->catch_up_calls );
	}

	public function test_a_fatal_error_closes_at_once_and_rolls_back_an_open_transaction_first() {
		$this->transactions->mark_unknown();
		$this->entry->add_reasons( array( 'unsupported_statement' ) );

		$this->closer->on_shutdown(
			array(
				'type'    => E_ERROR,
				'message' => 'Call to undefined function',
			)
		);

		$rollback = array_search( 'ROLLBACK /* undo-command */', $this->database->queries, true );
		$insert   = array_search( $this->database->queries_starting_with( 'INSERT INTO `wp_undo_entries`' )[0], $this->database->queries, true );
		$commit   = array_search( 'COMMIT /* undo-command */', $this->database->queries, true );
		$this->assertNotFalse( $rollback );
		$this->assertGreaterThan( $rollback, $insert );
		$this->assertGreaterThan( $insert, $commit );
		$this->assertCount( 1, $this->entry_closes() );
	}

	public function test_at_a_normal_end_without_a_transaction_the_entry_closes_at_once() {
		$this->entry->add_reasons( array( 'schema' ) );

		$this->closer->close_at_normal_end();

		$this->assertCount( 1, $this->entry_closes() );
		$this->assertSame( array(), $this->database->queries_starting_with( 'ROLLBACK' ) );
		$this->assertSame( array( 'Recorded as undo entry 1 (partial: schema).' ), $this->output_of_kind( 'log' ) );
	}

	public function test_a_failed_rollback_writes_nothing_more_and_prints_no_recorded_line() {
		$this->transactions->mark_unknown();
		$this->entry->add_reasons( array( 'unsupported_statement' ) );
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'ROLLBACK' ) ? 'Lock wait timeout exceeded' : null;
		};

		$this->closer->close();

		$this->assertSame( array(), $this->entry_closes() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertSame( array( 'wp undo could not record this command: ROLLBACK failed: Lock wait timeout exceeded.' ), $this->output_of_kind( 'warning' ) );
	}

	public function test_a_settle_error_in_the_closer_stops_recording_with_recording_error() {
		$closer = new Entry_Closer(
			$this->database,
			new Journal( $this->database ),
			$this->entry,
			$this->transactions,
			new Package_Queries( $this->database, new Journal( $this->database ) ),
			static function () {},
			static function () {
				throw new RuntimeException( 'settle failed' );
			},
			$this->rows,
			static function () {},
			new Retention()
		);

		$closer->close();

		$this->assertSame( array( 'recording_error' ), $this->entry->reasons() );
		// "When unsure it is open": the closer rolls back before its write.
		$this->assertCount( 1, $this->database->queries_starting_with( 'ROLLBACK' ) );
	}

	public function data_memory_limits() {
		return array(
			'megabytes' => array( '128M', 134217728 ),
			'gigabytes' => array( '1G', 1073741824 ),
			'kilobytes' => array( '512k', 524288 ),
			'bytes'     => array( '1048576', 1048576 ),
			'unlimited' => array( '-1', 0 ),
			'empty'     => array( '', 0 ),
		);
	}

	/**
	 * @dataProvider data_memory_limits
	 */
	public function test_memory_limit_values_are_read_in_bytes( $memory_limit, $expected_bytes ) {
		$this->assertSame( $expected_bytes, Entry_Closer::bytes( $memory_limit ) );
	}
}
