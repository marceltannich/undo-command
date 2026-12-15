<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The unchanged-row rule compares bytes, never a collation: a fake table
 * `wp_items` is read for the before-image, the test sets the rows the
 * server would hold after the statement, and the close drops exactly the
 * rows whose values are the same bytes as before.
 */
final class Unchanged_Rows_Test extends TestCase {

	private $database;

	private $output;

	public function set_up() {
		parent::set_up();
		$this->database = new Fake_Database();
		$this->output   = array();
	}

	/**
	 * Records an update of every row of `wp_items` that turned $before into $after, and returns the ids of the rows dropped at close.
	 */
	private function dropped_ids( array $columns, array $before, array $after ) {
		$this->database->add_table( 'wp_items', $columns, array( 'id' ), $before );
		$recorder = new Recorder(
			$this->database,
			new Journal( $this->database ),
			function ( $kind, $message ) {
				$this->output[] = array( $kind, $message );
			}
		);
		$recorder->begin( 'eval ***' );
		$this->database->query_filter = array( $recorder, 'filter_query' );

		$this->database->query( 'UPDATE wp_items SET v = v' );
		$this->database->tables['wp_items']['rows'] = $after;
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons(), print_r( $this->output, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test diagnostics.
		$dropped_seqs = array();
		foreach ( $this->database->queries_starting_with( 'DELETE FROM `wp_undo_rows`' ) as $query ) {
			$this->assertSame( 1, preg_match( '/seq IN \(([0-9, ]+)\)/', $query, $seqs ), $query );
			$dropped_seqs = array_merge( $dropped_seqs, array_map( 'intval', explode( ', ', $seqs[1] ) ) );
		}
		// Rows are read in key order, so the sequence numbers follow the rows of $before.
		$dropped_ids = array();
		foreach ( $dropped_seqs as $seq ) {
			$dropped_ids[] = $before[ $seq - 1 ]['id'];
		}
		return $dropped_ids;
	}

	private static function items( array $values ) {
		$rows = array();
		foreach ( $values as $index => $value ) {
			$rows[] = array(
				'id' => (string) ( $index + 1 ),
				'v'  => $value,
			);
		}
		return $rows;
	}

	public function test_binary_values_that_are_not_utf8_are_compared_byte_for_byte() {
		$columns = array(
			'id' => 'int',
			'v'  => 'binary',
		);

		$dropped = $this->dropped_ids(
			$columns,
			self::items( array( "\xFF\x00\xC3", "\xFF\x00\xC3", "\x80" ) ),
			self::items( array( "\xFF\x00\xC3", "\xFF\x00\xC4", "\x80\x00" ) )
		);

		$this->assertSame( array( '1' ), $dropped );
	}

	public function test_null_and_the_empty_string_are_different_values() {
		$dropped = $this->dropped_ids(
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			self::items( array( null, '', null, '' ) ),
			self::items( array( '', null, null, '' ) )
		);

		$this->assertSame( array( '3', '4' ), $dropped );
	}

	public function test_trailing_spaces_and_case_are_changes_under_a_case_insensitive_pad_space_collation() {
		$dropped = $this->dropped_ids(
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			self::items( array( 'foo', 'foo', 'foo', 'Ä' ) ),
			self::items( array( 'Foo', 'foo ', 'foo', 'ä' ) )
		);

		$this->assertSame( array( '3' ), $dropped );
	}

	public function test_integers_and_floats_from_the_native_types_driver_option_compare_by_their_text() {
		$before = array(
			array(
				'id' => 1,
				'v'  => 0.1,
			),
			array(
				'id' => 2,
				'v'  => 0.1,
			),
			array(
				'id' => 3,
				'v'  => 7,
			),
			array(
				'id' => 4,
				'v'  => 7,
			),
		);
		$after  = array(
			array(
				'id' => 1,
				'v'  => 0.1,
			),
			array(
				'id' => 2,
				'v'  => 0.1 + 2.0E-17,
			),
			array(
				'id' => 3,
				'v'  => 7,
			),
			array(
				'id' => 4,
				'v'  => 8,
			),
		);

		$dropped = $this->dropped_ids(
			array(
				'id' => 'int',
				'v'  => 'int',
			),
			$before,
			$after
		);

		$this->assertSame( array( 1, 3 ), $dropped );
	}

	public function test_an_entry_whose_rows_were_all_unchanged_is_recorded_with_its_line() {
		$values  = self::items( array( 'a', 'b' ) );
		$dropped = $this->dropped_ids(
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			$values,
			$values
		);

		$this->assertSame( array( '1', '2' ), $dropped );
		$this->assertContains( array( 'log', 'Recorded as undo entry 1.' ), $this->output );
		$closing = $this->database->queries_starting_with( 'UPDATE `wp_undo_entries` SET finished_at' );
		$this->assertNotEmpty( $closing );
		$this->assertStringContainsString( "status = 'ready'", end( $closing ) );
		$this->assertStringContainsString( 'row_count = 0, byte_count = 0', end( $closing ) );
	}
}
