<?php
/**
 * PostToolUse hook for Write, Edit and MultiEdit.
 *
 * Runs PHP_CodeSniffer on a PHP file right after it was changed and reports the
 * violations back to Claude (exit code 2). Does nothing until `composer install`
 * has installed phpcs.
 *
 * @package undo-command
 */

$payload = json_decode( (string) stream_get_contents( STDIN ), true );
$file    = (string) ( $payload['tool_input']['file_path'] ?? '' );
$project = rtrim( (string) ( getenv( 'CLAUDE_PROJECT_DIR' ) ?: dirname( __DIR__, 2 ) ), '/' );
$phpcs   = $project . '/vendor/bin/phpcs';

if ( '.php' !== substr( $file, -4 ) || 0 !== strpos( $file, $project . '/' ) || ! is_file( $file ) ) {
	exit( 0 );
}
if ( 0 === strpos( $file, $project . '/vendor/' ) || 0 === strpos( $file, $project . '/internal/' ) ) {
	exit( 0 );
}
if ( ! is_executable( $phpcs ) || ! is_file( $project . '/phpcs.xml.dist' ) ) {
	exit( 0 );
}

$command = sprintf(
	'%s --standard=%s --report=emacs -q %s 2>&1',
	escapeshellarg( $phpcs ),
	escapeshellarg( $project . '/phpcs.xml.dist' ),
	escapeshellarg( $file )
);
exec( $command, $output, $status );

if ( 0 !== $status && $output ) {
	fwrite( STDERR, "phpcs found problems (run composer phpcbf for the fixable ones):\n" . implode( "\n", $output ) . "\n" );
	exit( 2 );
}

exit( 0 );
