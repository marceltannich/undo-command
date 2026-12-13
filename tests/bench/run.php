<?php
/**
 * Benchmark for `composer bench`: the cost of recording, as on divided by off.
 *
 * Creates its own site in its own database (`undo_command_bench`, never the
 * test databases), measures each case with recording off (WP_CLI_UNDO=0)
 * and on, alternating, and compares the median ratios with
 * tests/bench/limits.json. Prints a table and exits 1 when a ratio is above
 * its limit, 2 when the benchmark could not run. The site and its database
 * are removed at the end. Reads the database variables of the test suites
 * (WP_CLI_TEST_DBHOST, WP_CLI_TEST_DBUSER, WP_CLI_TEST_DBPASS).
 *
 * @package Tannich\Undo_Command
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.RestrictedClasses, WordPress.DB.RestrictedFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput, WordPress.PHP.NoSilencedErrors -- A command-line script outside WordPress.

require_once __DIR__ . '/arguments.php';

const UNDO_COMMAND_BENCH_DATABASE  = 'undo_command_bench';
const UNDO_COMMAND_BENCH_META_ROWS = 100000;

$undo_command_bench_cases = array(
	'select_statements' => array(
		'label' => '20,000 SELECT statements through $wpdb in one wp eval-file',
		'runs'  => 5,
	),
	'post_update'       => array(
		'label' => 'wp post update of one post',
		'runs'  => 10,
	),
	'search_replace'    => array(
		'label' => 'wp search-replace over 100,000 wp_postmeta rows, PHP mode',
		'runs'  => 3,
	),
);

/**
 * Stops the benchmark: run.php prints the message and exits with code 2 once the site and its database are removed.
 *
 * @param string $message What went wrong.
 * @throws RuntimeException Always.
 */
function undo_command_bench_fail( $message ) {
	throw new RuntimeException( $message );
}

/**
 * Ends the benchmark with exit code 2 before anything was created.
 *
 * @param string $message What is wrong.
 */
function undo_command_bench_refuse( $message ) {
	fwrite( STDERR, 'Benchmark: ' . $message . "\n" );
	exit( 2 );
}

/**
 * Runs a WP-CLI command in the site and returns its wall time in seconds.
 *
 * @param string[] $arguments The command and its arguments, without `wp`.
 * @param bool     $recording Whether recording is on for this run.
 * @return array The wall time in seconds and what the command printed on STDOUT.
 */
function undo_command_bench_wp( array $arguments, $recording = false ) {
	global $undo_command_bench_site, $undo_command_bench_wp;

	$environment                = getenv();
	$environment['WP_CLI_UNDO'] = $recording ? '1' : '0';
	$command                    = array_merge( array( PHP_BINARY, '-d', 'memory_limit=512M', $undo_command_bench_wp, '--path=' . $undo_command_bench_site ), $arguments );
	$start                      = microtime( true );
	$descriptors                = array(
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$process                    = proc_open( $command, $descriptors, $pipes, $undo_command_bench_site, $environment );
	if ( ! is_resource( $process ) ) {
		undo_command_bench_fail( 'could not start wp ' . undo_command_bench_shown_arguments( $arguments ) );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$output = $stdout . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit_code = proc_close( $process );
	$seconds   = microtime( true ) - $start;
	if ( 0 !== $exit_code ) {
		undo_command_bench_fail( sprintf( "wp %s exited with %d:\n%s", undo_command_bench_shown_arguments( $arguments ), $exit_code, $output ) );
	}
	return array( $seconds, $stdout );
}

/**
 * The median of a list of numbers.
 *
 * @param float[] $values The numbers.
 * @return float
 */
function undo_command_bench_median( array $values ) {
	sort( $values );
	$middle = intdiv( count( $values ), 2 );
	return 0 === count( $values ) % 2 ? ( $values[ $middle - 1 ] + $values[ $middle ] ) / 2 : $values[ $middle ];
}

/**
 * Removes a directory tree.
 *
 * @param string $directory The directory.
 */
function undo_command_bench_remove( $directory ) {
	if ( ! is_dir( $directory ) ) {
		return;
	}
	$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $entries as $entry ) {
		$entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	rmdir( $directory );
}

$undo_command_bench_root   = dirname( __DIR__, 2 );
$undo_command_bench_limits = json_decode( (string) file_get_contents( __DIR__ . '/limits.json' ), true );
if ( ! is_array( $undo_command_bench_limits ) ) {
	undo_command_bench_refuse( 'tests/bench/limits.json could not be read.' );
}
foreach ( array_keys( $undo_command_bench_cases ) as $undo_command_bench_case ) {
	if ( ! isset( $undo_command_bench_limits[ $undo_command_bench_case ] ) || ! is_numeric( $undo_command_bench_limits[ $undo_command_bench_case ] ) ) {
		undo_command_bench_refuse( sprintf( 'tests/bench/limits.json has no limit for %s.', $undo_command_bench_case ) );
	}
}

foreach ( array( 'WP_CLI_TEST_DBNAME', 'WP_TESTS_DB_NAME' ) as $undo_command_bench_variable ) {
	if ( UNDO_COMMAND_BENCH_DATABASE === getenv( $undo_command_bench_variable ) ) {
		undo_command_bench_refuse( sprintf( '%s names the benchmark database; the benchmark never uses a test database.', $undo_command_bench_variable ) );
	}
}
$undo_command_bench_host     = false !== getenv( 'WP_CLI_TEST_DBHOST' ) ? (string) getenv( 'WP_CLI_TEST_DBHOST' ) : 'localhost';
$undo_command_bench_user     = false !== getenv( 'WP_CLI_TEST_DBUSER' ) ? (string) getenv( 'WP_CLI_TEST_DBUSER' ) : 'wp_cli_test';
$undo_command_bench_password = false !== getenv( 'WP_CLI_TEST_DBPASS' ) ? (string) getenv( 'WP_CLI_TEST_DBPASS' ) : 'password1';
$undo_command_bench_port     = null;
$undo_command_bench_socket   = null;
$undo_command_bench_server   = $undo_command_bench_host;
if ( preg_match( '/^(.*):(\d+)$/', $undo_command_bench_host, $undo_command_bench_match ) ) {
	$undo_command_bench_server = $undo_command_bench_match[1];
	$undo_command_bench_port   = (int) $undo_command_bench_match[2];
} elseif ( preg_match( '/^(.*):(\/.+)$/', $undo_command_bench_host, $undo_command_bench_match ) ) {
	$undo_command_bench_server = $undo_command_bench_match[1];
	$undo_command_bench_socket = $undo_command_bench_match[2];
}

mysqli_report( MYSQLI_REPORT_OFF );
$undo_command_bench_connection = @new mysqli( $undo_command_bench_server, $undo_command_bench_user, $undo_command_bench_password, '', (int) $undo_command_bench_port, $undo_command_bench_socket );
if ( 0 !== $undo_command_bench_connection->connect_errno ) {
	undo_command_bench_refuse( 'could not connect to the database server: ' . $undo_command_bench_connection->connect_error );
}
$undo_command_bench_wp   = $undo_command_bench_root . '/vendor/wp-cli/wp-cli/php/boot-fs.php';
$undo_command_bench_site = rtrim( sys_get_temp_dir(), '/' ) . '/undo-command-bench-' . getmypid();

try {
	$undo_command_bench_connection->query( 'DROP DATABASE IF EXISTS `' . UNDO_COMMAND_BENCH_DATABASE . '`' );
	if ( ! $undo_command_bench_connection->query( 'CREATE DATABASE `' . UNDO_COMMAND_BENCH_DATABASE . '`' ) ) {
		undo_command_bench_fail( 'could not create the benchmark database: ' . $undo_command_bench_connection->error );
	}
	mkdir( $undo_command_bench_site, 0700, true );

	echo "Creating the benchmark site.\n";
	undo_command_bench_wp( array( 'core', 'download', '--skip-content', '--force' ) );
	undo_command_bench_wp( array( 'config', 'create', '--dbname=' . UNDO_COMMAND_BENCH_DATABASE, '--dbuser=' . $undo_command_bench_user, '--dbpass=' . $undo_command_bench_password, '--dbhost=' . $undo_command_bench_host, '--skip-check' ) );
	undo_command_bench_wp( array( 'core', 'install', '--url=example.com', '--title=Benchmark', '--admin_user=admin', '--admin_email=admin@example.com', '--skip-email' ) );
	undo_command_bench_wp( array( 'undo', 'enable' ) );

	file_put_contents(
		$undo_command_bench_site . '/selects.php',
		"<?php\nglobal \$wpdb;\nfor ( \$i = 0; \$i < 20000; ++\$i ) {\n\t\$wpdb->get_var( 'SELECT ' . \$i );\n}\n"
	);
	file_put_contents(
		$undo_command_bench_site . '/setup.php',
		"<?php\nglobal \$wpdb;\n\$post_id = wp_insert_post( array( 'post_title' => 'Benchmark', 'post_status' => 'publish' ) );\nfor ( \$first = 0; \$first < " . UNDO_COMMAND_BENCH_META_ROWS . "; \$first += 1000 ) {\n\t\$values = array();\n\tfor ( \$i = \$first; \$i < \$first + 1000; ++\$i ) {\n\t\t\$values[] = \$wpdb->prepare( '(%d, %s, %s)', \$post_id, 'undo_command_bench_key', 'alpha value ' . \$i );\n\t}\n\t\$wpdb->query( \"INSERT INTO {\$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES \" . implode( ', ', \$values ) );\n}\necho \$post_id;\n"
	);
	$undo_command_bench_setup   = trim( undo_command_bench_wp( array( 'eval-file', 'setup.php' ) )[1] );
	$undo_command_bench_post_id = (int) $undo_command_bench_setup;
	if ( $undo_command_bench_post_id <= 0 ) {
		undo_command_bench_fail( 'the benchmark post could not be created: ' . $undo_command_bench_setup );
	}

	$undo_command_bench_times = array();
	foreach ( $undo_command_bench_cases as $undo_command_bench_case => $undo_command_bench_details ) {
		$undo_command_bench_times[ $undo_command_bench_case ] = array(
			'off' => array(),
			'on'  => array(),
		);
		echo 'Measuring: ', $undo_command_bench_details['label'], "\n";
		$undo_command_bench_direction = 0;
		// One run of each before measuring, so that caches are warm for both.
		for ( $undo_command_bench_run = -1; $undo_command_bench_run < $undo_command_bench_details['runs']; ++$undo_command_bench_run ) {
			foreach ( array( 'off', 'on' ) as $undo_command_bench_mode ) {
				if ( 'select_statements' === $undo_command_bench_case ) {
					$undo_command_bench_arguments = array( 'eval-file', 'selects.php' );
				} elseif ( 'post_update' === $undo_command_bench_case ) {
					$undo_command_bench_arguments = array( 'post', 'update', (string) $undo_command_bench_post_id, '--post_title=Benchmark ' . $undo_command_bench_mode . ' ' . $undo_command_bench_run );
				} else {
					// Each run changes every row: alpha to beta, then back.
					$undo_command_bench_pair = 0 === $undo_command_bench_direction % 2 ? array( 'alpha value', 'beta value' ) : array( 'beta value', 'alpha value' );
					++$undo_command_bench_direction;
					$undo_command_bench_arguments = array( 'search-replace', $undo_command_bench_pair[0], $undo_command_bench_pair[1], 'wp_postmeta', '--precise', '--quiet' );
				}
				$undo_command_bench_seconds = undo_command_bench_wp( $undo_command_bench_arguments, 'on' === $undo_command_bench_mode )[0];
				if ( $undo_command_bench_run >= 0 ) {
					$undo_command_bench_times[ $undo_command_bench_case ][ $undo_command_bench_mode ][] = $undo_command_bench_seconds;
				}
			}
		}
	}

	$undo_command_bench_exceeded = false;
	$undo_command_bench_rows     = array( array( 'Measurement', 'Runs', 'Off (s)', 'On (s)', 'On / off', 'Limit', 'Result' ) );
	foreach ( $undo_command_bench_cases as $undo_command_bench_case => $undo_command_bench_details ) {
		$undo_command_bench_off   = undo_command_bench_median( $undo_command_bench_times[ $undo_command_bench_case ]['off'] );
		$undo_command_bench_on    = undo_command_bench_median( $undo_command_bench_times[ $undo_command_bench_case ]['on'] );
		$undo_command_bench_ratio = $undo_command_bench_on / $undo_command_bench_off;
		$undo_command_bench_limit = (float) $undo_command_bench_limits[ $undo_command_bench_case ];
		$undo_command_bench_ok    = $undo_command_bench_ratio <= $undo_command_bench_limit;
		if ( ! $undo_command_bench_ok ) {
			$undo_command_bench_exceeded = true;
		}
		$undo_command_bench_rows[] = array( $undo_command_bench_details['label'], (string) $undo_command_bench_details['runs'], sprintf( '%.3f', $undo_command_bench_off ), sprintf( '%.3f', $undo_command_bench_on ), sprintf( '%.2f', $undo_command_bench_ratio ), sprintf( '%.2f', $undo_command_bench_limit ), $undo_command_bench_ok ? 'ok' : 'above the limit' );
	}

	echo "\n";
	foreach ( $undo_command_bench_rows as $undo_command_bench_index => $undo_command_bench_row ) {
		echo '| ', implode( ' | ', $undo_command_bench_row ), " |\n";
		if ( 0 === $undo_command_bench_index ) {
			echo '|', str_repeat( ' --- |', count( $undo_command_bench_row ) ), "\n";
		}
	}
	echo "\nMedian of the runs; each run is one WP-CLI process.\n";
} catch ( RuntimeException $undo_command_bench_error ) {
	fwrite( STDERR, 'Benchmark: ' . $undo_command_bench_error->getMessage() . "\n" );
	$undo_command_bench_exit_code = 2;
} finally {
	$undo_command_bench_connection->query( 'DROP DATABASE IF EXISTS `' . UNDO_COMMAND_BENCH_DATABASE . '`' );
	$undo_command_bench_connection->close();
	undo_command_bench_remove( $undo_command_bench_site );
}

exit( isset( $undo_command_bench_exit_code ) ? $undo_command_bench_exit_code : ( $undo_command_bench_exceeded ? 1 : 0 ) );
