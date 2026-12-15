<?php
/**
 * The wp undo command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;
use WP_CLI;
use WP_CLI\Formatter;
use WP_CLI\Utils;

// WP-CLI prints every untagged line of the class docblock in `wp help undo`,
// and every untagged line of a method docblock in `wp help undo <method>`. The
// method docblocks hold the text of docs/commands.md; a unit test compares them.
// Every public method that is not static becomes a subcommand.

/**
 * Records what WP-CLI commands change in the database and undoes one command.
 *
 * @since 0.1.0
 */
class Undo_Command {

	/**
	 * The fields `wp undo list` shows by default.
	 */
	private const LIST_FIELDS = array( 'id', 'time', 'command', 'rows', 'status' );

	/**
	 * The most characters of a command line `wp undo list` shows in a table, so that one entry fits on one line.
	 */
	private const LIST_COMMAND_CHARACTERS = 60;

	/**
	 * The entries `wp undo list` shows without `--limit`, except as a count or ids.
	 */
	private const LIST_DEFAULT_LIMIT = 50;

	/**
	 * The per-table fields of `wp undo show`.
	 */
	private const TABLE_FIELDS = array( 'table', 'updated', 'deleted', 'inserted' );

	/**
	 * The option that turns recording on. Recording is on only when it holds exactly '1'.
	 *
	 * @since 0.1.0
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
	 * Exit code 0: Recording is on, or was already on.
	 *
	 * Exit code 1: Refused, or the journal tables could not be created or checked, or the setting could not be stored. The setting is left as it was.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo enable
	 *     Success: Recording is on for this site.
	 *
	 * @since 0.1.0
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
	}

	/**
	 * Turns recording off for the current site.
	 *
	 * The journal tables and their entries are kept. While recording is off, old entries are not deleted; drop the two journal tables to remove them.
	 *
	 * Exit code 0: Recording is off, or was already off.
	 *
	 * Exit code 1: The setting could not be deleted; recording is still on.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo disable --yes
	 *     Success: Recording is off for this site. The journal was kept.
	 *
	 * @since 0.1.0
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
	 * Lists entries, newest first.
	 *
	 * Default fields: `id`, `time`, `command`, `rows`, `status`. Also available: `user`, the system user who ran the command and, when one was set, the WordPress user ID. Formats: `table`, `csv`, `json`, `yaml`, `ids`, `count`.
	 *
	 * Shows the 50 newest entries unless `--limit` asks for more or fewer; `--format=count` and `--format=ids` take every entry unless `--limit` is given. In the `table` format a command line longer than 60 characters is cut and ends with `...`; the other formats show it whole.
	 *
	 * Times are in UTC and end with `UTC`. Listing creates no entry.
	 *
	 * Statuses: `recording` (the command is still running, or its process ended without closing the entry; never restored), `ready` (complete; `wp undo revert` or `wp undo last` can undo it), `partial` (something was not recorded; never restored), `undone` (already undone).
	 *
	 * Exit code 0: The entries were listed.
	 *
	 * Exit code 1: Error: refused on this site, or the journal tables are missing or could not be read.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : The most entries to show, newest first. Default: 50, and every entry with `--format=count` or `--format=ids`.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields: id, time, command, rows, status, user.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo list --fields=id,command,status --format=csv
	 *     id,command,status
	 *     17,"option update blogname Example",ready
	 *
	 * @since 0.1.0
	 * @subcommand list
	 *
	 * @param string[] $args       Positional arguments. The command takes none.
	 * @param string[] $assoc_args Associative arguments: `limit`, `fields`, `format`.
	 */
	public function list_( $args, $assoc_args ) {
		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$limit  = null;
		if ( isset( $assoc_args['limit'] ) ) {
			// Anything but one string, such as a repeated --limit, is refused.
			$limit = is_string( $assoc_args['limit'] ) ? $assoc_args['limit'] : '';
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,8}\z/', $limit ) ) {
				WP_CLI::error( sprintf( '--limit must be a whole number from 1 to 999999999, not %s.', Output::printable( $limit ) ) );
			}
			$limit = (int) $limit;
		} elseif ( ! in_array( $format, array( 'count', 'ids' ), true ) ) {
			// A count or a list of ids is meant for scripts, which need every entry.
			$limit = self::LIST_DEFAULT_LIMIT;
		}
		$reader = self::journal_reader();
		try {
			$entries = $reader->entries( get_current_blog_id(), $limit );
		} catch ( RuntimeException $read_failed ) {
			WP_CLI::error( rtrim( ucfirst( $read_failed->getMessage() ), '.' ) . '.' );
		}

		$items = array();
		foreach ( $entries as $entry ) {
			$command = Output::printable( (string) $entry['command'] );
			$items[] = array(
				'id'      => (int) $entry['id'],
				'time'    => $entry['started_at'] . ' UTC',
				'command' => 'table' === $format ? Output::shortened( $command, self::LIST_COMMAND_CHARACTERS ) : $command,
				'rows'    => (int) $entry['row_count'],
				'status'  => Output::printable( (string) $entry['status'] ),
				'user'    => self::user_label( $entry ),
			);
		}
		if ( 'ids' === $format ) {
			$items = array_column( $items, 'id' );
		}
		( new Formatter( $assoc_args, self::LIST_FIELDS ) )->display_items( $items );
	}

	/**
	 * Shows what one entry changed.
	 *
	 * Per table: the rows updated, deleted and inserted. For the entry: its status, the writes that were excluded, and the reasons it is partial: `size_limit` (the entry reached 256 MB, PHP's memory limit came close, or a single row was too large to record), `limit` (`UPDATE` or `DELETE` with `LIMIT`), `rows_mismatch` (the database changed a different number of rows than were read before, a row the read found could not be read again by its key, or a row the command inserted or updated, and no recorded delete of the command removed, was gone when the command ended), `cron_changed_during_command`, `transaction` (a transaction may have been open: the command opened one, autocommit was off, or the transaction state became unknown; rows written while it may be open are not read), `bypass_command` (a `wp db` command that sends SQL past the recorder ran inside the recorded process), `no_primary_key` (a write to a table without a primary key), `trigger` (an `UPDATE`, `DELETE` or `INSERT` on a table with a trigger for that event; an `INSERT ... ON DUPLICATE KEY UPDATE` counts as both `INSERT` and `UPDATE`), `foreign_key` (an `UPDATE`, `DELETE` or `INSERT ... ON DUPLICATE KEY UPDATE` on a table that another table's foreign key points at with `CASCADE`, `SET NULL` or `SET DEFAULT` for that event), `sql_mode` and `charset` (the connection's SQL mode or character set does not allow the package to read statements safely; for `charset` also: the connection did not return text as `utf8mb4` when rows were read, before a write or at the end, or a table has a column in a character set that does not convert to Unicode and back unchanged), `other_connection` (a write sent through another database connection than WordPress's own, or `$wpdb->select()` switched to another database before a write or before the command ended), `recording_error` (a journal write or the recorder itself failed, or removing the rows dropped at the end deleted another number of journal rows than it named), `schema` (a schema change), or `unsupported_statement` (a statement the package cannot record row by row, or a table whose rows it cannot read exactly; README "What it cannot undo" lists the cases).
	 *
	 * For an entry that still has status `recording`, the operations are provisional: whether a row counts as updated, deleted or inserted is decided when the entry closes. Such an entry can also list rows that the close drops: rows a statement read but left as they were, and rows the command inserted and deleted again.
	 *
	 * `<id>` can be `last`. Formats: `table`, `json`, `yaml`.
	 *
	 * Exit code 0: The entry was shown.
	 *
	 * Exit code 1: Error: no such entry, refused on this site, or the journal tables are missing or could not be read.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The entry's id, or `last` for the most recent entry.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo show last --format=json
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $args       Positional arguments: the entry's id or `last`.
	 * @param string[] $assoc_args Associative arguments: `format`.
	 */
	public function show( $args, $assoc_args ) {
		$reader  = self::journal_reader();
		$blog_id = get_current_blog_id();
		try {
			if ( 'last' === $args[0] ) {
				$entry = $reader->newest_entry( $blog_id );
				if ( null === $entry ) {
					WP_CLI::error( 'This site has no undo entries.' );
				}
			} else {
				$entry = $reader->entry( self::entry_id( $args[0] ), $blog_id );
				if ( null === $entry ) {
					WP_CLI::error( sprintf( 'Entry %d does not exist.', self::entry_id( $args[0] ) ) );
				}
			}
			$counts = $reader->table_counts( (int) $entry['id'] );
		} catch ( RuntimeException $read_failed ) {
			WP_CLI::error( rtrim( ucfirst( $read_failed->getMessage() ), '.' ) . '.' );
		}

		$tables     = array();
		$total_rows = 0;
		foreach ( $counts as $table_name => $operations ) {
			$tables[]    = array(
				'table'    => Output::printable( (string) $table_name ),
				'updated'  => isset( $operations['U'] ) ? $operations['U'] : 0,
				'deleted'  => isset( $operations['D'] ) ? $operations['D'] : 0,
				'inserted' => isset( $operations['I'] ) ? $operations['I'] : 0,
			);
			$total_rows += array_sum( $operations );
		}
		$reasons = null === $entry['partial_reasons'] ? array() : json_decode( (string) $entry['partial_reasons'], true );
		$summary = array(
			'id'              => (int) $entry['id'],
			'time'            => $entry['started_at'] . ' UTC',
			'command'         => Output::printable( (string) $entry['command'] ),
			'user'            => self::user_label( $entry ),
			'status'          => Output::printable( (string) $entry['status'] ),
			'operations'      => Journal::STATUS_RECORDING === $entry['status'] ? 'provisional, the entry is still recording' : 'final',
			'rows'            => $total_rows,
			'excluded'        => (int) $entry['excluded_count'],
			'partial_reasons' => is_array( $reasons ) && array() !== $reasons ? Output::printable( implode( ', ', array_map( 'strval', $reasons ) ) ) : 'none',
		);

		if ( 'table' !== Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
			$summary['tables'] = $tables;
			( new Formatter( $assoc_args, array_keys( $summary ) ) )->display_item( $summary );
			return;
		}
		( new Formatter( $assoc_args, array_keys( $summary ) ) )->display_item( $summary );
		if ( array() !== $tables ) {
			( new Formatter( $assoc_args, self::TABLE_FIELDS ) )->display_items( $tables );
		}
	}

	/**
	 * Undoes one entry.
	 *
	 * If any recorded row changed after the command, nothing is restored and the conflicting rows are listed.
	 *
	 * Only an entry with status `ready` is undone. Before anything is written, `revert` checks that no later entry that is not undone changed the same rows, that every table uses InnoDB and still has the columns it had, with no trigger or cascading foreign key that the restore would fire, and that every recorded row is still as the command left it. The rows are then restored in one transaction, read back and compared with their recorded state before the transaction is committed. Any difference or error rolls everything back.
	 *
	 * `--dry-run` runs every check, lists the rows that would be restored per table and writes nothing. Without `--yes`, the same summary is shown and the undo has to be confirmed; any answer but `y`, or no answer, changes nothing and exits with 1.
	 *
	 * It refuses a connection that uses the SQL mode `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`, `ORACLE` or `EMPTY_STRING_IS_NULL`, a character set the recorder does not accept, results in a character set other than `utf8mb4`, or a transaction isolation level other than `REPEATABLE-READ` or `SERIALIZABLE`, before anything is written.
	 *
	 * An undo is not recorded and cannot itself be undone.
	 *
	 * Distinct exit codes let scripts tell "nothing happened because it was unsafe" apart from a failure.
	 *
	 * Exit code 0: Restored, or with `--dry-run`, every check passed.
	 *
	 * Exit code 1: Error: entry not found or already undone, a refused site, connection or table, a journal table that does not match its definition, an entry whose journal rows do not match its row count, a row that did not match after the restore, PHP's memory limit too close to write a row back, a database error, or a declined or unanswered confirmation.
	 *
	 * Exit code 2: Not restored because of conflicts, or because a later entry that is not undone changed the same rows.
	 *
	 * Exit code 3: Not restored because the entry is partial or still has status `recording`.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The entry's id, as `wp undo list` shows it.
	 *
	 * [--dry-run]
	 * : Run every check and show what would be restored, without changing anything.
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo revert 17 --yes
	 *     Entry 17: option update blogname Example
	 *     1 row to restore in 1 table, no conflicts:
	 *       wp_options: 1 to update back
	 *     Success: Restored 1 row of entry 17.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $args       Positional arguments: the entry's id.
	 * @param string[] $assoc_args Associative arguments: `dry-run`, `yes`.
	 */
	public function revert( $args, $assoc_args ) {
		self::undo( self::entry_id( $args[0] ), $assoc_args );
	}

	/**
	 * Same as `revert`, for the most recent entry.
	 *
	 * If that entry is not `ready`, nothing is restored and its id is named; `last` never skips to an older entry.
	 *
	 * Exit code 0: Restored, or with `--dry-run`, every check passed.
	 *
	 * Exit code 1: Error: no entry, the entry was already undone, a refused site, connection or table, a journal table that does not match its definition, an entry whose journal rows do not match its row count, a row that did not match after the restore, PHP's memory limit too close to write a row back, a database error, or a declined or unanswered confirmation.
	 *
	 * Exit code 2: Not restored because of conflicts, or because a later entry that is not undone changed the same rows.
	 *
	 * Exit code 3: Not restored because the entry is partial or still has status `recording`.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Run every check and show what would be restored, without changing anything.
	 *
	 * [--yes]
	 * : Answer yes to the confirmation message.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp undo last --dry-run
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $args       Positional arguments. The command takes none.
	 * @param string[] $assoc_args Associative arguments: `dry-run`, `yes`.
	 */
	public function last( $args, $assoc_args ) {
		self::undo( null, $assoc_args );
	}

	/**
	 * Runs the Restorer and exits with its code.
	 *
	 * @param int|null $entry_id   The entry, or null for the most recent.
	 * @param string[] $assoc_args `dry-run` and `yes`.
	 */
	private static function undo( $entry_id, array $assoc_args ) {
		global $wpdb;

		$exit_code = ( new Restorer( $wpdb, self::undo_output() ) )->revert(
			$entry_id,
			(bool) Utils\get_flag_value( $assoc_args, 'dry-run', false ),
			static function ( string $question ) use ( $assoc_args ): bool {
				return self::confirmed( $question, $assoc_args );
			}
		);
		if ( 0 !== $exit_code ) {
			WP_CLI::halt( $exit_code );
		}
	}

	/**
	 * Asks as WP_CLI::confirm() does, but returns the answer instead of exiting with 0.
	 *
	 * WP_CLI::confirm() ends the process with exit code 0 on any answer but
	 * `y`, which a script cannot tell apart from a restore. Here the Restorer
	 * gets false, writes nothing and exits with 1. No terminal and no answer
	 * count as no.
	 */
	private static function confirmed( string $question, array $assoc_args ): bool {
		if ( Utils\get_flag_value( $assoc_args, 'yes', false ) ) {
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The prompt of WP_CLI::confirm(), on the same stream.
		fwrite( STDOUT, $question . ' [y/n] ' );
		$answer = fgets( STDIN );
		return false !== $answer && 'y' === strtolower( trim( $answer ) );
	}

	/**
	 * Where the Restorer's messages go.
	 */
	private static function undo_output(): callable {
		return static function ( string $kind, string $message ) {
			if ( 'error' === $kind ) {
				WP_CLI::error( $message, false );
			} elseif ( 'warning' === $kind ) {
				WP_CLI::warning( $message );
			} elseif ( 'success' === $kind ) {
				WP_CLI::success( $message );
			} else {
				WP_CLI::log( $message );
			}
		};
	}

	/**
	 * The journal reader, after the refusal checks of `wp undo enable` and the check that both journal tables exist.
	 */
	private static function journal_reader(): Journal_Reader {
		global $wpdb;

		$refusal = self::site_refusal_reason( $wpdb );
		if ( '' !== $refusal ) {
			WP_CLI::error( $refusal );
		}
		$journal = new Journal( $wpdb );
		$schema  = new Journal_Schema( $wpdb, $journal );
		try {
			$missing_table_error = $schema->missing_table_error( $schema->lower_case_table_names() );
		} catch ( RuntimeException $check_failed ) {
			WP_CLI::error( sprintf( 'The journal tables could not be checked: %s.', rtrim( $check_failed->getMessage(), '.' ) ) );
		}
		if ( '' !== $missing_table_error ) {
			WP_CLI::error( $missing_table_error . '.' );
		}
		return new Journal_Reader( $wpdb, $journal );
	}

	/**
	 * An entry id from the command line, or an error.
	 */
	private static function entry_id( string $argument ): int {
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/', $argument ) ) {
			WP_CLI::error( sprintf( '%s is not an entry id. Run wp undo list to see the ids.', Output::printable( $argument ) ) );
		}
		return (int) $argument;
	}

	/**
	 * The `user` field: the system user, and the WordPress user ID when one was set.
	 */
	private static function user_label( array $entry ): string {
		$system_user = Output::printable( (string) $entry['system_user'] );
		return (int) $entry['wp_user'] > 0 ? sprintf( '%s (WordPress user %d)', $system_user, (int) $entry['wp_user'] ) : $system_user;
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
	 * @since 0.1.0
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
	 * @since 0.1.0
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
	 * @return string|null Null on success, otherwise the reason.
	 */
	private static function database_error_of( callable $option_call ) {
		global $wpdb;

		$wpdb->flush();
		$queries_before = $wpdb->num_queries;
		if ( $option_call() ) {
			return null;
		}

		return Journal::database_error( $wpdb->num_queries > $queries_before ? (string) $wpdb->last_error : '' );
	}
}
