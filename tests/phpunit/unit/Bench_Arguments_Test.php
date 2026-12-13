<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The benchmark names the WP-CLI command that failed without the values of password-like arguments.
 */
final class Bench_Arguments_Test extends TestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/bench/arguments.php';
	}

	public function test_password_like_values_are_masked_and_other_arguments_stay() {
		$shown = undo_command_bench_shown_arguments( array( 'config', 'create', '--dbname=undo_command_bench', '--dbuser=root', '--dbpass=s3cret', '--dbhost=127.0.0.1:33080', '--skip-check' ) );

		$this->assertSame( 'config create --dbname=undo_command_bench --dbuser=root --dbpass=*** --dbhost=127.0.0.1:33080 --skip-check', $shown );
	}

	public function test_every_argument_whose_name_reads_like_a_secret_is_masked() {
		$shown = undo_command_bench_shown_arguments( array( '--admin_password=a', '--user_pass=b', '--api-key=c', '--auth_token=d', '--client-secret=e', '--title=Benchmark' ) );

		$this->assertSame( '--admin_password=*** --user_pass=*** --api-key=*** --auth_token=*** --client-secret=*** --title=Benchmark', $shown );
		$this->assertStringNotContainsString( 's3cret', undo_command_bench_shown_arguments( array( '--DBPASS=s3cret' ) ) );
	}
}
