<?php
/**
 * Arguments a command's synopsis marks as sensitive.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use Throwable;
use WP_CLI;
use WP_CLI\DocParser;
use WP_CLI\SynopsisParser;

/**
 * Reads which arguments of the running command are marked `sensitive: true`.
 *
 * WP-CLI 3 masks such arguments in its own output; the stored command line
 * masks them too. The command is found by walking the registered commands
 * with find_subcommand(), which runs no hook. WP-CLI has already found the
 * same command before WordPress loaded, so on WP-CLI 3 nothing is loaded
 * that was not loaded already.
 *
 * @since 1.0.0
 */
final class Sensitive_Arguments {

	/**
	 * The sensitive arguments of the command that $arguments run.
	 *
	 * @since 1.0.0
	 *
	 * @param array $arguments The runner's positional arguments, command words first.
	 * @return array See from_documentation(); empty when the command cannot be found.
	 */
	public static function of_command( array $arguments ): array {
		try {
			$command   = WP_CLI::get_root_command();
			$remaining = array_values( array_map( 'strval', $arguments ) );
			$words     = 0;
			while ( array() !== $remaining && $command->can_have_subcommands() ) {
				// find_subcommand() takes the first word off $remaining.
				$subcommand = $command->find_subcommand( $remaining );
				if ( ! $subcommand ) {
					break;
				}
				$command = $subcommand;
				++$words;
			}
			if ( 0 === $words || $command->can_have_subcommands() ) {
				return array();
			}

			// The same text WP-CLI 3 builds to read the flag.
			$documentation_lines = array_merge( array( (string) $command->get_shortdesc(), '' ), explode( "\n", (string) $command->get_longdesc() ) );
			$doc_comment         = '/**' . PHP_EOL . '* ' . implode( PHP_EOL . '* ', $documentation_lines ) . PHP_EOL . '*/';

			return self::from_documentation( (string) $command->get_synopsis(), $doc_comment, $words );
		} catch ( Throwable $lookup_error ) {
			// The name rules still mask; the synopsis only adds to them.
			WP_CLI::debug( 'The synopsis of the command could not be read: ' . $lookup_error->getMessage(), 'undo' );
			return array();
		}//end try
	}

	/**
	 * The sensitive arguments a synopsis and its documentation declare.
	 *
	 * @since 1.0.0
	 *
	 * @param string $synopsis           The command's synopsis, such as `<user> [--user_pass=<pass>]`.
	 * @param string $doc_comment        The command's documentation as a doc comment, with the YAML
	 *                                   blocks of its options.
	 * @param int    $command_word_count How many positional arguments name the command.
	 * @return array `assoc`: names of sensitive associative arguments. `positional_from`: index
	 *               into the positional arguments from which every one is masked, or null.
	 *               `command_words`: $command_word_count.
	 */
	public static function from_documentation( string $synopsis, string $doc_comment, int $command_word_count ): array {
		$parser          = new DocParser( $doc_comment );
		$assoc_names     = array();
		$positional_from = null;
		$position        = $command_word_count;

		foreach ( SynopsisParser::parse( $synopsis ) as $spec ) {
			if ( ! isset( $spec['type'], $spec['name'] ) ) {
				continue;
			}
			if ( 'assoc' === $spec['type'] ) {
				if ( self::is_sensitive( $parser->get_param_args( $spec['name'] ) ) ) {
					$assoc_names[] = $spec['name'];
				}
			} elseif ( 'positional' === $spec['type'] ) {
				// Positional arguments are matched by place, so everything from the first sensitive one on is masked.
				if ( null === $positional_from && self::is_sensitive( $parser->get_arg_args( $spec['name'] ) ) ) {
					$positional_from = $position;
				}
				++$position;
			}
		}

		return array(
			'assoc'           => $assoc_names,
			'positional_from' => $positional_from,
			'command_words'   => $command_word_count,
		);
	}

	/**
	 * Whether the YAML block of an argument says `sensitive: true`.
	 *
	 * @param mixed $argument_settings What DocParser returned.
	 * @return bool
	 */
	private static function is_sensitive( $argument_settings ): bool {
		return is_array( $argument_settings ) && ! empty( $argument_settings['sensitive'] );
	}
}
