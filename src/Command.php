<?php
/**
 * The wp undo command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use WP_CLI;

// WP-CLI prints every untagged line of the class docblock in `wp help undo`,
// and every untagged line of a method docblock in `wp help undo <method>`. The
// method docblocks hold the text of docs/commands.md; a unit test compares them.
// Every public method that is not static becomes a subcommand.

/**
 * Undoes WP-CLI commands. This version cannot undo anything yet.
 *
 * @since 1.0.0
 */
class Command {

	/**
	 * The option that turns recording on. Recording is on only when it holds exactly '1'.
	 *
	 * @since 1.0.0
	 */
	const ENABLED_OPTION = 'undo_command_enabled';

	/**
	 * Turns recording on for the current site.
	 *
	 * Creates the journal tables and stores the setting in the site's database,
	 * so it applies to everyone who runs WP-CLI against this site with the
	 * package installed. Running it again is safe and recreates journal tables
	 * that are missing.
	 *
	 * Refuses, and changes nothing, on multisite, on databases other than
	 * MySQL and MariaDB, such as SQLite, and when a table with a journal
	 * table's name exists but does not have the journal's structure. It never
	 * alters, renames or drops an existing table.
	 *
	 * ## EXIT CODES
	 *
	 * 0: Recording is on, or was already on.
	 *
	 * 1: Refused, or the journal tables could not be created or checked, or the setting could not be stored. The setting is left as it was.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo enable
	 *     Success: Recording is on for this site.
	 *     Warning: This version cannot undo anything yet.
	 *
	 * @since 1.0.0
	 * @when after_wp_load
	 */
	public function enable() {
		global $wpdb;

		$refusal = self::site_refusal_reason( $wpdb );
		if ( '' !== $refusal ) {
			WP_CLI::error( $refusal );
		}

		$was_on = self::is_recording_on();

		// The tables come before the option, so that recording is never on
		// without a journal to record into. Whatever fails here, the option
		// stays as it was: removing it would turn recording off without the
		// user asking for it.
		$schema           = new Journal_Schema( $wpdb );
		$table_name_error = $schema->table_name_error();
		if ( '' !== $table_name_error ) {
			WP_CLI::error( $table_name_error . ' Nothing was changed.' );
		}
		$schema->install();
		if ( '' !== $schema->check_error() ) {
			WP_CLI::error( $schema->check_error() . '. Nothing was changed.' );
		}
		$mismatch = $schema->mismatch();
		if ( array() !== $mismatch ) {
			WP_CLI::error(
				sprintf(
					"Table %s exists but does not match the journal definition: %s. Nothing was changed. Rename the table, then run 'wp undo enable' again.",
					$mismatch['table'],
					$mismatch['difference']
				)
			);
		}
		if ( '' !== $schema->install_error() ) {
			// Not "Nothing was changed": a table may have been created.
			WP_CLI::error( sprintf( 'Could not create the journal tables: %s. The recording setting was left as it was.', $schema->install_error() ) );
		}

		if ( $was_on ) {
			self::keep_autoload_off();
			WP_CLI::success( 'Recording was already on for this site.' );
		} else {
			// update_option() adds the option when it is missing, and also
			// replaces a value other than '1' that was set by hand. Not
			// autoloaded: only WP-CLI reads it.
			$store_error = self::database_error_of(
				static function () {
					return update_option( self::ENABLED_OPTION, '1', false );
				}
			);
			if ( null !== $store_error ) {
				WP_CLI::error( sprintf( 'Could not store the option %s: %s. Recording was not turned on.', self::ENABLED_OPTION, $store_error ) );
			}
			WP_CLI::success( 'Recording is on for this site.' );
		}

		// Until revert exists, enabling must not suggest that anything can be undone.
		WP_CLI::warning( 'This version cannot undo anything yet.' );
	}

	/**
	 * Turns recording off for the current site.
	 *
	 * The journal tables and their entries are kept. While recording is off, old entries are not deleted; drop the two journal tables to remove them.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXIT CODES
	 *
	 * 0: Recording is off, or was already off.
	 *
	 * 1: The setting could not be deleted; recording is still on.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo disable --yes
	 *     Success: Recording is off for this site. The journal was kept.
	 *
	 * @since 1.0.0
	 * @when after_wp_load
	 *
	 * @param string[] $args       Positional arguments. The command takes none.
	 * @param string[] $assoc_args Associative arguments: `yes`.
	 */
	public function disable( $args, $assoc_args ) {
		if ( ! self::is_recording_on() ) {
			WP_CLI::success( 'Recording was already off for this site.' );
			return;
		}

		WP_CLI::confirm( 'Turn recording off for this site?', $assoc_args );

		$delete_error = self::database_error_of(
			static function () {
				return delete_option( self::ENABLED_OPTION );
			}
		);
		if ( null !== $delete_error ) {
			// Another process may have turned recording off while this one
			// waited at the prompt; then delete_option() finds no row.
			if ( null === self::stored_value() ) {
				WP_CLI::success( 'Recording was already off for this site.' );
				return;
			}
			WP_CLI::error( sprintf( 'Could not delete the option %s: %s. Recording is still on.', self::ENABLED_OPTION, $delete_error ) );
		}

		WP_CLI::success( 'Recording is off for this site. The journal was kept.' );
	}

	/**
	 * Says why wp undo cannot work on this site, or nothing if it can.
	 *
	 * The test is positive: the connection must be a mysqli object. Core's
	 * wpdb passes it, and so should drop-ins that keep a mysqli connection in
	 * $wpdb->dbh; the SQLite Database Integration drop-in does not, and is
	 * named when it is recognised. No WP-CLI helper is used, so the result is
	 * the same on WP-CLI 2 and 3.
	 *
	 * @since 1.0.0
	 *
	 * @param object $database           The $wpdb object.
	 * @param bool   $is_multisite       Whether the site is a multisite network.
	 * @param array  $database_constants Values of the constants DATABASE_TYPE and DB_ENGINE, null when not defined.
	 * @return string The error message, or '' when wp undo can work.
	 */
	public static function refusal_reason( $database, bool $is_multisite, array $database_constants ): string {
		if ( $is_multisite ) {
			return 'wp undo does not support multisite yet. Nothing was changed.';
		}

		$connection = isset( $database->dbh ) ? $database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Checks the class of $wpdb's connection, opens none.
		if ( $connection instanceof \mysqli ) {
			return '';
		}

		$uses_sqlite = is_a( $database, 'WP_SQLite_DB' );
		foreach ( array( 'DATABASE_TYPE', 'DB_ENGINE' ) as $constant_name ) {
			if ( isset( $database_constants[ $constant_name ] ) && is_string( $database_constants[ $constant_name ] )
				&& 'sqlite' === strtolower( $database_constants[ $constant_name ] )
			) {
				$uses_sqlite = true;
			}
		}
		if ( $uses_sqlite ) {
			return 'wp undo needs MySQL or MariaDB. This site uses SQLite. Nothing was changed.';
		}

		return 'wp undo needs MySQL or MariaDB through a mysqli connection. Nothing was changed.';
	}

	/**
	 * Says why wp undo cannot work on the current site, or nothing if it can.
	 *
	 * Calls refusal_reason() with the multisite flag and database constants of the site.
	 * `wp undo enable` refuses with it, and the recorder warns with it on
	 * every command when the option was set by hand.
	 *
	 * @since 1.0.0
	 *
	 * @param object $database The $wpdb object.
	 * @return string The error message, or '' when wp undo can work.
	 */
	public static function site_refusal_reason( $database ): string {
		return self::refusal_reason(
			$database,
			is_multisite(),
			array(
				'DATABASE_TYPE' => defined( 'DATABASE_TYPE' ) ? constant( 'DATABASE_TYPE' ) : null,
				'DB_ENGINE'     => defined( 'DB_ENGINE' ) ? constant( 'DB_ENGINE' ) : null,
			)
		);
	}

	/**
	 * Whether recording is on for the current site.
	 *
	 * @return bool
	 */
	private static function is_recording_on(): bool {
		return '1' === get_option( self::ENABLED_OPTION );
	}

	/**
	 * The option's value as stored, read past the object cache.
	 *
	 * @return string|null Null when the option does not exist.
	 */
	private static function stored_value() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Reads past the object cache on purpose: another process may have changed the row. The table name is quoted by the helper.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . Statement::quote_identifier( $wpdb->options ) . ' WHERE option_name = %s', self::ENABLED_OPTION ) );
	}

	/**
	 * Turns autoload off for an option that is already on.
	 *
	 * A value of 1 set with `wp option update` is autoloaded. A failure only
	 * warns: recording is on either way.
	 */
	private static function keep_autoload_off() {
		if ( self::is_autoload_off() ) {
			return;
		}

		$autoload_error = self::database_error_of(
			static function () {
				return self::turn_autoload_off();
			}
		);
		if ( null !== $autoload_error ) {
			WP_CLI::warning( sprintf( 'Could not turn off autoload for the option %s: %s.', self::ENABLED_OPTION, $autoload_error ) );
		}
	}

	/**
	 * Whether the stored option is not autoloaded.
	 *
	 * WordPress 6.0 to 6.5 write `no`, 6.6 and later `off`.
	 *
	 * @return bool
	 */
	private static function is_autoload_off(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- No WordPress function reads the autoload flag of one option on 6.0. The table name is quoted by the helper.
		$autoload = $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM ' . Statement::quote_identifier( $wpdb->options ) . ' WHERE option_name = %s', self::ENABLED_OPTION ) );
		return in_array( $autoload, array( 'no', 'off' ), true );
	}

	/**
	 * Turns autoload off for the option and keeps its value.
	 *
	 * One UPDATE of the autoload column, so that the option exists the whole
	 * time: deleting and adding it again would turn recording off for a
	 * moment, and for good if the add failed. wp_set_option_autoload() only
	 * exists from WordPress 6.4. The value is the one add_option() writes:
	 * `off` from WordPress 6.6, `no` before.
	 *
	 * @return bool Whether it worked.
	 */
	private static function turn_autoload_off(): bool {
		global $wpdb;

		$autoload_off = function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- No WordPress function before 6.4 changes autoload in place; the caches are cleared below. The table name is quoted by the helper.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Statement::quote_identifier( $wpdb->options ) . ' SET autoload = %s WHERE option_name = %s', $autoload_off, self::ENABLED_OPTION ) );

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::ENABLED_OPTION, 'options' );

		return false !== $updated;
	}

	/**
	 * Runs an option function and says why it failed.
	 *
	 * The database error is reported only when a query of this call set it.
	 * When the function failed without a query (a filter, a missing row), an
	 * older error in wpdb would name the wrong cause.
	 *
	 * @param callable $option_call Returns true on success.
	 * @return string|null Null on success, otherwise the reason.
	 */
	private static function database_error_of( callable $option_call ) {
		global $wpdb;

		$wpdb->flush();
		$queries_before = $wpdb->num_queries;
		if ( $option_call() ) {
			return null;
		}

		$database_error = $wpdb->num_queries > $queries_before ? rtrim( trim( (string) $wpdb->last_error ), '.' ) : '';
		return '' === $database_error ? 'the database gave no reason' : $database_error;
	}
}
