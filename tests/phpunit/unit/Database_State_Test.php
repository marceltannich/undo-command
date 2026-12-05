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

	public function test_a_protected_check_current_query_is_put_back() {
		$database = new Protected_Check_Database_Stub();
		$database->turn_check_off();
		$state = Database_State::save( $database );

		$database->query_that_turns_the_check_on();
		Database_State::restore( $database, $state );

		$this->assertFalse( $database->check_is_on() );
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
