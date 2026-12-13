<?php
/**
 * What the connection reports about the statement that ran last.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Reads the counts of the last statement from mysqli, without a query.
 *
 * See docs/design.md "Checking the result": affected rows, "Rows matched"
 * of an UPDATE, the error number and the id the server generated, read on
 * `$wpdb->dbh` before any package query, not from wpdb's own copies, which
 * it sets only for statements that start with the keyword. The id is kept
 * as decimal text, so that an unsigned value above PHP's integer range
 * survives.
 *
 * @since 0.1.0
 */
final class Statement_Counts {

	/**
	 * The counts of the connection's last statement, or null without a mysqli connection.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @return array|null `matched` (int, or null when the info text holds no number), `affected`, `errno`,
	 *                    `insert_id` (decimal text) and `connection` (the identity of the connection object).
	 */
	public static function of_connection( $database ) {
		$connection = isset( $database->dbh ) ? $database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the result of the command's own statement, opens no connection.
		if ( ! ( $connection instanceof \mysqli ) ) {
			return null;
		}

		return array(
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_info -- "Rows matched" of an UPDATE, which affected rows do not tell.
			'matched'    => self::rows_matched( (string) mysqli_info( $connection ) ),
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_affected_rows -- wpdb sets rows_affected only for statements that start with the keyword.
			'affected'   => (int) mysqli_affected_rows( $connection ),
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb has cleared its own copy by now.
			'errno'      => (int) mysqli_errno( $connection ),
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_insert_id -- wpdb sets insert_id only for statements that start with INSERT or REPLACE.
			'insert_id'  => (string) mysqli_insert_id( $connection ),
			'connection' => spl_object_id( $connection ),
		);
	}

	/**
	 * "Rows matched" from the info text of an UPDATE: its first number.
	 *
	 * The server writes the text in its message language, but always with
	 * rows matched first, then changed, then warnings.
	 *
	 * @since 0.1.0
	 *
	 * @param string $info What mysqli_info() returned.
	 * @return int|null Null when the text holds no number.
	 */
	public static function rows_matched( string $info ) {
		return 1 === preg_match( '/[0-9]+/', $info, $matched ) ? (int) $matched[0] : null;
	}
}
