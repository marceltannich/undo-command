<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Each test loads undo-command.php in a fresh PHP process without Composer, so
 * nothing the test runner already loaded can hide a missing guard or a
 * dependency that the bootstrap pulls in. Where WP-CLI is needed, a stand-in
 * WP_CLI class records every call, which is the situation of
 * `wp --require=<clone>/undo-command.php`.
 */
final class Bootstrap_Test extends TestCase {

	const STAND_IN_WP_CLI = '
		namespace WP_CLI\Dispatcher { class CommandNamespace {} }
		namespace {
			class WP_CLI {
				public static $calls = array();
				public static function add_command( $name, $callable ) { self::$calls[] = array( "add_command", $name, $callable ); return true; }
				public static function debug( $message, $group = false ) { self::$calls[] = array( "debug", $message, $group ); }
				public static function add_hook( $when, $callback ) { self::$calls[] = array( "add_hook", $when, $callback ); }
				public static function __callStatic( $name, $args ) { self::$calls[] = array( $name ); }
			}
			function add_action( $hook ) { WP_CLI::$calls[] = array( "add_action", $hook ); }
			function add_filter( $hook ) { WP_CLI::$calls[] = array( "add_filter", $hook ); }
		}
	';

	private function bootstrap_file() {
		return dirname( __DIR__, 3 ) . '/undo-command.php';
	}

	/**
	 * Runs PHP code in a new process. The code receives $arguments as $argv[1]
	 * and up, and must echo JSON.
	 */
	private function run_php( $code, array $arguments ) {
		$command = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The probe needs a PHP process without the test runner's autoloader.
		exec( $command . ' 2>&1', $output_lines, $exit_code );
		$output = implode( "\n", $output_lines );

		$this->assertSame( 0, $exit_code, "The probe process failed:\n" . $output );
		$result = json_decode( $output, true );
		$this->assertIsArray( $result, "Unexpected probe output:\n" . $output );

		return $result;
	}

	/**
	 * Runs $body with WP_CLI defined and the stand-in class loaded. $body may
	 * set $result. Returns the recorded calls, the files included by $body,
	 * anything $body printed and $result.
	 */
	private function run_under_stand_in_wp_cli( $body, array $arguments ) {
		$code = self::STAND_IN_WP_CLI
			. 'namespace {'
			. '  define( "WP_CLI", true );'
			. '  $result = null;'
			. '  $files_before = get_included_files();'
			. '  ob_start();'
			. $body
			. '  $printed = ob_get_clean();'
			. '  echo json_encode( array('
			. '    "calls" => WP_CLI::$calls,'
			. '    "new_files" => array_values( array_diff( get_included_files(), $files_before ) ),'
			. '    "printed" => $printed,'
			. '    "result" => $result,'
			. '  ) );'
			. '}';

		return $this->run_php( $code, $arguments );
	}

	public function data_processes_that_are_not_wp_cli() {
		return array(
			'WP_CLI not defined'  => array( '' ),
			'WP_CLI set to false' => array( 'define( "WP_CLI", false );' ),
		);
	}

	/**
	 * @dataProvider data_processes_that_are_not_wp_cli
	 */
	public function test_outside_wp_cli_returns_early_and_defines_nothing( $wp_cli_setup ) {
		$code = $wp_cli_setup
			. '$classes_before = get_declared_classes();'
			. '$functions_before = get_defined_functions()["user"];'
			. '$constants_before = array_keys( get_defined_constants() );'
			. '$files_before = get_included_files();'
			. 'require $argv[1];'
			. 'echo json_encode( array('
			. '  "new_classes" => array_values( array_diff( get_declared_classes(), $classes_before ) ),'
			. '  "new_functions" => array_values( array_diff( get_defined_functions()["user"], $functions_before ) ),'
			. '  "new_constants" => array_values( array_diff( array_keys( get_defined_constants() ), $constants_before ) ),'
			. '  "new_files" => array_values( array_diff( get_included_files(), $files_before ) ),'
			. ') );';

		$result = $this->run_php( $code, array( $this->bootstrap_file() ) );

		$this->assertSame( array(), $result['new_classes'] );
		$this->assertSame( array(), $result['new_functions'] );
		$this->assertSame( array(), $result['new_constants'] );
		$this->assertSame( array( $this->bootstrap_file() ), $result['new_files'] );
	}

	const EXPECTED_REGISTRATION = array(
		array( 'add_command', 'undo', 'Tannich\\Undo_Command\\Undo_Command' ),
		array( 'add_hook', 'after_wp_load', array( 'Tannich\\Undo_Command\\Recorder', 'start' ) ),
	);

	public function test_registers_the_undo_command_and_the_recorder_start_once_when_loaded_twice() {
		$result = $this->run_under_stand_in_wp_cli( 'require $argv[1]; require $argv[1];', array( $this->bootstrap_file() ) );

		$this->assertSame(
			self::EXPECTED_REGISTRATION,
			$result['calls'],
			'The bootstrap must register the undo command and the start of recording once, and no other command, hook, filter or message.'
		);
		$this->assertSame( '', $result['printed'] );
	}

	public function test_the_shutdown_closer_registered_at_load_returns_at_once_when_recording_never_started() {
		// The process ends after the probe printed its JSON; the closer runs
		// then and must neither print nor change the exit code.
		$result = $this->run_under_stand_in_wp_cli( 'require $argv[1];', array( $this->bootstrap_file() ) );

		$this->assertSame( self::EXPECTED_REGISTRATION, $result['calls'] );
	}

	public function test_loads_only_its_own_files_and_resolves_only_its_own_classes() {
		$body = 'require $argv[1];'
			. '$result = array('
			. '  class_exists( "Tannich\\\\Undo_Command\\\\Undo_Command" ),'
			. '  class_exists( "Tannich\\\\Undo_CommandX\\\\Undo_Command" ),'
			. '  class_exists( "Tannich\\\\Undo_Command\\\\Missing_Class" ),'
			. ');';

		$result = $this->run_under_stand_in_wp_cli( $body, array( $this->bootstrap_file() ) );

		$this->assertSame( array( true, false, false ), $result['result'] );
		$this->assertSame(
			array( $this->bootstrap_file(), dirname( __DIR__, 3 ) . '/src/Recorder.php', dirname( __DIR__, 3 ) . '/src/Undo_Command.php' ),
			$result['new_files'],
			'The bootstrap must not load the development dependencies (other WP-CLI commands, PHPUnit) into the WP-CLI process.'
		);
	}

	public function test_second_copy_from_another_path_is_ignored_and_named_in_debug_output() {
		$first_copy = $this->bootstrap_file();

		$other_directory = sys_get_temp_dir() . '/undo-command-second-copy-' . getmypid();
		mkdir( $other_directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Unit tests run without WordPress.
		$second_copy = $other_directory . '/undo-command.php';
		copy( $first_copy, $second_copy );

		try {
			$result = $this->run_under_stand_in_wp_cli( 'require $argv[1]; require $argv[2];', array( $first_copy, $second_copy ) );
		} finally {
			unlink( $second_copy ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unit tests run without WordPress.
			rmdir( $other_directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Unit tests run without WordPress.
		}

		$calls = $result['calls'];
		$this->assertCount( 3, $calls, 'The second copy must register nothing.' );
		$this->assertSame( self::EXPECTED_REGISTRATION, array_slice( $calls, 0, 2 ) );
		$this->assertSame( 'debug', $calls[2][0] );
		$this->assertSame( 'undo', $calls[2][2] );
		$this->assertStringContainsString( $second_copy, $calls[2][1] );
		$this->assertStringContainsString( $first_copy, $calls[2][1] );
	}

	public function test_load_before_wp_cli_exists_does_not_block_the_later_registration() {
		// Composer's autoload.files can run the file before WP_CLI exists, for
		// example in a test process. That early return must not set the guard.
		// The stand-in declares bracketed namespaces, so the early load has to
		// sit inside the global one that follows.
		$code = self::STAND_IN_WP_CLI
			. 'namespace {'
			. '  (function () { require $GLOBALS["argv"][1]; })();'
			. '  define( "WP_CLI", true );'
			. '  require $argv[1];'
			. '  echo json_encode( WP_CLI::$calls );'
			. '}';

		$calls = $this->run_php( $code, array( $this->bootstrap_file() ) );

		$this->assertSame( self::EXPECTED_REGISTRATION, $calls );
	}
}
