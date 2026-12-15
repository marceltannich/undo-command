<?php

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- runs a local script with stand-ins in a temporary directory.

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Runs tests/bin/run-behat with stand-ins for `wp`, `mysql` and wp-cli-tests'
 * runner, so that the tags it passes and the connection it asks can be
 * compared with the settings wp-cli-tests itself uses.
 */
final class Behat_Runner_Test extends TestCase {

	private $directory;

	public function set_up() {
		parent::set_up();
		$this->directory = sys_get_temp_dir() . '/undo-behat-runner-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->directory . '/bin', 0700, true );
		mkdir( $this->directory . '/vendor/bin', 0700, true );
		$this->stand_in( 'vendor/bin/run-behat-tests', 'printf "%s\n" "$@" > "' . $this->directory . '/runner-arguments"' );
	}

	public function tear_down() {
		foreach ( array( 'bin/wp', 'bin/mysql', 'vendor/bin/run-behat-tests', 'runner-arguments', 'mysql-arguments', 'mysql-password' ) as $file ) {
			if ( file_exists( $this->directory . '/' . $file ) ) {
				unlink( $this->directory . '/' . $file );
			}
		}
		foreach ( array( 'vendor/bin', 'vendor', 'bin', '' ) as $subdirectory ) {
			rmdir( $this->directory . '/' . $subdirectory );
		}
		parent::tear_down();
	}

	private function stand_in( $path, $body ) {
		file_put_contents( $this->directory . '/' . $path, "#!/bin/bash\n" . $body . "\n" );
		chmod( $this->directory . '/' . $path, 0700 );
	}

	private function stand_ins( $wp_cli_version, $server_version ) {
		$this->stand_in( 'bin/wp', 'echo "WP-CLI ' . $wp_cli_version . '"' );
		$this->stand_in(
			'bin/mysql',
			'printf "%s\n" "$@" > "' . $this->directory . '/mysql-arguments"; printf "%s" "${MYSQL_PWD-unset}" > "' . $this->directory . '/mysql-password"; echo "' . $server_version . '"'
		);
	}

	/**
	 * Runs the script and returns its exit code.
	 */
	private function run_script( array $environment ) {
		$environment = array_merge(
			array(
				'PATH'           => $this->directory . '/bin:/usr/bin:/bin',
				'HOME'           => $this->directory,
				'WP_CLI_BIN_DIR' => $this->directory . '/bin',
			),
			$environment
		);
		// proc_open() leaves out variables whose value is empty; env sets them.
		$command = array( '/usr/bin/env' );
		foreach ( $environment as $name => $value ) {
			$command[] = $name . '=' . $value;
		}
		array_push( $command, 'bash', dirname( __DIR__, 2 ) . '/bin/run-behat' );
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$this->directory,
			$environment
		);
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return proc_close( $process );
	}

	private function lines_of( $file ) {
		$path = $this->directory . '/' . $file;
		return file_exists( $path ) ? explode( "\n", trim( (string) file_get_contents( $path ) ) ) : array();
	}

	public function test_a_host_with_a_port_asks_that_port_on_that_host() {
		$this->stand_ins( '3.0.1', '10.6.20-MariaDB' );

		$this->assertSame( 0, $this->run_script( array( 'WP_CLI_TEST_DBHOST' => '127.0.0.1:33106' ) ) );

		$arguments = $this->lines_of( 'mysql-arguments' );
		$this->assertContains( '--host=127.0.0.1', $arguments );
		$this->assertContains( '--port=33106', $arguments );
	}

	public function test_mariadb_keeps_the_mariadb_scenarios_and_wp_cli_3_keeps_its_scenarios_and_leaves_out_those_of_wp_cli_2() {
		$this->stand_ins( '3.0.1', '10.6.20-MariaDB-ubu2004' );

		$this->assertSame( 0, $this->run_script( array( 'WP_CLI_TEST_DBHOST' => '127.0.0.1:33106' ) ) );

		$this->assertSame( array( '--tags=~@less-than-wp-cli-3' ), $this->lines_of( 'runner-arguments' ) );
	}

	public function test_mysql_and_wp_cli_2_leave_out_both_kinds_of_scenarios() {
		$this->stand_ins( '2.12.0', '8.0.37' );

		$this->assertSame( 0, $this->run_script( array( 'WP_CLI_TEST_DBHOST' => '127.0.0.1:33080' ) ) );

		$this->assertSame( array( '--tags=~@require-wp-cli-3', '--tags=~@require-mariadb' ), $this->lines_of( 'runner-arguments' ) );
	}

	public function test_an_empty_database_password_is_sent_empty_as_wp_cli_tests_sends_it() {
		$this->stand_ins( '3.0.1', '10.6.20-MariaDB' );

		$this->run_script(
			array(
				'WP_CLI_TEST_DBHOST' => '127.0.0.1:33106',
				'WP_CLI_TEST_DBUSER' => 'root',
				'WP_CLI_TEST_DBPASS' => '',
			)
		);

		$this->assertSame( '', (string) file_get_contents( $this->directory . '/mysql-password' ), 'wp-cli-tests connects with an empty password when WP_CLI_TEST_DBPASS is set and empty; the server check asked with another one.' );
	}

	public function test_the_server_check_ignores_option_files_as_wp_cli_tests_does() {
		$this->stand_ins( '3.0.1', '10.6.20-MariaDB' );

		$this->run_script( array( 'WP_CLI_TEST_DBHOST' => '127.0.0.1:33106' ) );

		$this->assertSame( '--no-defaults', $this->lines_of( 'mysql-arguments' )[0], 'A [client] section in ~/.my.cnf can change the user, password or host of the server check, but not of the suite, which runs mysql --no-defaults.' );
	}
}
