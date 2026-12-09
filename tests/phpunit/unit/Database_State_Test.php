<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Database_State;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

final class Database_State_Test extends TestCase {

	public function test_results_of_the_commands_last_query_are_put_back_also_when_they_are_null() {
		$database                = new Fake_Database();
		$database->last_error    = 'Duplicate entry';
		$database->last_query    = null;
		$database->insert_id     = 7;
		$database->rows_affected = 2;
		$database->num_rows      = null;
		$state                   = Database_State::save( $database );

		$database->last_error    = '';
		$database->last_query    = 'SELECT 1 /* undo-command */';
		$database->insert_id     = 99;
		$database->rows_affected = 0;
		$database->num_rows      = 1;
		Database_State::restore( $database, $state );

		$this->assertSame( 'Duplicate entry', $database->last_error );
		$this->assertNull( $database->last_query );
		$this->assertSame( 7, $database->insert_id );
		$this->assertSame( 2, $database->rows_affected );
		$this->assertNull( $database->num_rows );
	}

	public function test_wpdbs_check_reads_are_the_exact_texts_wpdb_builds_for_the_statement() {
		$database = new Check_Reads_Database_Stub();
		$query    = "UPDATE wp_posts SET post_title = 'caf\u{e9}' WHERE ID = 1";

		$reads = Database_State::text_check_reads( $database, $query );

		$this->assertSame( array( 'SHOW FULL COLUMNS FROM `wp_posts`' ), $reads['exact'] );
		$this->assertSame( array( "SELECT CONVERT( CONVERT( 'UPDATE wp_posts SET post_title = \\'caf\u{e9}\\' WHERE ID = 1' USING " ), $reads['prefixes'] );
	}

	public function test_no_column_read_is_expected_once_wpdb_has_cached_the_tables_character_set() {
		$database = new Check_Reads_Database_Stub();
		$database->cache_charset( 'wp_posts' );

		$this->assertSame( array(), Database_State::text_check_reads( $database, "UPDATE wp_posts SET post_title = 'caf\u{e9}'" )['exact'] );
	}

	public function test_a_protected_check_current_query_is_put_back() {
		$database = new Protected_Check_Database_Stub();
		$database->turn_check_off();
		$state = Database_State::save( $database );

		$database->query_that_turns_the_check_on();
		Database_State::restore( $database, $state );

		$this->assertFalse( $database->check_is_on() );
	}

	public function test_wpdb_checks_a_statement_that_is_not_ascii_before_it_sends_it() {
		$database = new Protected_Check_Database_Stub();

		$this->assertTrue( Database_State::checks_text_before_sending( $database, "UPDATE wp_posts SET post_title = 'caf\u{e9}'" ) );
		$this->assertFalse( Database_State::checks_text_before_sending( $database, "UPDATE wp_posts SET post_title = 'cafe'" ) );
	}

	public function test_wpdb_sends_a_statement_at_once_when_insert_update_or_delete_turned_the_check_off() {
		$database = new Protected_Check_Database_Stub();
		$database->turn_check_off();

		$this->assertFalse( Database_State::checks_text_before_sending( $database, "UPDATE wp_posts SET post_title = 'caf\u{e9}'" ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- A stand-in used only here.
final class Protected_Check_Database_Stub {

	public $last_error = '';

	protected $check_current_query = true;

	public function turn_check_off() {
		$this->check_current_query = false;
	}

	public function query_that_turns_the_check_on() {
		$this->check_current_query = true;
	}

	public function check_is_on() {
		return $this->check_current_query;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- A stand-in used only here.
final class Check_Reads_Database_Stub {

	protected $table_charset = array();

	public function cache_charset( $table ) {
		$this->table_charset[ $table ] = 'utf8mb4';
	}

	public function prepare( $template, $value ) {
		return str_replace( '%s', "'" . addslashes( $value ) . "'", $template );
	}

	protected function get_table_from_query( $query ) {
		return 1 === preg_match( '/^UPDATE\s+(\w+)/i', $query, $match ) ? $match[1] : false;
	}
}
