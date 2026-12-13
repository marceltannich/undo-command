<?php
/**
 * The checks on every run, before recording starts.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Decides whether a command is recorded, without any query.
 *
 * See docs/design.md "Checks on every run": the option holds exactly `1`,
 * `WP_CLI_UNDO` is not `0`, the command is not a `wp undo` subcommand,
 * and the site passes the refusal checks of `wp undo enable`.
 *
 * @since 1.0.0
 */
final class Run_Checks {

	/**
	 * The checks on every run, in the order of docs/design.md, without any query.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed        $option_value      The stored value of the option, false when it does not exist.
	 * @param string|false $environment_value WP_CLI_UNDO from the environment, false when not set.
	 * @param mixed        $config_value      WP_CLI_UNDO from the `env` section of wp-cli.yml, null when not set.
	 * @param array        $arguments         The positional arguments of the outer command.
	 * @param callable     $refusal_reason    Returns Undo_Command::refusal_reason() for the site. Only called when
	 *                                        every other check passed.
	 * @return array `record` (bool), `warning` ('' for none) and `debug` (why).
	 */
	public static function decide( $option_value, $environment_value, $config_value, array $arguments, callable $refusal_reason ): array {
		$not_recorded = static function ( string $why, string $warning = '' ): array {
			return array(
				'record'  => false,
				'warning' => $warning,
				'debug'   => $why,
			);
		};

		if ( '1' !== $option_value ) {
			return $not_recorded( 'Recording is off for this site.' );
		}

		// As WP-CLI does for WP_CLI_AUTOCORRECT: the environment wins, the config file counts only when it is not set.
		$switch_value = false !== $environment_value ? $environment_value : $config_value;
		if ( null !== $switch_value && ! is_bool( $switch_value ) && '0' === trim( (string) $switch_value ) ) {
			return $not_recorded( 'Recording is skipped: WP_CLI_UNDO is 0.' );
		}

		// No wp undo subcommand is recorded: enable may repair a missing journal
		// table, and a revert writes in its own transaction, which would always
		// give a partial entry that could never be undone.
		if ( isset( $arguments[0], $arguments[1] ) && 'undo' === $arguments[0] ) {
			return $not_recorded( sprintf( 'wp undo %s is not recorded.', $arguments[1] ) );
		}

		$refusal = (string) $refusal_reason();
		if ( '' !== $refusal ) {
			$suffix = ' Nothing was changed.';
			if ( substr( $refusal, -strlen( $suffix ) ) === $suffix ) {
				$refusal = substr( $refusal, 0, -strlen( $suffix ) );
			}
			return $not_recorded( 'Recording is refused on this site.', $refusal . ' This command is not recorded.' );
		}

		return array(
			'record'  => true,
			'warning' => '',
			'debug'   => 'Recording started.',
		);
	}
}
