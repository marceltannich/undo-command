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
 * Row recording without WordPress: batches, the transaction invariant, the
 * size limit and the memory guard, with a fake database that knows one
 * table `wp_items` (integer key `id`).
 */
final class Recorder_Rows_Test extends TestCase {

	const MB = 1048576;

	private $database;

	private $output;

	public function set_up() {
		parent::set_up();
		$this->database = new Fake_Database();
		$this->output   = array();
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

	private function add_items( $count, $value_length = 10 ) {
		$rows = array();
		for ( $id = 1; $id <= $count; ++$id ) {
			$rows[] = array(
				'id' => (string) $id,
				'v'  => str_pad( (string) $id, $value_length, 'x' ),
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

	private function key_pages() {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return false !== strpos( $query, 'FROM `wp_items`' ) && false !== strpos( $query, 'ORDER BY `id` LIMIT 500' );
				}
			)
		);
	}

	private function row_fetches() {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return 0 === strpos( $query, 'SELECT `id`, `v` FROM `wp_items` WHERE `id` IN (' );
				}
			)
		);
	}

	private function row_inserts() {
		return $this->database->queries_starting_with( 'INSERT INTO `wp_undo_rows`' );
	}

	public function test_send_reads_to_masters_is_called_once_when_recording_starts() {
		$database = new class() {
			public $base_prefix = 'wp_';

			public $calls = 0;

			public function send_reads_to_masters() {
				++$this->calls;
			}
		};

		$recorder = new Recorder( $database, new Journal( $database ), static function () {} );
		$recorder->begin( 'eval ***' );

		$this->assertSame( 1, $database->calls );
	}

	public function test_a_connection_without_send_reads_to_masters_is_left_alone() {
		$recorder = new Recorder( $this->database, new Journal( $this->database ), static function () {} );
		$recorder->begin( 'eval ***' );

		$this->assertSame( array(), $this->database->queries );
	}

	public function test_1001_rows_are_read_in_three_batches_and_written_in_three_journal_batches() {
		$this->add_items( 1001 );
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertCount( 3, $this->key_pages(), 'Key pages of the before-image' );
		$this->assertCount( 6, $this->row_fetches(), 'Rows fetched by key: three before-image groups, three after-image groups' );
		$this->assertCount( 3, $this->row_inserts() );
		$this->assertSame( array(), $recorder->reasons() );
		$this->assertSame( array( 'Recorded as undo entry 1.' ), $this->output_of_kind( 'log' ) );
	}

	public function test_inserts_upserts_updates_and_deletes_without_reasons_of_their_own_get_none() {
		$this->assertSame( array(), Statement_Router::statement_reasons( Statement::parse( "INSERT INTO wp_items (id, v) VALUES (1, 'a')" ) ) );
		$this->assertSame( array(), Statement_Router::statement_reasons( Statement::parse( "INSERT INTO wp_items (id, v) VALUES (1, 'a') ON DUPLICATE KEY UPDATE v = VALUES(v)" ) ) );
		$this->assertSame( array(), Statement_Router::statement_reasons( Statement::parse( "UPDATE wp_items SET v = 'a' WHERE id = 1" ) ) );
		$this->assertSame( array(), Statement_Router::statement_reasons( Statement::parse( 'DELETE FROM wp_items WHERE id = 1' ) ) );
	}

	// The transaction invariant: every way into a state where rows are held adds a reason.

	public function data_ways_into_a_possibly_open_transaction() {
		return array(
			'start transaction'     => array( array( 'START TRANSACTION' ) ),
			'begin'                 => array( array( 'BEGIN' ) ),
			'xa start'              => array( array( "XA START 'x'" ) ),
			'set autocommit zero'   => array( array( 'SET autocommit = 0' ) ),
			'commit and chain'      => array( array( 'COMMIT AND CHAIN' ) ),
			'call'                  => array( array( 'CALL p()' ) ),
			'lock tables'           => array( array( 'LOCK TABLES wp_items WRITE' ) ),
			'leading comment'       => array( array( '/* x */ CALL p()' ) ),
			'set completion type'   => array( array( 'SET completion_type = 1' ) ),
			'prepare and execute'   => array( array( "PREPARE s FROM 'SET autocommit = 0'", 'EXECUTE s' ) ),
			'mariadb set statement' => array( array( 'SET STATEMENT max_statement_time = 1 FOR CALL p()' ) ),
		);
	}

	/**
	 * @dataProvider data_ways_into_a_possibly_open_transaction
	 */
	public function test_every_way_into_a_possibly_open_transaction_adds_a_reason_so_held_rows_never_close_ready( $statements ) {
		$this->add_items( 2 );
		$recorder = $this->recorder();

		foreach ( $statements as $statement ) {
			$this->database->query( $statement );
		}
		$this->database->query( "UPDATE wp_items SET v = 'y'" );

		$this->assertNotSame( array(), $recorder->reasons() );
		$recorder->close();
		$this->assertStringContainsString( '(partial: ', implode( "\n", $this->output_of_kind( 'log' ) ) );
	}

	public function test_autocommit_off_found_by_the_session_check_adds_transaction() {
		$this->add_items( 2 );
		$this->database->session['autocommit'] = '0';
		$recorder                              = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );

		$this->assertSame( array( 'transaction' ), $recorder->reasons() );
		$this->assertSame( array(), $this->row_inserts() );
	}

	public function test_a_recorder_error_that_makes_the_state_unknown_adds_recording_error() {
		$this->add_items( 2 );
		$recorder                = $this->recorder();
		$this->database->failure = static function ( $query ) {
			return false !== strpos( $query, 'SHOW KEYS' ) ? new \LogicException( 'unexpected' ) : null;
		};

		$this->database->query( "UPDATE wp_items SET v = 'y'" );

		$this->assertContains( 'recording_error', $recorder->reasons() );
	}

	// Size limit and memory guard.

	public function test_the_size_limit_stops_recording_once_with_the_size_warning() {
		$this->add_items( 20, 200 );
		$recorder = $this->recorder( new Recording_Limits( 200 ) );

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$this->database->query( 'DELETE FROM wp_items WHERE id = 20' );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::SIZE_WARNING ), $this->output_of_kind( 'warning' ) );
		$this->assertCount( 1, $this->key_pages(), 'No before-image is read after the stop.' );
		$this->assertGreaterThan( 0, count( $this->row_inserts() ), 'The rows read before the stop are written.' );
	}

	public function test_the_memory_guard_stops_recording_once_with_the_memory_warning() {
		$this->add_items( 3 );
		$recorder = $this->recorder(
			new Recording_Limits(
				Recording_Limits::SIZE_LIMIT,
				static function () {
					return 97 * self::MB;
				},
				static function () {
					return '128M';
				}
			)
		);

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$this->database->query( "UPDATE wp_items SET v = 'z'" );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array( Recording_Limits::MEMORY_WARNING ), $this->output_of_kind( 'warning' ) );
	}

	public function test_only_the_warning_of_the_limit_that_stopped_recording_prints() {
		$this->add_items( 3, 200 );
		$memory_usage = 0;
		$recorder     = $this->recorder(
			new Recording_Limits(
				20,
				static function () use ( &$memory_usage ) {
					return $memory_usage;
				},
				static function () {
					return '64M';
				}
			)
		);

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$memory_usage = 60 * self::MB;
		$this->database->query( "UPDATE wp_items SET v = 'z'" );
		$recorder->close();

		$this->assertSame( array( Recording_Limits::SIZE_WARNING ), $this->output_of_kind( 'warning' ) );
	}

	public function test_the_memory_guard_never_fires_without_a_memory_limit() {
		$this->add_items( 3 );
		$recorder = $this->recorder(
			new Recording_Limits(
				Recording_Limits::SIZE_LIMIT,
				static function () {
					return PHP_INT_MAX;
				},
				static function () {
					return '-1';
				}
			)
		);

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	// Debug output.

	public function test_debug_lines_name_the_counts_and_never_a_row_value() {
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
					'v'  => 'sk_live_row_secret',
				),
			)
		);
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y' WHERE id = 1" );
		$recorder->close();

		$debug = implode( "\n", $this->output_of_kind( 'debug' ) );
		$this->assertStringContainsString( 'update on wp_items: 1 row read, 1 recorded, 0 excluded, 0 recorded before.', $debug );
		$this->assertStringNotContainsString( 'sk_live', $debug );
	}

	// Packet size and write errors.

	private function add_random_items( $count, $bytes ) {
		$rows = array();
		for ( $id = 1; $id <= $count; ++$id ) {
			$rows[] = array(
				'id' => (string) $id,
				'v'  => bin2hex( random_bytes( $bytes ) ),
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
	}

	public function test_journal_writes_stay_below_a_small_max_allowed_packet() {
		// Room for 18,928 compressed bytes per journal statement; each row compresses to about 10 KB.
		$this->database->session['max_allowed_packet'] = '300000';
		$this->add_random_items( 3, 10000 );
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array(), $recorder->reasons() );
		$this->assertCount( 3, $this->row_inserts() );
		foreach ( $this->row_inserts() as $insert ) {
			$this->assertLessThan( 300000, strlen( $insert ) );
		}
	}

	public function test_a_row_that_alone_would_not_fit_in_one_journal_statement_gives_size_limit() {
		$this->database->session['max_allowed_packet'] = '300000';
		$this->add_random_items( 1, 40000 );
		$recorder = $this->recorder();

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertSame( array( 'size_limit' ), $recorder->reasons() );
		$this->assertSame( array(), $this->row_inserts() );
	}

	public function test_a_failed_row_write_names_the_error_number_and_never_the_server_message() {
		$this->add_items( 2 );
		$recorder                = $this->recorder();
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT INTO `wp_undo_rows`' ) ? "Duplicate entry 'sk_live_row_secret' for key 'PRIMARY'" : null;
		};

		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$recorder->close();

		$this->assertContains( 'recording_error', $recorder->reasons() );
		$this->assertSame( array( 'wp undo stopped recording this command: a journal row write failed (MySQL error 0). The entry is marked partial.' ), $this->output_of_kind( 'warning' ) );
	}

	public function test_set_sql_mode_of_another_connection_object_leaves_the_session_and_the_result_check_alone() {
		$this->add_items( 2 );
		$recorder = $this->recorder();
		$this->database->query( "UPDATE wp_items SET v = 'y'" );
		$queries_before = count( $this->database->queries );

		$other = new Fake_Database();
		$other->apply_incompatible_sql_modes( array( $recorder, 'mark_session_stale' ), array() );
		$this->database->query( 'SELECT 1' );

		$session_queries = array_filter(
			array_slice( $this->database->queries, $queries_before ),
			static function ( $query ) {
				return false !== strpos( $query, '@@SESSION.sql_mode' );
			}
		);
		$this->assertSame( array(), $session_queries );
		$this->assertSame( array(), $recorder->reasons() );
	}
}
