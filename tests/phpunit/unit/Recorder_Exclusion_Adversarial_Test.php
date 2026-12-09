<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Excluded_Writes;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exclusion shapes that look like wpdb's transient writes but can create or
 * change a row that is not excluded. A wrong exclusion is a silent gap.
 */
final class Recorder_Exclusion_Adversarial_Test extends TestCase {

	private static function exclusion_of( $sql ) {
		return Excluded_Writes::of_statement( Statement::parse( $sql ), 'wp_options', array( 'wp_undo_entries', 'wp_undo_rows' ), 0 );
	}

	public function data_upserts_that_rename_the_existing_row() {
		return array(
			'ODKU sets option_name to a literal'         => array( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_a', 'x', 'off') ON DUPLICATE KEY UPDATE option_name = 'blogname'" ),
			'ODKU sets option_name to an expression'     => array( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_a', 'x', 'off') ON DUPLICATE KEY UPDATE option_name = CONCAT('my_', 'option')" ),
			'ODKU sets the package option to a new name' => array( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('undo_command_enabled', '1', 'off') ON DUPLICATE KEY UPDATE `option_name` = 'undo_command_enabled_old'" ),
		);
	}

	/**
	 * @dataProvider data_upserts_that_rename_the_existing_row
	 */
	public function test_an_upsert_that_renames_the_existing_row_is_not_excluded( $sql ) {
		$this->assertSame( '', self::exclusion_of( $sql ) );
	}

	public function test_the_add_option_upsert_that_keeps_the_name_is_still_excluded() {
		$this->assertSame(
			'transient',
			self::exclusion_of( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_a', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)" )
		);
	}

	public function data_updates_that_rename_through_a_qualified_column() {
		return array(
			'SET qualified option_name' => array( "UPDATE wp_options SET wp_options.option_name = 'blogname' WHERE option_name = '_transient_a'" ),
			'SET qualified option_id'   => array( "UPDATE wp_options SET `wp_options`.`option_id` = 1 WHERE option_name = '_transient_a'" ),
		);
	}

	/**
	 * @dataProvider data_updates_that_rename_through_a_qualified_column
	 */
	public function test_an_update_that_renames_through_a_qualified_column_is_not_excluded( $sql ) {
		$this->assertSame( '', self::exclusion_of( $sql ) );
	}
}
