<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Excluded_Writes;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The exclusion rules, with the shapes that look like an excluded write but
 * can create or change a row that is not excluded. A wrong exclusion is a
 * silent gap. Recorder_Test runs more near misses through the recorder.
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

	public function data_upserts_that_rename_an_excluded_row() {
		return array(
			'literal name'            => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = 'undo_test_not_a_transient'" ),
			'name from literals'      => array( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_a', 'x', 'off') ON DUPLICATE KEY UPDATE option_name = CONCAT('my_', 'option')" ),
			'name built from the row' => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = CONCAT('undo_test_', `option_name`)" ),
			'enabled option moved'    => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('undo_command_enabled', '1', 'off') ON DUPLICATE KEY UPDATE `option_name` = 'undo_test_moved'" ),
		);
	}

	/**
	 * When the excluded row exists, `ON DUPLICATE KEY UPDATE option_name = ...`
	 * renames it to an option that is not excluded.
	 *
	 * @dataProvider data_upserts_that_rename_an_excluded_row
	 */
	public function test_an_upsert_whose_update_part_renames_the_row_is_not_excluded( $sql ) {
		$statement = Statement::parse( $sql );
		$this->assertSame( Statement::UPSERT, $statement->get_class(), 'Precondition: the classifier sees an upsert.' );

		$this->assertSame( '', self::exclusion_of( $sql ) );
	}

	public function test_the_add_option_upsert_of_a_transient_is_still_excluded() {
		$this->assertSame(
			'transient',
			self::exclusion_of( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)" )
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

	public function data_where_shapes_that_must_not_be_excluded() {
		return array(
			'parenthesised or'              => array( "DELETE FROM wp_options WHERE (option_name = '_transient_undo_test') OR (option_name = 'siteurl')" ),
			'and zero or one'               => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_undo_test' AND 0 OR 1" ),
			'dash comment then or'          => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_undo_test'\n-- \n OR 1" ),
			'hash comment then or'          => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_undo_test' #\n OR 1 = 1" ),
			'executable comment'            => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_undo_test' /*! OR 1 = 1 */" ),
			'charset introducer'            => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = _latin1'_transient_undo_test'" ),
			'collate'                       => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_undo_test' COLLATE utf8mb4_bin" ),
			'adjacent literals'             => array( "UPDATE wp_options SET option_value = 'x' WHERE option_name = '_transient_' 'undo_test'" ),
			'qualified set of option_name'  => array( "UPDATE wp_options SET wp_options.option_name = 'undo_test' WHERE option_name = '_transient_undo_test'" ),
			'option_name set in other case' => array( "UPDATE wp_options SET `OPTION_NAME` = 'undo_test' WHERE option_name = '_transient_undo_test'" ),
			'upper-case table, case kept'   => array( "UPDATE WP_OPTIONS SET option_value = 'x' WHERE option_name = '_transient_undo_test'" ),
		);
	}

	/**
	 * @dataProvider data_where_shapes_that_must_not_be_excluded
	 */
	public function test_where_shapes_that_could_touch_another_row_are_not_excluded( $sql ) {
		$this->assertSame( '', self::exclusion_of( $sql ) );
	}

	public function data_writes_with_a_non_ascii_column_name() {
		// MySQL 8.0 accepts option_\u{130}d as option_id and the Kelvin sign \u{212A} as k.
		return array(
			'upsert with option_id spelt with dotted capital I' => array( "INSERT INTO wp_options (option_\u{130}d, option_name, option_value) VALUES (1,'_transient_a','v') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)" ),
			'update that renames through option_name spelt with dotted capital I' => array( "UPDATE wp_options SET opt\u{130}on_name='my_option' WHERE option_name='_transient_a'" ),
			'upsert that assigns a column spelt with the Kelvin sign' => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('_transient_a','v') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value), \u{212A}=1" ),
			'insert whose column list has a column spelt with the Kelvin sign' => array( "INSERT INTO wp_options (option_name, option_value, \u{212A}) VALUES ('_transient_a','v',1)" ),
			'update with the column in backticks' => array( "UPDATE wp_options SET `opt\u{130}on_name`='my_option' WHERE option_name='_transient_a'" ),
		);
	}

	/**
	 * Column names are compared byte for byte, but the server folds some
	 * non-ASCII letters to ASCII ones, so such a name may be option_id or
	 * option_name.
	 *
	 * @dataProvider data_writes_with_a_non_ascii_column_name
	 */
	public function test_a_write_with_a_non_ascii_column_name_is_not_excluded( $sql ) {
		$this->assertContains( Statement::parse( $sql )->get_class(), array( Statement::UPDATE, Statement::INSERT, Statement::UPSERT ), 'Precondition: the classifier sees a row write.' );

		$this->assertSame( '', self::exclusion_of( $sql ) );
	}

	public function test_a_non_ascii_spelling_of_option_name_in_the_where_is_not_excluded() {
		$this->assertSame( '', self::exclusion_of( "DELETE FROM wp_options WHERE opt\u{130}on_name = '_transient_a'" ) );
		$this->assertSame( '', self::exclusion_of( "DELETE FROM wp_options WHERE `opt\u{130}on_name` = '_transient_a'" ) );
	}
}
