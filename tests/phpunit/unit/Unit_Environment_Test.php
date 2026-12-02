<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * phpunit.xml.dist bootstraps the unit suite with vendor/autoload.php only, so
 * unit tests run without WP_CLI defined. A runner that swaps in its own
 * bootstrap (wp-cli-tests' run-php-unit-tests defines WP_CLI) would make the
 * suite behave differently under `composer phpunit` than under
 * vendor/bin/phpunit, and a test of code that checks WP_CLI would pass in one
 * and fail in the other. This test fails if that happens.
 */
final class Unit_Environment_Test extends TestCase {

	public function test_unit_suite_runs_without_wp_cli_defined_whichever_runner_starts_it() {
		$this->assertFalse(
			defined( 'WP_CLI' ),
			'The unit suite runs with WP_CLI defined: its bootstrap is not the one in phpunit.xml.dist.'
		);
	}
}
