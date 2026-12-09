<?php

namespace Tannich\Undo_Command\Tests\Unit;

use RuntimeException;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Tannich\Undo_Command\Session;
use Tannich\Undo_Command\Transaction_State;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The session tracking on its own: the checks of the first write, staleness,
 * and when package queries may run.
 */
final class Session_Test extends TestCase {

	private $database;

	private $transactions;

	private $session;

	private $debug_lines;

	public function set_up() {
		parent::set_up();
		$this->database     = new Fake_Database();
		$this->transactions = new Transaction_State();
		$this->debug_lines  = array();
		$journal            = new Journal( $this->database );
		$this->session      = new Session(
			$this->database,
			$journal,
			$this->transactions,
			new Package_Queries( $this->database, $journal ),
			function ( $kind, $message ) {
				$this->debug_lines[] = array( $kind, $message );
			}
		);
	}

	private function session_queries() {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return false !== strpos( $query, '@@SESSION.sql_mode' );
				}
			)
		);
	}

	public function test_the_checks_run_once_and_send_one_session_query_and_one_table_query() {
		$this->assertFalse( $this->session->is_checked() );

		$this->assertSame( array(), $this->session->check_once() );
		$this->assertSame( array(), $this->session->check_once() );

		$this->assertTrue( $this->session->is_checked() );
		$this->assertCount( 2, $this->database->queries );
		$this->assertCount( 1, $this->session_queries() );
	}

	public function test_the_first_check_returns_the_missing_journal_tables() {
		$this->database->existing_tables = array( 'wp_undo_entries' );

		$this->assertSame( array( 'wp_undo_rows' ), $this->session->check_once() );
	}

	public function test_a_failed_session_query_throws_its_own_error_and_the_checks_run_again_later() {
		$this->database->failure = static function ( $query ) {
			return false !== strpos( $query, '@@SESSION.sql_mode' ) ? 'Lost connection' : null;
		};

		try {
			$this->session->check_once();
			$this->fail( 'The failed session query must throw.' );
		} catch ( RuntimeException $session_error ) {
			$this->assertSame( 'Lost connection', $session_error->getMessage() );
		}
		$this->assertFalse( $this->session->is_checked() );
	}

	public function test_reading_the_session_takes_its_reasons_and_lower_case_table_names() {
		$this->database->session['sql_mode']               = 'ANSI_QUOTES';
		$this->database->session['lower_case_table_names'] = '1';

		$this->session->read();

		$this->assertSame( array( 'sql_mode' ), $this->session->reasons() );
		$this->assertSame( 1, $this->session->lower_case_table_names() );
		$this->assertSame( array( array( 'debug', 'The session does not allow reading statement text (sql_mode).' ) ), $this->debug_lines );
	}

	public function test_autocommit_off_in_the_session_counts_as_a_possibly_open_transaction() {
		$this->database->session['autocommit'] = '0';

		$this->session->read();

		$this->assertTrue( $this->transactions->may_be_open() );
	}

	public function test_reading_the_session_clears_staleness() {
		$this->session->mark_stale();
		$this->assertTrue( $this->session->is_stale() );

		$this->session->read();

		$this->assertFalse( $this->session->is_stale() );
	}

	public function test_an_unchanged_connection_does_not_make_the_session_stale() {
		$this->session->read();

		$this->session->notice_connection_change();

		$this->assertFalse( $this->session->is_stale() );
	}

	public function data_statements_that_read_a_result_of_the_previous_one() {
		return array(
			'found rows'     => array( 'SELECT FOUND_ROWS()' ),
			'row count'      => array( 'select row_count()' ),
			'last insert id' => array( 'INSERT INTO t (a) VALUES (LAST_INSERT_ID())' ),
			'show warnings'  => array( 'SHOW WARNINGS' ),
			'show errors'    => array( 'SHOW ERRORS' ),
			'show count'     => array( 'SHOW COUNT(*) WARNINGS' ),
			'warning count'  => array( 'SELECT @@warning_count' ),
			'error count'    => array( 'SELECT @@error_count' ),
			'diagnostics'    => array( 'GET DIAGNOSTICS @n = NUMBER' ),
		);
	}

	/**
	 * @dataProvider data_statements_that_read_a_result_of_the_previous_one
	 */
	public function test_no_package_query_may_run_in_the_filter_of_a_statement_that_reads_a_result( $sql ) {
		$this->session->begin_statement( $sql );

		$this->assertFalse( $this->session->package_queries_allowed() );
	}

	public function test_package_queries_may_run_outside_a_filter_and_for_other_statements() {
		$this->assertTrue( $this->session->package_queries_allowed() );

		$this->session->begin_statement( "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'blogname'" );
		$this->assertTrue( $this->session->package_queries_allowed() );

		$this->session->begin_statement( 'SELECT FOUND_ROWS()' );
		$this->session->end_statement();
		$this->assertTrue( $this->session->package_queries_allowed() );
	}

	public function test_refused_modes_and_character_sets_give_their_reasons() {
		$this->assertSame( array( 'sql_mode', 'charset' ), Session::reasons_of( 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'gbk', 'utf8mb4' ) );
		$this->assertSame( array(), Session::reasons_of( 'STRICT_TRANS_TABLES', 'latin1', 'UTF8MB4' ) );
	}

	public function test_no_package_query_runs_while_the_count_of_a_select_sql_calc_found_rows_waits_to_be_read() {
		$this->session->begin_statement( 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1', false );
		$this->assertFalse( $this->session->package_queries_allowed(), 'Its text names FOUND_ROWS, which postpones too.' );
		$this->session->end_statement();
		// wpdb sent it: its last_query holds it at the next filter call.
		$this->database->last_query = 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1';

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true );
		$this->assertFalse( $this->session->package_queries_allowed(), 'A write does not replace the count.' );
		$this->session->end_statement();
		$this->database->last_query = "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1";

		$this->session->begin_statement( 'SHOW TABLES', false );
		$this->assertFalse( $this->session->package_queries_allowed(), 'SHOW does not replace the count.' );
		$this->session->end_statement();
		$this->database->last_query = 'SHOW TABLES';

		$this->session->begin_statement( 'SELECT FOUND_ROWS()', false );
		$this->assertFalse( $this->session->package_queries_allowed() );
		$this->session->end_statement();
		$this->database->last_query = 'SELECT FOUND_ROWS()';

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'b' WHERE ID = 1", true );
		$this->assertTrue( $this->session->package_queries_allowed(), 'Once a SELECT ran, the count is read or replaced.' );
		$this->session->end_statement();
		$this->assertTrue( $this->session->package_queries_allowed(), 'The closer is never held back.' );
	}

	public function data_time_zones() {
		return array(
			'offset'          => array( '+02:00', 'CEST', true ),
			'utc'             => array( 'UTC', 'CEST', true ),
			'system in utc'   => array( 'SYSTEM', 'UTC', true ),
			'named zone'      => array( 'Europe/Berlin', 'UTC', false ),
			'system with dst' => array( 'SYSTEM', 'CET', false ),
		);
	}

	/**
	 * @dataProvider data_time_zones
	 */
	public function test_only_a_time_zone_with_one_fixed_offset_prints_timestamps_as_exact_instants( $time_zone, $system_time_zone, $fixed ) {
		$this->assertSame( $fixed, Session::is_fixed_time_zone( $time_zone, $system_time_zone ) );
	}

	public function test_a_session_read_without_the_time_zone_does_not_count_as_utc() {
		unset( $this->database->session['time_zone'], $this->database->session['system_time_zone'] );

		$this->session->read();

		$this->assertFalse( $this->session->has_utc_time_zone() );
		$this->assertFalse( $this->session->read_values_for_rows()['time_zone_is_utc'] );
	}

	public function test_a_session_read_without_the_system_time_zone_does_not_count_system_as_utc() {
		$this->database->session['time_zone'] = 'SYSTEM';
		unset( $this->database->session['system_time_zone'] );

		$this->session->read();

		$this->assertFalse( $this->session->has_utc_time_zone() );
	}

	public function test_the_session_read_takes_max_allowed_packet_and_the_time_zone() {
		$this->database->session['max_allowed_packet'] = '16777216';
		$this->database->session['time_zone']          = 'Europe/Berlin';
		$this->database->session['system_time_zone']   = 'UTC';

		$this->session->read();

		$this->assertSame( 16777216, $this->session->max_allowed_packet() );
		$this->assertFalse( $this->session->has_utc_time_zone() );
	}

	public function data_selects_that_calculate_found_rows() {
		return array(
			'plain'                             => array( 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1' ),
			'leading block comment'             => array( '/* list */ SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1' ),
			'leading hash comment'              => array( "# list\nSELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1" ),
			'leading dash comment'              => array( "-- list\nselect SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1" ),
			'in parentheses'                    => array( '( (SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1))' ),
			'common table expression'           => array( 'WITH recent AS (SELECT * FROM wp_posts) SELECT SQL_CALC_FOUND_ROWS * FROM recent LIMIT 1' ),
			'recursive common table expression' => array( '/* list */ with recursive recent AS (SELECT * FROM wp_posts) SELECT SQL_CALC_FOUND_ROWS * FROM recent LIMIT 1' ),
			'executable comment'                => array( '/*!40000 SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1 */' ),
		);
	}

	/**
	 * @dataProvider data_selects_that_calculate_found_rows
	 */
	public function test_a_select_sql_calc_found_rows_of_wpdb_postpones_package_queries_however_it_is_written( $select ) {
		$this->session->begin_statement( $select, false );
		$this->session->end_statement();
		$this->database->last_query = $select;

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true, true );
		$this->assertFalse( $this->session->package_queries_allowed() );
	}

	public function test_a_select_sql_calc_found_rows_that_a_later_filter_appended_a_comment_to_postpones_package_queries() {
		$select = 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1';
		$this->session->begin_statement( $select, false );
		$this->session->end_statement();
		$this->database->last_query = $select . ' /* traced */';

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true, true );
		$this->assertFalse( $this->session->package_queries_allowed() );
	}

	public function test_a_select_sql_calc_found_rows_that_a_later_filter_put_a_comment_in_front_of_postpones_package_queries() {
		$select = 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1';
		$this->session->begin_statement( $select, false );
		$this->session->end_statement();
		$this->database->last_query = '/* traced */ ' . $select;

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true, true );
		$this->assertFalse( $this->session->package_queries_allowed() );
	}

	public function test_a_select_sql_calc_found_rows_after_wpdbs_own_check_reads_postpones_package_queries() {
		$select = "SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts WHERE post_title = 'caf\u{e9}' LIMIT 1";
		$this->session->begin_statement( $select, false );
		$this->session->end_statement();
		// wpdb checks the text first: it flushes, and its own read passes the filter.
		$this->database->last_query = '';
		$this->session->begin_statement( 'SHOW FULL COLUMNS FROM `wp_posts`', false );
		$this->session->end_statement();
		$this->database->last_query = $select;

		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true, true );
		$this->assertFalse( $this->session->package_queries_allowed() );
	}

	public function test_a_select_of_another_wpdb_object_neither_starts_nor_ends_the_postpone() {
		$this->session->begin_statement( 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1', false );
		$this->session->end_statement();
		// Another object sent it: $wpdb's last_query is still the statement before.
		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1", true, true );
		$this->assertTrue( $this->session->package_queries_allowed(), 'Another object\'s SELECT does not start it.' );
		$this->session->end_statement();
		$this->database->last_query = "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1";

		$this->session->begin_statement( 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1', false );
		$this->session->end_statement();
		$this->database->last_query = 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_posts LIMIT 1';
		$this->session->begin_statement( 'SELECT 2', false );
		$this->session->end_statement();
		// The SELECT 2 came from another object: last_query still holds the SELECT SQL_CALC_FOUND_ROWS.
		$this->session->begin_statement( "UPDATE wp_posts SET post_title = 'b' WHERE ID = 1", true, true );
		$this->assertFalse( $this->session->package_queries_allowed(), 'Another object\'s SELECT does not end it.' );
	}

	public function data_utc_time_zones() {
		return array(
			'+00:00'             => array( '+00:00', 'CEST', true ),
			'UTC'                => array( 'UTC', 'CEST', true ),
			'system in UTC'      => array( 'SYSTEM', 'UTC', true ),
			'another offset'     => array( '+02:00', 'UTC', false ),
			'-00:00'             => array( '-00:00', 'UTC', false ),
			'GMT'                => array( 'GMT', 'UTC', false ),
			'system in GMT'      => array( 'SYSTEM', 'GMT', false ),
			'named zone'         => array( 'Europe/London', 'UTC', false ),
			'offset with spaces' => array( ' +00:00', 'UTC', false ),
		);
	}

	/**
	 * @dataProvider data_utc_time_zones
	 */
	public function test_only_a_session_in_utc_records_timestamps( $time_zone, $system_time_zone, $is_utc ) {
		$this->assertSame( $is_utc, Session::is_utc_time_zone( $time_zone, $system_time_zone ) );
	}
}
