<?php
/**
 * PreToolUse hook for Write, Edit and MultiEdit.
 *
 * Rejects an edit when its new text contains an em-dash or en-dash anywhere in
 * the project, or, for tracked files, a term from internal/.denylist.
 *
 * Reads the hook payload as JSON on STDIN. Exit code 2 blocks the tool call and
 * sends STDERR back to Claude. Exit code 0 lets it run.
 *
 * @package undo-command
 */

$payload = json_decode( (string) stream_get_contents( STDIN ), true );
if ( ! is_array( $payload ) || empty( $payload['tool_input']['file_path'] ) ) {
	exit( 0 );
}

$project = rtrim( (string) ( getenv( 'CLAUDE_PROJECT_DIR' ) ?: dirname( __DIR__, 2 ) ), '/' );
$file    = (string) $payload['tool_input']['file_path'];

// Files outside the project (memory, scratch files) are not our business.
if ( 0 !== strpos( $file, $project . '/' ) ) {
	exit( 0 );
}
$relative = substr( $file, strlen( $project ) + 1 );

$text = undo_hook_new_text( $payload['tool_input'] );
if ( '' === $text ) {
	exit( 0 );
}

$problems = array();

foreach ( array( "\u{2014}" => 'em-dash', "\u{2013}" => 'en-dash' ) as $char => $name ) {
	$line = undo_hook_find_line( $text, $char );
	if ( null !== $line ) {
		$problems[] = sprintf( '%s in line %d of the new text: "%s". Rewrite the sentence (comma, colon, full stop or "to" for ranges).', $name, $line['number'], $line['text'] );
	}
}

if ( undo_hook_is_public( $relative ) ) {
	foreach ( undo_hook_denylist( $project . '/internal/.denylist' ) as $pattern ) {
		if ( preg_match( '~' . str_replace( '~', '\~', $pattern ) . '~iu', $text, $match ) ) {
			$problems[] = sprintf( '"%s" matches the private denylist. %s is a tracked, public file; keep business content in internal/.', $match[0], $relative );
		}
	}
}

if ( $problems ) {
	fwrite( STDERR, "Edit rejected for {$relative}:\n- " . implode( "\n- ", $problems ) . "\n" );
	exit( 2 );
}

exit( 0 );

/**
 * Returns the text an edit would add.
 *
 * @param array $input Tool input.
 * @return string
 */
function undo_hook_new_text( array $input ) {
	if ( isset( $input['content'] ) ) {
		return (string) $input['content'];
	}
	if ( isset( $input['new_string'] ) ) {
		return (string) $input['new_string'];
	}
	if ( isset( $input['edits'] ) && is_array( $input['edits'] ) ) {
		return implode( "\n", array_map( 'strval', array_column( $input['edits'], 'new_string' ) ) );
	}
	return '';
}

/**
 * Finds the first line that contains a string.
 *
 * @param string $text   Text to search.
 * @param string $needle String to find.
 * @return array|null Line number and a trimmed excerpt, or null.
 */
function undo_hook_find_line( $text, $needle ) {
	foreach ( explode( "\n", $text ) as $index => $line ) {
		if ( false !== strpos( $line, $needle ) ) {
			return array(
				'number' => $index + 1,
				'text'   => mb_strimwidth( trim( $line ), 0, 100, '...' ),
			);
		}
	}
	return null;
}

/**
 * Whether a path relative to the project ends up in the public repository.
 *
 * @param string $relative Path relative to the project root.
 * @return bool
 */
function undo_hook_is_public( $relative ) {
	$private = array( 'internal/', 'CLAUDE.local.md', '.claude/settings.local.json', 'vendor/' );
	foreach ( $private as $prefix ) {
		if ( 0 === strpos( $relative, $prefix ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Reads the denylist patterns.
 *
 * @param string $path Path to the denylist.
 * @return string[]
 */
function undo_hook_denylist( $path ) {
	if ( ! is_readable( $path ) ) {
		return array();
	}
	$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	return array_values(
		array_filter(
			array_map( 'trim', $lines ),
			function ( $line ) {
				return '' !== $line && '#' !== $line[0];
			}
		)
	);
}
