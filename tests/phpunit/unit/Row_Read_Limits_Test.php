<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Before_Image;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Row_Recorder;
use Tannich\Undo_Command\Statement_Counts;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * What the reads and journal writes of rows predict and check before they
 * use memory, how rows the key page found but the fetch did not return are
 * counted, and what the result check reads from mysqli_info().
 */
final class Row_Read_Limits_Test extends TestCase {

	const MB = 1048576;

	private $database;

	private $output;

	public function set_up() {
		parent::set_up();
		$this->database = new Fake_Database();
		$this->output   = array();
	}

	/**
	 * The fake database holds rows of 1 MB and the journal writes that carry
	 * them; PHPUnit keeps every test object until the run ends.
	 */
	public function tear_down() {
		$this->database = null;
		$this->output   = null;
		parent::tear_down();
	}

	private function recorder( $limits = null ) {
		$recorder = new Recorder(
			$this->database,
			new Journal( $this->database ),
			function ( $kind, $message ) {
				$this->output[] = array( $kind, $message );
			},
			$limits
		);
		$recorder->begin( 'eval ***' );
		$this->database->query_filter = array( $recorder, 'filter_query' );
		return $recorder;
	}

	private static function limits_at( $usage, $memory_limit = '128M' ) {
		return new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () use ( $usage ) {
				return $usage;
			},
			static function () use ( $memory_limit ) {
				return $memory_limit;
			}
		);
	}

	private function add_one_item( $value ) {
		$this->database->add_table(
			'wp_items',
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			array( 'id' ),
			array(
				array(
					'id' => '1',
					'v'  => $value,
				),
			)
		);
	}

	private function warnings() {
		$warnings = array();
		foreach ( $this->output as $line ) {
			if ( 'warning' === $line[0] ) {
				$warnings[] = $line[1];
			}
		}
		return $warnings;
	}

	private function row_inserts() {
		return $this->database->queries_starting_with( 'INSERT INTO `wp_undo_rows`' );
	}

	// Memory predicted before a fetch, before encoding a row and before a journal write.

	public function test_a_row_of_control_bytes_stops_at_the_memory_guard_before_it_is_encoded() {
		// 128M: the guard fires above 96 MB. The fetch needs 2 MB, encoding the row about 18 MB.
		$this->add_one_item( str_repeat( "\x01", self::MB ) );
		$recorder = $this->recorder( self::limits_at( 80 * self::MB ) );

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::MEMORY_WARNING ), $this->warnings() );
		$this->assertSame( array(), $this->row_inserts() );
	}

	public function test_a_row_of_plain_text_of_the_same_size_is_recorded_at_the_same_memory_use() {
		$this->add_one_item( str_repeat( 'x', self::MB ) );
		$recorder = $this->recorder( self::limits_at( 80 * self::MB ) );

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons() );
		$this->assertCount( 1, $this->row_inserts() );
	}

	public function test_the_memory_guard_runs_before_a_journal_write_and_drops_the_rows_not_written() {
		// Random hex compresses to about half: about 2 MB of hex in the INSERT, five copies of it while it is sent.
		$this->add_one_item( bin2hex( random_bytes( self::MB ) ) );
		$recorder = $this->recorder( self::limits_at( 88 * self::MB ) );

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::MEMORY_WARNING ), $this->warnings() );
		$this->assertSame( array(), $this->row_inserts() );
	}

	public function test_a_table_with_many_columns_is_fetched_in_groups_of_at_most_50000_values() {
		$columns = array( 'id' => 'int' );
		for ( $column = 1; $column <= 1000; ++$column ) {
			$columns[ 'c' . $column ] = 'utf8mb4';
		}
		$rows = array();
		for ( $id = 1; $id <= 120; ++$id ) {
			$rows[] = array_merge( array( 'id' => (string) $id ), array_fill_keys( array_slice( array_keys( $columns ), 1 ), null ) );
		}
		$this->database->add_table( 'wp_items', $columns, array( 'id' ), $rows );
		$recorder = $this->recorder();

		$this->database->query( 'UPDATE wp_items SET c1 = 1' );
		$recorder->close();

		$fetches = $this->database->queries_starting_with( 'SELECT `id`, `c1`, `c2`' );
		$this->assertCount( 6, $fetches, 'Three groups of at most 50 rows before the statement, three at close.' );
		$this->assertSame( array(), $recorder->reasons() );
	}

	// Rows the key page found and the fetch did not return.

	public function test_a_row_the_key_page_found_and_the_fetch_did_not_return_gives_rows_mismatch() {
		// The fake finds `01` in a key page but compares keys as numbers when it fetches by key.
		$this->add_one_item( 'a' );
		$this->database->tables['wp_items']['rows'][0]['id'] = '01';
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertContains( 'rows_mismatch', $recorder->reasons() );
	}

	// Journal statements and max_allowed_packet.

	public function test_a_row_that_alone_would_not_fit_in_one_journal_statement_prints_its_own_warning() {
		$this->database->session['max_allowed_packet'] = '300000';
		$this->add_one_item( bin2hex( random_bytes( 40000 ) ) );
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::PACKET_WARNING ), $this->warnings() );
	}

	public function test_the_bytes_counted_for_a_row_tuple_are_at_least_its_length_in_the_insert() {
		$this->database->add_table(
			'wp_items',
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			array( 'id' ),
			array(
				array(
					'id' => '7',
					'v'  => 'a value',
				),
			)
		);
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$inserts = $this->row_inserts();
		$this->assertCount( 1, $inserts );
		$rows   = ( new Journal( $this->database ) )->rows_table();
		$prefix = 'INSERT INTO `' . $rows . '` (entry_id, seq, table_name, pk_json, operation, before_data) VALUES ';
		$tuple  = substr( $inserts[0], strlen( $prefix ), - strlen( Journal::QUERY_MARKER ) );
		$this->assertMatchesRegularExpression( "/\\A\\([0-9]+, 1, UNHEX\\('([0-9a-f]+)'\\), UNHEX\\('([0-9a-f]+)'\\), 'U', UNHEX\\('([0-9a-f]+)'\\)\\)\\z/", $tuple );
		preg_match_all( "/UNHEX\\('([0-9a-f]+)'\\)/", $tuple, $hex_values );
		$counted = Journal::row_tuple_bytes( hex2bin( $hex_values[1][0] ), hex2bin( $hex_values[1][1] ), hex2bin( $hex_values[1][2] ) );
		$this->assertGreaterThanOrEqual( strlen( $tuple ) + 2, $counted );
		$this->assertLessThanOrEqual( strlen( $tuple ) + 2 + 19 + 9, $counted, 'Only the room for a longer entry id and sequence number is extra.' );
	}

	// Package reads and max_allowed_packet.

	public function test_a_key_page_longer_than_max_allowed_packet_allows_is_never_sent_and_gives_unsupported_statement() {
		$this->database->session['max_allowed_packet'] = (string) ( Before_Image::READ_MARGIN_BYTES + 60000 );
		$this->add_one_item( 'a' );
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y' WHERE v = '" . str_repeat( 'a', 60000 ) . "'" );
		$recorder->close();

		$this->assertSame( array(), $this->database->queries_starting_with( 'SELECT `id`, (IFNULL' ) );
		$this->assertSame( array( 'unsupported_statement' ), $recorder->reasons() );
	}

	public function test_a_fetch_by_key_longer_than_max_allowed_packet_allows_is_sent_in_parts() {
		$columns = array( 'id' => 'int' );
		for ( $column = 1; $column <= 10; ++$column ) {
			$columns[ 'c' . $column ] = 'utf8mb4';
		}
		$rows = array();
		for ( $id = 1000001; $id <= 1000500; ++$id ) {
			$rows[] = array_merge( array( 'id' => (string) $id ), array_fill_keys( array_slice( array_keys( $columns ), 1 ), 'x' ) );
		}
		$this->database->add_table( 'wp_items', $columns, array( 'id' ), $rows );
		$max_allowed_packet                            = Before_Image::READ_MARGIN_BYTES + 2000;
		$this->database->session['max_allowed_packet'] = (string) $max_allowed_packet;
		$recorder                                      = $this->recorder();

		$this->database->query( "UPDATE wp_items SET c1 = 'y'" );
		$recorder->close();

		$fetches = $this->database->queries_starting_with( 'SELECT `id`, `c1`, `c2`' );
		$this->assertGreaterThan( 1, count( $fetches ) );
		$this->assertLessThanOrEqual( $max_allowed_packet - Before_Image::READ_MARGIN_BYTES, max( array_map( 'strlen', $fetches ) ) );
	}

	// LAST_INSERT_ID() across journal batches.

	public function test_a_failed_last_insert_id_restore_in_the_first_of_several_batches_stops_recording() {
		// 500 rows whose before-images do not compress take more than the 4 MB of one journal batch.
		$rows = array();
		for ( $id = 1; $id <= 500; ++$id ) {
			$rows[] = array(
				'id' => (string) $id,
				'v'  => random_bytes( 10000 ),
			);
		}
		$this->database->add_table(
			'wp_items',
			array(
				'id' => 'int',
				'v'  => 'utf8mb4',
			),
			array( 'id' ),
			$rows
		);
		$recorder                = $this->recorder();
		$rows_began              = false;
		$this->database->failure = static function ( $query ) use ( &$rows_began ) {
			if ( 0 === strpos( $query, 'INSERT INTO `wp_undo_rows`' ) ) {
				$rows_began = true;
			} elseif ( $rows_began && 0 === strpos( $query, 'SELECT LAST_INSERT_ID(CAST(' ) ) {
				return 'restore failed';
			}
			return null;
		};

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$this->database->failure = null;
		$recorder->close();

		$this->assertContains( 'recording_error', $recorder->reasons() );
		$this->assertCount( 1, $this->row_inserts(), 'No batch is written after the one whose restore failed.' );
		$this->assertStringContainsString( 'LAST_INSERT_ID() was changed', implode( "\n", $this->warnings() ) );
	}

	// "Rows matched".

	public function data_update_info_texts() {
		return array(
			'English' => array( 'Rows matched: 3  Changed: 1  Warnings: 0', 3 ),
			'German'  => array( 'Datensätze gefunden: 12  Geändert: 0  Warnungen: 0', 12 ),
			'none'    => array( '', null ),
		);
	}

	/**
	 * @dataProvider data_update_info_texts
	 */
	public function test_rows_matched_is_the_first_number_of_the_info_text_in_any_language( $info, $matched ) {
		$this->assertSame( $matched, Statement_Counts::rows_matched( $info ) );
	}
}
