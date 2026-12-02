<?php
/**
 * Configuration for the WordPress test library.
 *
 * Host, user and password come from the same WP_CLI_TEST_* variables that the
 * Behat suite reads, with the same defaults. The database is a separate one,
 * WP_TESTS_DB_NAME, so this suite and Behat never share tables. The test
 * library empties it on every run.
 *
 * The test library loads this file in a separate PHP process without Composer's
 * autoloader, so it must stand on its own.
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- The test library expects these constants and $table_prefix.

$undo_command_env = static function ( $name, $default_value ) {
	$value = getenv( $name );
	return false === $value ? $default_value : $value;
};

// An empty database name would make the test library install into whatever
// database the connection defaults to. wp-cli-tests treats an empty
// WP_CLI_TEST_DBNAME as unset; this does the same. An empty password stays
// empty, because a database user without a password is a valid setup.
$undo_command_tests_db_name = getenv( 'WP_TESTS_DB_NAME' );
if ( false === $undo_command_tests_db_name || '' === $undo_command_tests_db_name ) {
	$undo_command_tests_db_name = 'undo_command_tests';
}

define( 'ABSPATH', dirname( __DIR__, 3 ) . '/vendor/roots/wordpress-no-content/' );

define( 'DB_NAME', $undo_command_tests_db_name );
define( 'DB_USER', $undo_command_env( 'WP_CLI_TEST_DBUSER', 'wp_cli_test' ) );
define( 'DB_PASSWORD', $undo_command_env( 'WP_CLI_TEST_DBPASS', 'password1' ) );
define( 'DB_HOST', $undo_command_env( 'WP_CLI_TEST_DBHOST', 'localhost' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WP_DEBUG', true );

define( 'WPLANG', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test library reads it from here.

unset( $undo_command_env, $undo_command_tests_db_name );
