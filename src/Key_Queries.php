<?php
/**
 * The SQL of the package's row reads.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Builds the queries that read rows by the statement's `WHERE` and by primary key.
 *
 * See docs/design.md "Before-images". Static functions without state, so
 * that the exact SQL text can be tested without a database. Key values go
 * back to the server as exact literals of their column; the statement's own
 * `WHERE` is appended after prepare(), in parentheses.
 *
 * @since 1.0.0
 */
final class Key_Queries {

	/**
	 * Column alias of the estimated row size in a key page; changed when a column has the name.
	 */
	private const ROW_BYTES_ALIAS = 'undo_command_row_bytes';

	/**
	 * Column alias of the option name in a key page of the options table; changed when a column has the name.
	 */
	private const OPTION_NAME_ALIAS = 'undo_command_option_name';

	/**
	 * The column alias of the estimated row size in a key page or size read of this table.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details Table details.
	 * @return string
	 */
	public static function row_bytes_alias( array $details ): string {
		return self::free_alias( $details, self::ROW_BYTES_ALIAS );
	}

	/**
	 * The column alias of the option name in a key page of the options table.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details Table details.
	 * @return string
	 */
	public static function option_name_alias( array $details ): string {
		return self::free_alias( $details, self::OPTION_NAME_ALIAS );
	}

	/**
	 * A table name quoted and qualified with a database, or only quoted when the database is ''.
	 *
	 * @since 1.0.0
	 *
	 * @param string $database_name The database, or '' for the connection's current one.
	 * @param string $table_name    The table.
	 * @return string
	 */
	public static function qualified_table( string $database_name, string $table_name ): string {
		$quoted_table = Statement::quote_identifier( $table_name );
		return '' === $database_name ? $quoted_table : Statement::quote_identifier( $database_name ) . '.' . $quoted_table;
	}

	/**
	 * Every column of a table, named, in server order; FLOAT and DOUBLE as exact doubles.
	 *
	 * Both servers print a DOUBLE with the shortest text that reads back as
	 * the same value; a FLOAT printed as such is rounded.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details Table details from Table_Details::of().
	 * @return string
	 */
	public static function column_list( array $details ): string {
		$columns = array();
		foreach ( $details['columns'] as $column_name => $column ) {
			$quoted    = Statement::quote_identifier( (string) $column_name );
			$columns[] = 'float' === $column['kind'] ? 'CAST(' . $quoted . ' AS DOUBLE) AS ' . $quoted : $quoted;
		}
		return implode( ', ', $columns );
	}

	/**
	 * The query of one key page of a before-image, without the package marker.
	 *
	 * The `WHERE` is appended after prepare() has built the rest, always in
	 * parentheses: it can contain `%`, and it is never part of a template.
	 * The page continues after the last key of the previous one, written as
	 * `a > x OR (a = x AND b > y)`, which both servers read as a range.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb       $database        The connection, for prepare().
	 * @param string      $quoted_table    The table, quoted by Statement::quote_identifier().
	 * @param string|null $where           The statement's `WHERE`, or null.
	 * @param array       $details         Table details from Table_Details::of().
	 * @param array|null  $last_key        Key values of the last row of the previous page, or null.
	 * @param string      $results_charset The session's character_set_results.
	 * @param bool        $with_option_name Whether to read `option_name` too, for exclusion by row.
	 * @return string
	 */
	public static function key_page_query( $database, string $quoted_table, $where, array $details, $last_key, string $results_charset, bool $with_option_name = false ): string {
		$key_columns = self::quoted_key_columns( $details );
		$query       = 'SELECT ' . $key_columns
			. ( $with_option_name ? ', ' . Statement::quote_identifier( 'option_name' ) . ' AS ' . self::free_alias( $details, self::OPTION_NAME_ALIAS ) : '' )
			. ', ' . self::row_bytes_expression( $details ) . ' AS ' . self::free_alias( $details, self::ROW_BYTES_ALIAS )
			. ' FROM ' . $quoted_table;
		$joiner      = ' WHERE ';
		if ( null !== $where ) {
			$query .= ' WHERE (' . $where . ')';
			$joiner = ' AND ';
		}
		if ( null !== $last_key ) {
			list( $template, $values ) = self::after_key_template( $details, $last_key, $results_charset );
			$query                    .= $joiner . '(' . self::prepared( $database, $template, $values ) . ')';
		}

		return $query . ' ORDER BY ' . $key_columns . ' LIMIT ' . Before_Image::READ_BATCH_ROWS;
	}

	/**
	 * A query that selects rows by primary key, without the package marker.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb   $database        The connection, for prepare().
	 * @param string  $quoted_table    The table, quoted, qualified when needed.
	 * @param array   $details         Table details from Table_Details::of().
	 * @param array[] $keys            Key values per row, keyed by column, at least one.
	 * @param string  $select          `row` for every column, `bytes` for the key and the estimated size, `key` for the key.
	 * @param string  $results_charset The session's character_set_results.
	 * @return string
	 */
	public static function by_key_query( $database, string $quoted_table, array $details, array $keys, string $select, string $results_charset ): string {
		$key_columns = self::quoted_key_columns( $details );
		if ( 'row' === $select ) {
			$select_list = self::column_list( $details );
		} elseif ( 'bytes' === $select ) {
			$select_list = $key_columns . ', ' . self::row_bytes_expression( $details ) . ' AS ' . self::free_alias( $details, self::ROW_BYTES_ALIAS );
		} else {
			$select_list = $key_columns;
		}
		list( $template, $values ) = self::key_match_template( $details, $keys, $results_charset );

		return 'SELECT ' . $select_list . ' FROM ' . $quoted_table . ' WHERE ' . self::prepared( $database, $template, $values ) . ' LIMIT ' . count( $keys );
	}

	/**
	 * The condition that finds rows by primary key, prepared: `a IN (x, y)`, or `(a = x AND b = y) OR ...` for a composite key.
	 *
	 * The restore writes by key with it, with the same exact literals as the reads.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb   $database        The connection, for prepare().
	 * @param array   $details         Table details from Table_Details::of().
	 * @param array[] $keys            Key values per row, keyed by column, at least one.
	 * @param string  $results_charset The session's character_set_results.
	 * @return string
	 */
	public static function key_condition( $database, array $details, array $keys, string $results_charset ): string {
		return self::match_condition( $database, $details, $details['primary_key'], $keys, $results_charset );
	}

	/**
	 * The condition that finds rows by the values of some columns, prepared, as key_condition() does for the primary key.
	 *
	 * Each value is compared with `=` as a literal of its column, text in
	 * the column's collation, so the server decides what is equal, as it
	 * does for the application. The conflict check uses it for unique
	 * indexes and logical keys. Every column must be of a kind a primary key
	 * may have.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb    $database        The connection, for prepare().
	 * @param array    $details         Table details from Table_Details::of().
	 * @param string[] $columns         The columns, at least one.
	 * @param array[]  $keys            Values per row, keyed by column, at least one.
	 * @param string   $results_charset The session's character_set_results.
	 * @throws RuntimeException When a value or a character set name does not have the expected shape.
	 * @return string
	 */
	public static function match_condition( $database, array $details, array $columns, array $keys, string $results_charset ): string {
		list( $template, $values ) = self::key_match_template( $details, $keys, $results_charset, $columns );
		return self::prepared( $database, $template, $values );
	}

	/**
	 * A column alias that no column of the table has, so that it cannot hide a column in the result.
	 *
	 * @param array  $details Table details.
	 * @param string $alias   The alias wanted.
	 * @return string
	 */
	private static function free_alias( array $details, string $alias ): string {
		$column_names = array_map( 'strtolower', array_map( 'strval', array_keys( $details['columns'] ) ) );
		while ( in_array( $alias, $column_names, true ) ) {
			$alias .= '_';
		}
		return $alias;
	}

	/**
	 * Whether every key value can be sent back as a literal that finds the same row.
	 *
	 * A date with a zero year, month or day does not: in the SQL modes
	 * WordPress sets, such a literal is invalid and matches no row.
	 *
	 * @since 1.0.0
	 *
	 * @param array $key_values Key values by column.
	 * @param array $details    Table details.
	 * @return bool
	 */
	public static function key_is_exact( array $key_values, array $details ): bool {
		foreach ( $key_values as $column_name => $value ) {
			if ( 'temporal' === $details['columns'][ $column_name ]['kind'] && 1 === preg_match( '/\A(?:0000-|[0-9]{4}-00-|[0-9]{4}-[0-9]{2}-00)/', (string) $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The primary key values of a row, keyed by column.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row     A row with the key columns.
	 * @param array $details Table details.
	 * @return array
	 */
	public static function key_values( array $row, array $details ): array {
		$key_values = array();
		foreach ( $details['primary_key'] as $column_name ) {
			$key_values[ $column_name ] = $row[ $column_name ];
		}
		return $key_values;
	}

	/**
	 * The primary key columns, quoted and joined with commas.
	 *
	 * @param array $details Table details.
	 * @return string
	 */
	private static function quoted_key_columns( array $details ): string {
		return implode( ', ', array_map( array( Statement::class, 'quote_identifier' ), $details['primary_key'] ) );
	}

	/**
	 * An expression for the size of a row in bytes, as the client receives it.
	 *
	 * @param array $details Table details.
	 * @return string
	 */
	private static function row_bytes_expression( array $details ): string {
		$lengths = array();
		foreach ( $details['columns'] as $column_name => $column ) {
			$quoted = Statement::quote_identifier( (string) $column_name );
			// Rows are read as utf8mb4; latin1 text grows on the way, up to three bytes for one.
			// Should the conversion give NULL, three bytes for each byte stored is the bound.
			$lengths[] = self::grows_as_utf8mb4( $column )
				? 'IFNULL(LENGTH(CONVERT(' . $quoted . ' USING utf8mb4)), IFNULL(LENGTH(' . $quoted . '), 0) * 3)'
				: 'IFNULL(LENGTH(' . $quoted . '), 0)';
		}
		return '(' . implode( ' + ', $lengths ) . ')';
	}

	/**
	 * Whether a column's text takes more bytes in utf8mb4 than the server stores.
	 *
	 * @param array $column The column's details.
	 * @return bool
	 */
	private static function grows_as_utf8mb4( array $column ): bool {
		return null !== $column['character_set'] && ! in_array( $column['character_set'], array( 'utf8mb4', 'utf8mb3', 'utf8', 'ascii', 'binary' ), true );
	}

	/**
	 * Runs prepare() for a template that may have no placeholder.
	 *
	 * Identifiers in the template have `%` doubled
	 * (self::template_identifier()); without values, prepare()
	 * is not called and the doubling is taken back. Numbers checked by
	 * key_literal() hold no `%`.
	 *
	 * @param \wpdb  $database The connection.
	 * @param string $template The template.
	 * @param array  $values   Its values.
	 * @return string
	 */
	private static function prepared( $database, string $template, array $values ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The template holds only placeholders, quoted identifiers and numbers checked by key_literal().
		return array() === $values ? str_replace( '%%', '%', $template ) : $database->prepare( $template, ...$values );
	}

	/**
	 * `a > x OR (a = x AND (b > y ...))` for the key after $last_key.
	 *
	 * @param array  $details         Table details.
	 * @param array  $last_key        Key values by column.
	 * @param string $results_charset The session's character_set_results.
	 * @return array The template and its values.
	 */
	private static function after_key_template( array $details, array $last_key, string $results_charset ): array {
		$columns  = $details['primary_key'];
		$template = '';
		$values   = array();
		for ( $index = count( $columns ) - 1; $index >= 0; --$index ) {
			$column_name                      = $columns[ $index ];
			$quoted                           = self::template_identifier( $column_name );
			list( $literal, $literal_values ) = self::key_literal( $details['columns'][ $column_name ], $last_key[ $column_name ], $results_charset );
			if ( '' === $template ) {
				$template = $quoted . ' > ' . $literal;
				$values   = $literal_values;
			} else {
				$template = $quoted . ' > ' . $literal . ' OR (' . $quoted . ' = ' . $literal . ' AND (' . $template . '))';
				$values   = array_merge( $literal_values, $literal_values, $values );
			}
		}
		return array( $template, $values );
	}

	/**
	 * `a IN (x, y)` for one key column, `(a = x AND b = y) OR (...)` for more.
	 *
	 * Two servers found no row for a row comparison `(a, b) IN ((x, y), ...)`
	 * with exact numbers in one case each, so composite keys are matched column by column.
	 *
	 * @param array         $details         Table details.
	 * @param array[]       $keys            Key values per row.
	 * @param string        $results_charset The session's character_set_results.
	 * @param string[]|null $columns         The columns to match, or null for the primary key.
	 * @return array The template and its values.
	 */
	private static function key_match_template( array $details, array $keys, string $results_charset, $columns = null ): array {
		$columns = null === $columns ? $details['primary_key'] : array_values( $columns );
		$values  = array();
		if ( 1 === count( $columns ) ) {
			$literals = array();
			foreach ( $keys as $key ) {
				list( $literal, $literal_values ) = self::key_literal( $details['columns'][ $columns[0] ], $key[ $columns[0] ], $results_charset );
				$literals[]                       = $literal;
				$values                           = array_merge( $values, $literal_values );
			}
			return array( self::template_identifier( $columns[0] ) . ' IN (' . implode( ', ', $literals ) . ')', $values );
		}

		$tuples = array();
		foreach ( $keys as $key ) {
			$equalities = array();
			foreach ( $columns as $column_name ) {
				list( $literal, $literal_values ) = self::key_literal( $details['columns'][ $column_name ], $key[ $column_name ], $results_charset );
				$equalities[]                     = self::template_identifier( $column_name ) . ' = ' . $literal;
				$values                           = array_merge( $values, $literal_values );
			}
			$tuples[] = '(' . implode( ' AND ', $equalities ) . ')';
		}
		return array( '(' . implode( ' OR ', $tuples ) . ')', $values );
	}

	/**
	 * A key value as an exact literal of its column: a template fragment and its values.
	 *
	 * Integers and decimals are numbers checked digit by digit, so that no
	 * value goes through a floating-point comparison. Text is sent as hex in
	 * the results character set, converted to the column's character set and
	 * compared with its collation, as ORDER BY compares it. Binary strings are
	 * sent as hex. Dates and datetimes compare as written.
	 *
	 * @param array  $column          The column's details.
	 * @param mixed  $value           The value as the server returned it.
	 * @param string $results_charset The session's character_set_results.
	 * @throws RuntimeException When the value or a character set name does not have the expected shape.
	 * @return array The template fragment and its values.
	 */
	private static function key_literal( array $column, $value, string $results_charset ): array {
		$text = (string) Row_Image::value_text( $value );
		switch ( $column['kind'] ) {
			case 'integer':
				if ( 1 !== preg_match( '/\A-?[0-9]{1,30}\z/', $text ) ) {
					throw new RuntimeException( 'an integer key value has an unexpected shape' );
				}
				return array( $text, array() );
			case 'decimal':
				if ( 1 !== preg_match( '/\A-?[0-9]{1,65}(?:\.[0-9]{1,30})?\z/', $text ) ) {
					throw new RuntimeException( 'a decimal key value has an unexpected shape' );
				}
				return array( $text, array() );
			case 'text':
				$column_charset  = self::charset_name( (string) $column['character_set'] );
				$collation       = self::charset_name( (string) $column['collation'] );
				$results_charset = in_array( $results_charset, array( '', 'binary' ), true ) ? $column_charset : self::charset_name( $results_charset );
				return array( 'CONVERT(CONVERT(UNHEX(%s) USING ' . $results_charset . ') USING ' . $column_charset . ') COLLATE ' . $collation, array( bin2hex( $text ) ) );
			case 'binary':
				return array( 'UNHEX(%s)', array( bin2hex( $text ) ) );
			default:
				return array( '%s', array( $text ) );
		}//end switch
	}

	/**
	 * A character set or collation name, checked before it goes into a query.
	 *
	 * @param string $name The name from information_schema or the session.
	 * @throws RuntimeException When it is not a plain name.
	 * @return string
	 */
	private static function charset_name( string $name ): string {
		if ( 1 !== preg_match( '/\A[a-z0-9_]{1,64}\z/', $name ) ) {
			throw new RuntimeException( 'a character set name has an unexpected shape' );
		}
		return $name;
	}

	/**
	 * Quotes an identifier for a prepare() template: `%` in a name would read as a placeholder, so it is doubled.
	 *
	 * @param string $name Unquoted identifier.
	 * @throws \InvalidArgumentException For a name Statement::quote_identifier() refuses.
	 * @return string
	 */
	private static function template_identifier( string $name ): string {
		return str_replace( '%', '%%', Statement::quote_identifier( $name ) );
	}
}
