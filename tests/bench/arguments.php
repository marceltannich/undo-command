<?php
/**
 * How the benchmark names a WP-CLI command in its messages, without secrets.
 *
 * @package Tannich\Undo_Command
 */

/**
 * The arguments joined with spaces, with the value of every password-like argument replaced by `***`.
 *
 * A failure message names the command that failed; `config create` carries
 * the database password.
 *
 * @param string[] $arguments The command and its arguments, without `wp`.
 * @return string
 */
function undo_command_bench_shown_arguments( array $arguments ) {
	$shown = array();
	foreach ( $arguments as $argument ) {
		$shown[] = preg_replace( '/^(--[A-Za-z0-9_-]*(?:pass|key|token|secret)[A-Za-z0-9_-]*=).*$/is', '$1***', $argument );
	}
	return implode( ' ', $shown );
}
