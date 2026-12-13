<?php
/**
 * Package bootstrap: registers the undo command and the recorder with WP-CLI.
 *
 * Composer loads this file on every request that uses the autoloader, including
 * test runs, so it must do nothing outside a WP-CLI process.
 *
 * @package Tannich\Undo_Command
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

// The file can be loaded twice in one process, for example through Composer's
// `autoload.files` and through `--require`. WP-CLI must see the command once,
// so the first copy wins. A second copy from another path (a clone next to an
// installed package) may be a different version, so `--debug` names both.
if ( defined( 'UNDO_COMMAND_LOADED' ) ) {
	if ( UNDO_COMMAND_LOADED !== __FILE__ ) {
		WP_CLI::debug(
			sprintf( 'Ignored %s because %s is already loaded.', __FILE__, UNDO_COMMAND_LOADED ),
			'undo'
		);
	}
	return;
}
define( 'UNDO_COMMAND_LOADED', __FILE__ );

// After `wp package install`, Composer's autoloader already knows src/. When
// WP-CLI loads this file from a clone through `--require`, the clone's
// vendor/autoload.php must not be used: it would load every development
// dependency (other WP-CLI commands, PHPUnit) into the user's WP-CLI. This
// loader covers the package's own classes and nothing else.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Tannich\\Undo_Command\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$class_file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $class_file ) ) {
			require_once $class_file;
		}
	}
);

WP_CLI::add_command( 'undo', Tannich\Undo_Command\Undo_Command::class );

// Registers the shutdown closer now, before WordPress registers its fatal
// error handler, and starts recording in after_wp_load when it is enabled.
Tannich\Undo_Command\Recorder::register();
