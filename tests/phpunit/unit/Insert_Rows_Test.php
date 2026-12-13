<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Statement;
use Tannich\Undo_Command\Statement_Router;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * Inserts without WordPress: where the key of a generated id comes from,
 * what an insert that reports no id means, the reasons of plain inserts and
 * upserts, and the memory guard with inserted rows. The counts of each
 * statement come from an injected reader instead of mysqli.
 */
final class Insert_Rows_Test extends TestCase {

	private $database;

	private $output;

	/**
	 * What the injected reader reports for the last statement.
	 *
	 * @var array
	 */
	private $counts;

	public function tear_down() {
		$this->database = null;
		$this->output   = null;
		$this->counts   = null;
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		$this->database = new Fake_Database();
		$this->output   = array();
		$this->counts   = array(
			'matched'    => null,
			'affected'   => 1,
			'errno'      => 0,
			'insert_id'  => '0',
			'connection' => 0,
		);
		$this->database->add_table(
			'wp_items',
			array(
				'id' => 'auto',
				'v'  => 'utf8mb4',
			),
			array( 'id' )
		);
	}

	private function recorder( $limits = null ) {
		$recorder = new Recorder(
			$this->database,
			new Journal( $this->database ),
			function ( $kind, $message ) {
				$this->output[] = array( $kind, $message );
			},
			$limits,
			null,
			function () {
				return $this->counts;
			}
		);
		$recorder->begin( 'eval ***' );
		$this->database->query_filter = array( $recorder, 'filter_query' );
		return $recorder;
	}

	/**
	 * Sends an insert of a row the server would give the id $id, and makes the row exist.
	 */
	private function insert_row( $id ) {
		$this->database->query( "INSERT INTO wp_items (v) VALUES ('value')" );
		$this->database->tables['wp_items']['rows'][] = array(
			'id' => (string) $id,
			'v'  => 'value',
		);
		$this->counts['insert_id']                    = (string) $id;
	}

	private function journal_row_inserts() {
		return $this->database->queries_starting_with( 'INSERT INTO `wp_undo_rows`' );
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

	public function test_a_generated_key_comes_from_the_connections_insert_id_and_never_from_last_insert_id_or_wpdb_insert_id() {
		$this->database->last_insert_id = 999;
		$recorder                       = $this->recorder();

		$this->insert_row( 777 );
		$this->database->insert_id = 888;
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons() );
		$this->assertCount( 1, $this->journal_row_inserts() );
		$this->assertStringContainsString( bin2hex( '{"id":"777"}' ), $this->journal_row_inserts()[0] );
		$this->assertStringNotContainsString( bin2hex( '{"id":"999"}' ), $this->journal_row_inserts()[0] );
		$this->assertStringNotContainsString( bin2hex( '{"id":"888"}' ), $this->journal_row_inserts()[0] );
	}

	public function test_a_generated_key_without_an_insert_id_gives_rows_mismatch_and_no_row() {
		$recorder = $this->recorder();

		$this->database->query( "INSERT INTO wp_items (v) VALUES ('value')" );
		$this->counts['insert_id'] = '0';
		$recorder->close();

		$this->assertSame( array( 'rows_mismatch' ), $recorder->reasons() );
		$this->assertSame( array(), $this->journal_row_inserts() );
	}

	public function test_a_failed_insert_adds_no_reason_and_as_the_only_write_creates_no_entry() {
		$recorder = $this->recorder();

		$this->database->query( "INSERT INTO wp_items (id, v) VALUES (1, 'value')" );
		$this->counts['errno']    = 1062;
		$this->counts['affected'] = -1;
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons() );
		$this->assertNull( $recorder->entry_id() );
		// The entry row is created before the insert is sent, and deleted at close because it holds nothing.
		$this->assertCount( 1, $this->database->queries_starting_with( 'INSERT INTO `wp_undo_entries`' ) );
		$this->assertCount( 1, $this->database->queries_starting_with( 'DELETE FROM `wp_undo_entries`' ) );
	}

	public function test_plain_inserts_and_upserts_get_no_reason_of_their_own_and_after_the_fact_they_still_do() {
		$insert = Statement::parse( "INSERT INTO wp_items (id, v) VALUES (1, 'a')" );
		$upsert = Statement::parse( "INSERT INTO wp_items (id, v) VALUES (1, 'a') ON DUPLICATE KEY UPDATE v = VALUES(v)" );

		$this->assertSame( array(), Statement_Router::statement_reasons( $insert ) );
		$this->assertSame( array(), Statement_Router::statement_reasons( $upsert ) );
		$this->assertSame( array( 'unsupported_statement' ), Statement_Router::after_the_fact_reasons( $insert ) );
		$this->assertSame( array( 'unsupported_statement' ), Statement_Router::after_the_fact_reasons( $upsert ) );
	}

	public function test_inserted_rows_count_toward_the_memory_guard_and_a_stop_drops_the_held_row() {
		$memory   = 0;
		$limits   = new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () use ( &$memory ) {
				return $memory;
			},
			static function () {
				return '128M';
			}
		);
		$recorder = $this->recorder( $limits );

		for ( $id = 1; $id <= 3; ++$id ) {
			$this->insert_row( $id );
		}
		$this->insert_row( 4 );
		// The fourth row is kept when the fifth statement settles it, now close to the limit.
		$memory = 120 * 1048576;
		$this->insert_row( 5 );
		// Only the guard at the time a row is kept may stop recording, not one at close.
		$memory = 0;
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::MEMORY_WARNING ), $this->output_of_kind( 'warning' ) );
		// Rows are held across statements until a batch is full; the stop drops every held row.
		$written = implode( ' ', $this->journal_row_inserts() );
		foreach ( array( 1, 2, 3, 4, 5 ) as $id ) {
			$this->assertStringNotContainsString( bin2hex( '{"id":"' . $id . '"}' ), $written );
		}
		$this->assertCount( 5, $this->database->queries_starting_with( 'INSERT INTO wp_items' ), 'Every statement of the command ran.' );
	}
}
