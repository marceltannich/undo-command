<?php
/**
 * Where the recorder's messages go.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use WP_CLI;

/**
 * Sends the recorder's warnings, "Recorded as" line and debug lines to WP-CLI.
 *
 * @since 0.1.0
 */
final class Output {

	/**
	 * Receives the kind (`warning`, `log` or `debug`) and the message.
	 *
	 * @var callable
	 */
	private $sink;

	/**
	 * Creates an output that hands every message to $sink.
	 *
	 * @since 0.1.0
	 *
	 * @param callable $sink Receives `warning`, `log` or `debug`, and the message. Tests pass one that collects.
	 */
	public function __construct( callable $sink ) {
		$this->sink = $sink;
	}

	/**
	 * The output the recorder uses in a WP-CLI process.
	 *
	 * The "Recorded as" line is a `log` and prints only on a terminal.
	 *
	 * @since 0.1.0
	 *
	 * @return Output
	 */
	public static function wp_cli(): Output {
		return new self(
			static function ( string $kind, string $message ) {
				if ( 'warning' === $kind ) {
					WP_CLI::warning( $message );
				} elseif ( 'log' === $kind ) {
					if ( self::stdout_is_a_terminal() ) {
						WP_CLI::log( $message );
					}
				} else {
					WP_CLI::debug( $message, 'undo' );
				}
			}
		);
	}

	/**
	 * Prints a warning.
	 *
	 * @since 0.1.0
	 *
	 * @param string $message The text.
	 */
	public function warning( string $message ) {
		call_user_func( $this->sink, 'warning', $message );
	}

	/**
	 * Prints a line of normal output.
	 *
	 * @since 0.1.0
	 *
	 * @param string $message The text.
	 */
	public function log( string $message ) {
		call_user_func( $this->sink, 'log', $message );
	}

	/**
	 * Prints a line for `--debug=undo`. It never holds a value of a row or statement.
	 *
	 * @since 0.1.0
	 *
	 * @param string $message The text.
	 */
	public function debug( string $message ) {
		call_user_func( $this->sink, 'debug', $message );
	}

	/**
	 * Whether STDOUT of this process is positively a terminal.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function stdout_is_a_terminal(): bool {
		$has_stdout = defined( 'STDOUT' );
		return self::is_terminal(
			getenv( 'SHELL_PIPE' ),
			$has_stdout && function_exists( 'posix_isatty' ) ? posix_isatty( STDOUT ) : null,
			$has_stdout && function_exists( 'stream_isatty' ) ? stream_isatty( STDOUT ) : null
		);
	}

	/**
	 * Decides whether STDOUT is a terminal, so that the "Recorded as" line
	 * never ends up in captured output such as `--format=json`.
	 *
	 * SHELL_PIPE, which WP-CLI documents for the same question, decides when
	 * it is set. Otherwise posix_isatty(), else stream_isatty(). Without a
	 * way to ask, the answer is no.
	 *
	 * @since 0.1.0
	 *
	 * @param string|false $shell_pipe   The SHELL_PIPE environment variable, false when not set.
	 * @param bool|null    $posix_isatty What posix_isatty( STDOUT ) said, null when it cannot be asked.
	 * @param bool|null    $stream_isatty What stream_isatty( STDOUT ) said, null when it cannot be asked.
	 * @return bool
	 */
	public static function is_terminal( $shell_pipe, $posix_isatty, $stream_isatty ): bool {
		if ( false !== $shell_pipe ) {
			return ! filter_var( $shell_pipe, FILTER_VALIDATE_BOOLEAN );
		}
		if ( null !== $posix_isatty ) {
			return $posix_isatty;
		}
		if ( null !== $stream_isatty ) {
			return $stream_isatty;
		}

		return false;
	}

	/**
	 * Text cut to at most $characters characters, with `...` at the end when it was cut.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text       Valid UTF-8, as printable() returns it.
	 * @param int    $characters The most characters to keep, `...` included; at least 4.
	 * @return string
	 */
	public static function shortened( string $text, int $characters ): string {
		if ( 1 !== preg_match( '/\A.{' . ( $characters + 1 ) . '}/us', $text ) ) {
			return $text;
		}
		preg_match( '/\A.{' . ( $characters - 3 ) . '}/us', $text, $kept );
		return $kept[0] . '...';
	}

	/**
	 * Text from the journal made safe to print on a terminal.
	 *
	 * Bytes that are not UTF-8 become U+FFFD. Control characters (C0, DEL and
	 * C1), zero-width characters, bidirectional overrides and isolates, and
	 * the byte order mark become `?`, so that a table name, command line or
	 * status cannot move the cursor, hide a line or show its text reordered.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text The text.
	 * @return string
	 */
	public static function printable( string $text ): string {
		return (string) preg_replace( '/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '?', Command_Line::valid_utf8( $text ) );
	}
}
