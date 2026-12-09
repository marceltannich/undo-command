<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * What a package run leaves in wpdb's global error log: the errors of its
 * own queries are taken out, every other error stays.
 */
final class Package_Queries_Test extends TestCase {

	private $errors_before;

	public function set_up() {
		parent::set_up();
		$this->errors_before = isset( $GLOBALS['EZSQL_ERROR'] ) ? $GLOBALS['EZSQL_ERROR'] : null;
	}

	public function tear_down() {
		$GLOBALS['EZSQL_ERROR'] = $this->errors_before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back what the test changed.
		parent::tear_down();
	}

	public function test_only_errors_of_package_queries_are_taken_out_of_the_global_error_log() {
		$database               = new Fake_Database();
		$queries                = new Package_Queries( $database, new Journal( $database ) );
		$earlier                = array(
			'query'     => "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'missing'",
			'error_str' => 'an error of the command before the run',
		);
		$foreign                = array(
			'query'     => 'INSERT INTO wp_log (message) VALUES (1)',
			'error_str' => 'an error of a statement another filter sent during the run',
		);
		$GLOBALS['EZSQL_ERROR'] = array( $earlier ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The log wpdb writes to.

		$queries->run(
			function () use ( $queries, $foreign ) {
				$GLOBALS['EZSQL_ERROR'][] = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wpdb::print_error() writes it.
					'query'     => $queries->text( 'SELECT `ID` FROM `wp_posts` WHERE (secret = 1)' . Journal::QUERY_MARKER ),
					'error_str' => 'an error of a package query',
				);
				$GLOBALS['EZSQL_ERROR'][] = $foreign; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wpdb::print_error() writes it.
			}
		);

		$this->assertSame( array( $earlier, $foreign ), $GLOBALS['EZSQL_ERROR'] );
	}

	public function test_only_the_package_queries_leave_the_query_log_and_the_query_count() {
		$database              = new Fake_Database();
		$queries               = new Package_Queries( $database, new Journal( $database ) );
		$earlier               = array( "UPDATE wp_options SET option_value = 'x'", 0.001, 'command' );
		$foreign               = array( 'INSERT INTO wp_log (message) VALUES (1)', 0.001, 'a filter during the run' );
		$database->queries     = array( $earlier );
		$database->num_queries = 1;

		$queries->run(
			function () use ( $database, $queries, $foreign ) {
				$database->queries[]    = array( $queries->text( 'SELECT `ID` FROM `wp_posts` WHERE (secret = 1)' . Journal::QUERY_MARKER ), 0.001, 'package' );
				$database->queries[]    = $foreign;
				$database->num_queries += 2;
			}
		);

		$this->assertSame( array( $earlier, $foreign ), $database->queries );
		$this->assertSame( 2, $database->num_queries, 'The command\'s query and the one another filter sent are counted, the package query is not.' );
	}
}
