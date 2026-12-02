<?php
/**
 * Bootstrap for the integration suite: WordPress test library from
 * wp-phpunit/wp-phpunit, WordPress core from Composer, no svn.
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test bootstrap, runs before WordPress.

require_once dirname( __DIR__, 3 ) . '/vendor/autoload.php';

$undo_command_tests_config = __DIR__ . '/wp-tests-config.php';

// wp-phpunit's own wp-tests-config.php loads the file named here. putenv() also
// reaches the PHP process the test library starts to install WordPress.
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . $undo_command_tests_config ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The way wp-phpunit is configured.

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 3 ) . '/vendor/yoast/phpunit-polyfills' );
}

undo_command_tests_create_database( $undo_command_tests_config );

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';

/**
 * Creates the test database if it does not exist yet.
 *
 * The WordPress test library installs into an existing database but does not
 * create one. Reads the settings from the config file in a separate process so
 * that its constants are not defined twice in this one.
 *
 * @param string $config_file Path to wp-tests-config.php.
 */
function undo_command_tests_create_database( $config_file ) {
	$probe = 'require $argv[1];'
		. 'echo json_encode( array( "host" => DB_HOST, "user" => DB_USER, "password" => DB_PASSWORD, "name" => DB_NAME ) );';

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Reads the config without defining its constants here.
	exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe ) . ' ' . escapeshellarg( $config_file ), $output_lines, $exit_code );
	$settings = json_decode( implode( "\n", $output_lines ), true );
	if ( 0 !== $exit_code || ! is_array( $settings ) ) {
		fwrite( STDERR, "Could not read the database settings from {$config_file}.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}

	// DB_HOST may carry a port or a socket after a colon, as in wp-config.php.
	$host   = $settings['host'];
	$port   = null;
	$socket = null;
	if ( preg_match( '/^(.*):(\d+)$/', $host, $matches ) ) {
		$host = $matches[1];
		$port = (int) $matches[2];
	} elseif ( preg_match( '/^(.*):(\/.+)$/', $host, $matches ) ) {
		$host   = $matches[1];
		$socket = $matches[2];
	}

	// WordPress is not loaded yet, and wpdb needs an existing database.
	// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = new mysqli( $host, $settings['user'], $settings['password'], '', $port, $socket );
	if ( $connection->connect_errno ) {
		fwrite( STDERR, "Could not connect to MySQL at {$settings['host']} as {$settings['user']}: {$connection->connect_error}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}

	$quoted_name = '`' . str_replace( '`', '``', $settings['name'] ) . '`';
	if ( ! $connection->query( 'CREATE DATABASE IF NOT EXISTS ' . $quoted_name ) ) {
		fwrite( STDERR, "Could not create the test database {$settings['name']}: {$connection->error}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}
	$connection->close();
	// phpcs:enable
}
