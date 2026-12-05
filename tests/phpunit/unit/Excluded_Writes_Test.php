<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Excluded_Writes;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The exclusion rules on the class itself. The full set of shapes and near
 * misses runs through Recorder::statement_exclusion() in Recorder_Test and
 * the adversarial tests.
 */
final class Excluded_Writes_Test extends TestCase {

	private static function exclusion_of( $sql ) {
		return Excluded_Writes::of_statement( Statement::parse( $sql ), 'wp_options', array( 'wp_undo_entries', 'wp_undo_rows' ), 0 );
	}

	public function test_the_three_kinds_of_exclusion() {
		$this->assertSame( 'journal table', self::exclusion_of( 'DELETE FROM wp_undo_rows WHERE entry_id = 1' ) );
		$this->assertSame( 'transient', self::exclusion_of( "DELETE FROM `wp_options` WHERE `option_name` = '_transient_a'" ) );
		$this->assertSame( 'option undo_command_enabled', self::exclusion_of( "DELETE FROM `wp_options` WHERE `option_name` = 'undo_command_enabled'" ) );
	}

	public function test_an_upsert_that_keeps_option_name_from_values_is_excluded_and_one_that_renames_is_not() {
		$this->assertSame( 'transient', self::exclusion_of( "INSERT INTO wp_options (option_name, option_value) VALUES ('_transient_a', 'x') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value)" ) );
		$this->assertSame( '', self::exclusion_of( "INSERT INTO wp_options (option_name, option_value) VALUES ('_transient_a', 'x') ON DUPLICATE KEY UPDATE option_name = VALUES(option_value)" ) );
	}

	public function test_reads_and_schema_changes_are_never_excluded() {
		$this->assertSame( '', self::exclusion_of( "SELECT * FROM wp_options WHERE option_name = '_transient_a'" ) );
		$this->assertSame( '', self::exclusion_of( 'TRUNCATE TABLE wp_undo_rows' ) );
	}
}
