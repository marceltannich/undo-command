<?php
/**
 * Writes that are never part of an entry.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Decides by statement text whether a write is excluded.
 *
 * A wrong exclusion is a silent gap, so only the shapes of docs/design.md
 * "Excluded writes" qualify, and any other spelling is recorded.
 *
 * @since 0.1.0
 */
final class Excluded_Writes {

	/**
	 * Option name prefixes of transients.
	 */
	private const TRANSIENT_PREFIXES = array( '_transient_', '_site_transient_' );

	/**
	 * Statement classes that write rows.
	 */
	private const ROW_WRITES = array( Statement::UPDATE, Statement::DELETE, Statement::INSERT, Statement::UPSERT );

	/**
	 * Whether a statement is excluded by its text, and why.
	 *
	 * Excluded are: writes to a journal table; inserts and upserts into the
	 * options table that name `option_name` with an excluded name and do not
	 * name `option_id`, and whose `ON DUPLICATE KEY UPDATE` neither names
	 * `option_id` nor assigns `option_name` anything but
	 * `VALUES(option_name)`, either of which could move the row to a name or
	 * key that is not excluded; updates and deletes of the options table
	 * whose whole `WHERE` is one equality of `option_name` with a plain
	 * string literal that is an excluded name, and whose `SET` names neither
	 * `option_name` nor `option_id`. A column name with a byte of 0x80 or
	 * above anywhere in the column list or `SET` is never excluded.
	 *
	 * @since 0.1.0
	 *
	 * @param Statement $statement              The classified statement.
	 * @param string    $options_table          The options table of the site.
	 * @param string[]  $journal_tables         Both journal table names.
	 * @param int       $lower_case_table_names The server's lower_case_table_names.
	 * @return string `journal table`, `transient`, `option undo_command_enabled`, or '' when not excluded.
	 */
	public static function of_statement( Statement $statement, string $options_table, array $journal_tables, int $lower_case_table_names ): string {
		$table = $statement->get_table();
		if ( null === $table || ! in_array( $statement->get_class(), self::ROW_WRITES, true ) ) {
			return '';
		}

		if ( array() !== Table_Details::matching_names( $table, $journal_tables, $lower_case_table_names ) ) {
			return 'journal table';
		}
		if ( array() === Table_Details::matching_names( $table, array( $options_table ), $lower_case_table_names ) ) {
			return '';
		}

		if ( self::names_a_non_ascii_column( $statement ) ) {
			return '';
		}

		$set_columns = array_map( 'strtolower', $statement->get_set_columns() );
		if ( in_array( 'option_id', $set_columns, true ) ) {
			return '';
		}

		if ( Statement::INSERT === $statement->get_class() || Statement::UPSERT === $statement->get_class() ) {
			$kept_columns = array_map( 'strtolower', $statement->get_set_columns_from_values() );
			if ( in_array( 'option_name', $set_columns, true ) && ! in_array( 'option_name', $kept_columns, true ) ) {
				return '';
			}

			$columns = array_map( 'strtolower', $statement->get_columns() );
			if ( in_array( 'option_id', $columns, true ) ) {
				return '';
			}
			$name_position = array_search( 'option_name', $columns, true );
			$values        = $statement->get_values();
			if ( false === $name_position || ! isset( $values[ $name_position ] ) ) {
				return '';
			}
			return self::excluded_option( (string) $values[ $name_position ] );
		}

		if ( in_array( 'option_name', $set_columns, true ) ) {
			return '';
		}
		$option_name = self::single_option_name_equality( (string) $statement->get_where() );
		return null === $option_name ? '' : self::excluded_option( $option_name );
	}

	/**
	 * Whether a column of the column list or the `SET` has a byte of 0x80 or above.
	 *
	 * The comparisons here are byte-wise, but the server folds some
	 * non-ASCII letters to ASCII ones in column names: MySQL 8.0 takes
	 * `option_id` spelt with U+0130 (capital I with dot) as `option_id`, and
	 * the Kelvin sign U+212A as `k`. Such a name could be `option_id` or `option_name`, so the write
	 * is not excluded and the row path, which refuses these spellings,
	 * handles it.
	 */
	private static function names_a_non_ascii_column( Statement $statement ): bool {
		$column_names = array_merge( $statement->get_columns(), $statement->get_set_columns(), $statement->get_set_columns_from_values() );
		foreach ( $column_names as $column_name ) {
			if ( strlen( $column_name ) !== strcspn( $column_name, self::non_ascii_bytes() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every byte from 0x80 to 0xFF.
	 */
	private static function non_ascii_bytes(): string {
		static $bytes = null;
		if ( null === $bytes ) {
			$bytes = implode( '', array_map( 'chr', range( 0x80, 0xFF ) ) );
		}
		return $bytes;
	}

	/**
	 * Whether an options row with this name is left out of the entry, after the before-image read.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option_name The option name as the server returned it.
	 * @return bool
	 */
	public static function is_excluded_option_name( string $option_name ): bool {
		return '' !== self::excluded_option( $option_name );
	}

	/**
	 * The excluded name an option name is, or ''.
	 *
	 * Compared byte for byte, as wpdb writes the names; any other spelling
	 * is not excluded, although the column's collation may match it.
	 */
	private static function excluded_option( string $option_name ): string {
		if ( Undo_Command::ENABLED_OPTION === $option_name ) {
			return 'option ' . Undo_Command::ENABLED_OPTION;
		}
		foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
			if ( 0 === strpos( $option_name, $prefix ) ) {
				return 'transient';
			}
		}

		return '';
	}

	/**
	 * The name in a `WHERE` that is exactly one equality of `option_name` with a plain string literal.
	 *
	 * A literal with a backslash or a doubled quote is not taken apart: it
	 * is not what wpdb writes for an excluded name, and not excluding it is
	 * the safe side.
	 *
	 * @param string $where The `WHERE` condition from Statement::get_where().
	 * @return string|null Null when the condition has any other shape.
	 */
	private static function single_option_name_equality( string $where ) {
		$matched = preg_match( '/\A(?:option_name|`option_name`)[ \t\n\r]*=[ \t\n\r]*(?:\'([^\'\\\\]*+)\'|"([^"\\\\]*+)")\z/i', $where, $match );
		if ( 1 !== $matched ) {
			return null;
		}

		return isset( $match[2] ) ? $match[2] : $match[1];
	}
}
