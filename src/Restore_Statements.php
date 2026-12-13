<?php
/**
 * The SQL of the restore's writes.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Builds the UPDATE, INSERT and DELETE that put one recorded row back.
 *
 * See docs/design.md "Restore". Static, so that the exact SQL can be tested without a database.
 *
 * @since 1.0.0
 */
final class Restore_Statements {

	/**
	 * The UPDATE that writes a recorded row back over the row with its key, or '' when there is nothing to set.
	 *
	 * Key columns are left out of the SET: the row is found by them, and a
	 * table whose columns are all key columns needs no write.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $database        The connection, for prepare().
	 * @param string $quoted_table    The table, quoted and qualified.
	 * @param array  $details         Table details from Table_Details::of().
	 * @param array  $before_row      The recorded row, values as bytes or null.
	 * @param string $results_charset The session's character_set_results, for the key literals.
	 * @return string
	 */
	public static function update( $database, string $quoted_table, array $details, array $before_row, string $results_charset ): string {
		list( $template, $values ) = self::update_parts( $quoted_table, $details, $before_row );
		if ( '' === $template ) {
			return '';
		}
		return Key_Queries::prepared( $database, $template, $values ) . ' WHERE ' . self::key_condition( $database, $details, $before_row, $results_charset );
	}

	/**
	 * The length in bytes of what update() returns, without building it.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $database        The connection, for prepare().
	 * @param string $quoted_table    The table, quoted and qualified.
	 * @param array  $details         Table details.
	 * @param array  $before_row      The recorded row.
	 * @param string $results_charset The session's character_set_results.
	 * @return int
	 */
	public static function update_bytes( $database, string $quoted_table, array $details, array $before_row, string $results_charset ): int {
		list( $template, $values ) = self::update_parts( $quoted_table, $details, $before_row );
		if ( '' === $template ) {
			return 0;
		}
		return self::prepared_bytes( $template, $values ) + strlen( ' WHERE ' . self::key_condition( $database, $details, $before_row, $results_charset ) );
	}

	/**
	 * The INSERT that puts a recorded row back where the command deleted it.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $database     The connection, for prepare().
	 * @param string $quoted_table The table, quoted and qualified.
	 * @param array  $details      Table details from Table_Details::of().
	 * @param array  $before_row   The recorded row, values as bytes or null.
	 * @return string
	 */
	public static function insert( $database, string $quoted_table, array $details, array $before_row ): string {
		list( $template, $values ) = self::insert_parts( $quoted_table, $details, $before_row );
		return Key_Queries::prepared( $database, $template, $values );
	}

	/**
	 * The length in bytes of what insert() returns, without building it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $quoted_table The table, quoted and qualified.
	 * @param array  $details      Table details.
	 * @param array  $before_row   The recorded row.
	 * @return int
	 */
	public static function insert_bytes( string $quoted_table, array $details, array $before_row ): int {
		list( $template, $values ) = self::insert_parts( $quoted_table, $details, $before_row );
		return self::prepared_bytes( $template, $values );
	}

	/**
	 * The DELETE that removes a row the command inserted, by its key.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $database        The connection, for prepare().
	 * @param string $quoted_table    The table, quoted and qualified.
	 * @param array  $details         Table details from Table_Details::of().
	 * @param array  $key_values      The row's key values by column, from its pk_json.
	 * @param string $results_charset The session's character_set_results.
	 * @return string
	 */
	public static function delete( $database, string $quoted_table, array $details, array $key_values, string $results_charset ): string {
		return 'DELETE FROM ' . $quoted_table . ' WHERE ' . self::key_condition( $database, $details, $key_values, $results_charset );
	}

	/**
	 * A value as a template fragment and its placeholder values.
	 *
	 * A `BIT` value is read as its decimal number and written back as that
	 * number: as text it would be stored as the bytes of its digits.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $value  The stored value: bytes, or null for SQL NULL.
	 * @param array       $column The column's details from Table_Details::of(), or an empty array when not known.
	 * @throws RuntimeException When a BIT value is not a decimal number.
	 * @return array The fragment and its values.
	 */
	public static function value_literal( $value, array $column = array() ): array {
		if ( null === $value ) {
			return array( 'NULL', array() );
		}
		$bytes = (string) $value;
		if ( isset( $column['type'] ) && 'bit' === $column['type'] ) {
			if ( 1 !== preg_match( '/\A[0-9]{1,20}\z/', $bytes ) ) {
				throw new RuntimeException( 'a recorded BIT value is not a number' );
			}
			// Digits only, checked above: nothing in it can end a literal or read as a placeholder.
			return array( $bytes, array() );
		}
		if ( 1 === preg_match( '//u', $bytes ) ) {
			return array( 'CONVERT(UNHEX(%s) USING utf8mb4)', array( bin2hex( $bytes ) ) );
		}
		return array( 'UNHEX(%s)', array( bin2hex( $bytes ) ) );
	}

	/**
	 * The SET part of the UPDATE as a template and its values, or '' when no column is set.
	 */
	private static function update_parts( string $quoted_table, array $details, array $before_row ): array {
		$assignments = array();
		$values      = array();
		foreach ( self::written_values( $details, $before_row ) as $column_name => $value ) {
			if ( in_array( $column_name, $details['primary_key'], true ) ) {
				continue;
			}
			list( $fragment, $fragment_values ) = self::value_literal( $value, isset( $details['columns'][ $column_name ] ) ? $details['columns'][ $column_name ] : array() );
			$assignments[]                      = Statement::template_identifier( $column_name ) . ' = ' . $fragment;
			$values                             = array_merge( $values, $fragment_values );
		}
		if ( array() === $assignments ) {
			return array( '', array() );
		}
		return array( 'UPDATE ' . self::template_text( $quoted_table ) . ' SET ' . implode( ', ', $assignments ), $values );
	}

	/**
	 * The INSERT as a template and its values.
	 */
	private static function insert_parts( string $quoted_table, array $details, array $before_row ): array {
		$columns   = array();
		$fragments = array();
		$values    = array();
		foreach ( self::written_values( $details, $before_row ) as $column_name => $value ) {
			list( $fragment, $fragment_values ) = self::value_literal( $value, isset( $details['columns'][ $column_name ] ) ? $details['columns'][ $column_name ] : array() );
			$columns[]                          = Statement::template_identifier( $column_name );
			$fragments[]                        = $fragment;
			$values                             = array_merge( $values, $fragment_values );
		}
		return array( 'INSERT INTO ' . self::template_text( $quoted_table ) . ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $fragments ) . ')', $values );
	}

	/**
	 * The recorded values a write assigns: every column but the generated ones.
	 */
	private static function written_values( array $details, array $before_row ): array {
		$written = array();
		foreach ( $before_row as $column_name => $value ) {
			$column_name = (string) $column_name;
			if ( isset( $details['columns'][ $column_name ] ) && $details['columns'][ $column_name ]['generated'] ) {
				continue;
			}
			$written[ $column_name ] = $value;
		}
		return $written;
	}

	/**
	 * The condition that finds the row by its key values.
	 *
	 * @param \wpdb  $database        The connection.
	 * @param array  $details         Table details.
	 * @param array  $row             A row or key with every key column.
	 * @param string $results_charset The session's character_set_results.
	 */
	private static function key_condition( $database, array $details, array $row, string $results_charset ): string {
		return Key_Queries::key_condition( $database, $details, array( Key_Queries::key_values( $row, $details ) ), $results_charset );
	}

	/**
	 * The length of a prepared template: each `%s` becomes its value in quotes, each `%%` one `%`.
	 *
	 * The values are hex, which prepare() sends as they are.
	 */
	private static function prepared_bytes( string $template, array $values ): int {
		$bytes = strlen( str_replace( '%%', '%', $template ) ) - 2 * count( $values );
		foreach ( $values as $value ) {
			$bytes += strlen( (string) $value ) + 2;
		}
		return $bytes;
	}

	/**
	 * Text that is already quoted, made safe for a template.
	 */
	private static function template_text( string $quoted ): string {
		return str_replace( '%', '%%', $quoted );
	}
}
