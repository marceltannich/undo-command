<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Excluded_Writes;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * Attacks on the recorder's decisions without a database: exclusions that
 * hide a write to a row that is not excluded, and error texts that name the
 * wrong failure.
 */
final class Recorder_Adversarial_Test extends TestCase {

	const JOURNAL_TABLES = array( 'wp_undo_entries', 'wp_undo_rows' );

	public function data_upserts_that_rename_an_excluded_row() {
		return array(
			'literal name'          => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = 'undo_test_not_a_transient'" ),
			'name built from a row' => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = CONCAT('undo_test_', `option_name`)" ),
			'enabled option moved'  => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('undo_command_enabled', '1', 'off') ON DUPLICATE KEY UPDATE `option_name` = 'undo_test_moved'" ),
		);
	}

	/**
	 * When the excluded row exists, `ON DUPLICATE KEY UPDATE option_name = ...`
	 * renames it to an option that is not excluded: a write to a row that is
	 * not a transient, hidden by the exclusion. The design rule for updates
	 * already refuses `SET option_name`; the upsert branch does not.
	 *
	 * @dataProvider data_upserts_that_rename_an_excluded_row
	 */
	public function test_an_upsert_whose_update_part_renames_the_row_is_not_excluded( $sql ) {
		$statement = Statement::parse( $sql );
		$this->assertSame( Statement::UPSERT, $statement->get_class(), 'Precondition: the classifier sees an upsert.' );

		$this->assertSame( '', Excluded_Writes::of_statement( $statement, 'wp_options', self::JOURNAL_TABLES, 0 ) );
	}

	public function test_the_add_option_upsert_of_a_transient_is_still_excluded() {
		$statement = Statement::parse( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_undo_test', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)" );

		$this->assertSame( 'transient', Excluded_Writes::of_statement( $statement, 'wp_options', self::JOURNAL_TABLES, 0 ) );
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
		$this->assertSame( '', Excluded_Writes::of_statement( Statement::parse( $sql ), 'wp_options', self::JOURNAL_TABLES, 0 ) );
	}

	/**
	 * The session check runs inside the package's own query wrapper, which
	 * puts wpdb's `last_error` back to the command's value. The warning must
	 * name the session query's own error, not the command's previous one,
	 * which can hold values.
	 */
	public function test_a_failed_session_check_names_its_own_error_and_not_the_commands_previous_error() {
		$database = new Fake_Database();
		$output   = array();
		$recorder = new Recorder(
			$database,
			new Journal( $database ),
			static function ( $kind, $message ) use ( &$output ) {
				$output[] = array( $kind, $message );
			}
		);
		$recorder->begin( 'user create alice' );
		$database->query_filter = array( $recorder, 'filter_query' );
		$database->failure      = static function ( $query ) {
			if ( 0 === strpos( $query, 'SELECT ID FROM wp_users' ) ) {
				return "Unknown column 'alice-private@example.com' in 'where clause'";
			}
			if ( false !== strpos( $query, '@@SESSION.sql_mode' ) ) {
				return 'Lost connection to MySQL server during query';
			}
			return null;
		};

		// A read that fails, with a value in its error (a double-quoted value under ANSI_QUOTES, for example).
		$database->query( 'SELECT ID FROM wp_users WHERE user_email = "alice-private@example.com"' );
		$database->query( "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'blogname'" );
		$recorder->close();

		$warnings = '';
		foreach ( $output as $line ) {
			if ( 'warning' === $line[0] ) {
				$warnings .= $line[1] . "\n";
			}
		}
		$this->assertStringContainsString( 'Lost connection', $warnings );
		$this->assertStringNotContainsString( 'alice-private@example.com', $warnings );
	}
}
