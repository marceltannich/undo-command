<?php
/**
 * The keys of inserts and upserts, from their values.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Finds the primary key of the row an insert writes, and the condition that
 * reads the row an upsert may collide with, from the statement's literals.
 *
 * See docs/design.md "Inserts" and "Upserts". Static functions without
 * state, so that every rule can be tested without a database. A key is only
 * taken when it is known exactly as the server prints it, because `pk_json`
 * is compared byte for byte with the keys of later before-images. Neither
 * SQL LAST_INSERT_ID() nor wpdb's `insert_id` is used: a generated value
 * comes from mysqli_insert_id(), read when the statement is settled.
 *
 * @since 1.0.0
 */
final class Insert_Keys {

	/**
	 * The largest value of each integer type, signed and unsigned, as decimal text.
	 */
	private const INTEGER_MAXIMUMS = array(
		'tinyint'   => array( '127', '255' ),
		'smallint'  => array( '32767', '65535' ),
		'mediumint' => array( '8388607', '16777215' ),
		'int'       => array( '2147483647', '4294967295' ),
		'integer'   => array( '2147483647', '4294967295' ),
		'bigint'    => array( '9223372036854775807', '18446744073709551615' ),
	);

	/**
	 * A plain decimal integer as the server prints it: no leading zero, no plus sign, no `-0`.
	 */
	private const CANONICAL_INTEGER = '/\A(?:0|-?[1-9][0-9]*)\z/';

	/**
	 * Character sets whose names may go into a query, as both servers name them.
	 */
	private const CHARACTER_SET_NAME = '/\A[a-z0-9_]{1,64}\z/';

	/**
	 * The canonical text of an integer literal for a column, or null when the server could store another value.
	 *
	 * Only a plain decimal integer within the column's range: WordPress runs
	 * without strict mode, where the server rounds `4.0`, reads `1e3` as
	 * 1000, strips the zeros of `007` and clamps a value out of range.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $value  The value as Statement::get_values() returns it.
	 * @param array       $column The column's details.
	 * @return string|null
	 */
	public static function canonical_integer( $value, array $column ) {
		if ( null === $value || 1 !== preg_match( self::CANONICAL_INTEGER, $value ) ) {
			return null;
		}
		$type = isset( $column['type'] ) ? $column['type'] : '';
		if ( ! isset( self::INTEGER_MAXIMUMS[ $type ] ) ) {
			return null;
		}
		$unsigned = ! empty( $column['unsigned'] );
		$maximum  = self::INTEGER_MAXIMUMS[ $type ][ $unsigned ? 1 : 0 ];
		if ( '-' === $value[0] ) {
			// The smallest signed value is one more in magnitude than the largest.
			return ! $unsigned && self::compare_digits( substr( $value, 1 ), self::increment( $maximum ) ) <= 0 ? $value : null;
		}
		return self::compare_digits( $value, $maximum ) <= 0 ? $value : null;
	}

	/**
	 * The key of the row an insert writes, as far as its values tell it.
	 *
	 * Every primary key column must be an integer column. Its value is a
	 * canonical integer from the statement, or, for the table's
	 * AUTO_INCREMENT column, left out, `NULL`, or zero while `sql_mode` lacks
	 * NO_AUTO_VALUE_ON_ZERO: then the server generates it.
	 *
	 * @since 1.0.0
	 *
	 * @param array    $details  Table details from Table_Details::of().
	 * @param string[] $columns  The statement's column list.
	 * @param array    $values   The statement's values, in the order of the columns.
	 * @param string   $sql_mode The session's sql_mode.
	 * @return array|null `values` (key column => canonical text, for the columns the statement gives)
	 *                    and `generated` (the AUTO_INCREMENT key column the server fills, or null);
	 *                    null when the key cannot be known exactly.
	 */
	public static function insert_key( array $details, array $columns, array $values, string $sql_mode ) {
		$given     = self::values_by_column( $columns, $values );
		$key       = array();
		$generated = null;
		foreach ( $details['primary_key'] as $column_name ) {
			$column = isset( $details['columns'][ $column_name ] ) ? $details['columns'][ $column_name ] : null;
			if ( null === $column || 'integer' !== $column['kind'] || ! empty( $column['zerofill'] ) ) {
				// A ZEROFILL integer prints with leading zeros, unlike the value the statement gives.
				return null;
			}
			$lower_name = strtolower( $column_name );
			$is_given   = array_key_exists( $lower_name, $given );
			$value      = $is_given ? $given[ $lower_name ] : null;
			if ( ! empty( $column['auto_increment'] ) && self::generates( $is_given, $value, $sql_mode ) ) {
				$generated = $column_name;
				continue;
			}
			$canonical = $is_given ? self::canonical_integer( $value, $column ) : null;
			if ( null === $canonical ) {
				return null;
			}
			$key[ $column_name ] = $canonical;
		}

		return array(
			'values'    => $key,
			'generated' => $generated,
		);
	}

	/**
	 * The key values of the inserted row, once the generated value is known.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $details   Table details.
	 * @param array  $insert_key What insert_key() returned.
	 * @param string $insert_id mysqli_insert_id() as decimal text.
	 * @return array|null Key values by column in key order, or null when a generated value is missing.
	 */
	public static function inserted_key_values( array $details, array $insert_key, string $insert_id ) {
		$key_values = array();
		foreach ( $details['primary_key'] as $column_name ) {
			if ( $column_name === $insert_key['generated'] ) {
				if ( 1 !== preg_match( '/\A[1-9][0-9]*\z/', $insert_id ) ) {
					return null;
				}
				$key_values[ $column_name ] = $insert_id;
				continue;
			}
			$key_values[ $column_name ] = $insert_key['values'][ $column_name ];
		}
		return $key_values;
	}

	/**
	 * The `WHERE` that reads the row an upsert may collide with, built from its values.
	 *
	 * One condition per unique key, the primary key included, whose columns
	 * all appear in the column list, joined with OR. A key with a `NULL`
	 * value, or a primary key whose AUTO_INCREMENT column the server fills,
	 * cannot collide and is left out. Every value in a key that is read must
	 * compare exactly as the index compares it: integers as canonical
	 * numbers within range, `VARCHAR` as a string valid in the client's
	 * character set that fits the column, converted and collated as the
	 * column. Anything else, a unique key with a column missing from the
	 * list, and a key on a column prefix, refuses the statement.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb    $database       The connection, for prepare().
	 * @param array    $details        Table details.
	 * @param string[] $columns        The statement's column list.
	 * @param array    $values         The statement's values.
	 * @param string   $client_charset The session's character_set_client.
	 * @param string   $sql_mode       The session's sql_mode.
	 * @return array `refused` (bool) and `where` (the condition, or null when no key can collide).
	 */
	public static function upsert_where( $database, array $details, array $columns, array $values, string $client_charset, string $sql_mode ): array {
		$given      = self::values_by_column( $columns, $values );
		$conditions = array();
		$refused    = array(
			'refused' => true,
			'where'   => null,
		);
		$keys       = array( array( $details['primary_key'], ! empty( $details['primary_key_prefixed'] ), true ) );
		foreach ( $details['unique_keys'] as $index => $key_columns ) {
			$keys[] = array( $key_columns, ! empty( $details['unique_key_prefixes'][ $index ] ), false );
		}

		foreach ( $keys as $key ) {
			list( $key_columns, $prefixed, $is_primary ) = $key;
			if ( $prefixed ) {
				return $refused;
			}
			$template    = array();
			$arguments   = array();
			$can_collide = true;
			foreach ( $key_columns as $column_name ) {
				$column     = isset( $details['columns'][ $column_name ] ) ? $details['columns'][ $column_name ] : null;
				$lower_name = strtolower( $column_name );
				$is_given   = array_key_exists( $lower_name, $given );
				$value      = $is_given ? $given[ $lower_name ] : null;
				if ( null === $column ) {
					return $refused;
				}
				if ( $is_primary && ! empty( $column['auto_increment'] ) && self::generates( $is_given, $value, $sql_mode ) ) {
					// A value the server generates is new; the key cannot collide.
					$can_collide = false;
					break;
				}
				if ( ! $is_given ) {
					return $refused;
				}
				if ( null === $value ) {
					$can_collide = false;
					break;
				}
				$literal = self::key_literal( $column, $value, $client_charset );
				if ( null === $literal ) {
					return $refused;
				}
				$template[] = self::template_identifier( $column_name ) . ' = ' . $literal[0];
				$arguments  = array_merge( $arguments, $literal[1] );
			}//end foreach
			if ( $can_collide ) {
				$condition    = '(' . implode( ' AND ', $template ) . ')';
				$conditions[] = array() === $arguments ? str_replace( '%%', '%', $condition ) : $database->prepare( $condition, ...$arguments ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted by the helper, numbers checked digit by digit, strings as placeholders.
			}
		}//end foreach

		return array(
			'refused' => false,
			'where'   => array() === $conditions ? null : implode( ' OR ', $conditions ),
		);
	}

	/**
	 * Whether the server generates the value of an AUTO_INCREMENT column for this value.
	 *
	 * @param bool        $is_given Whether the statement names the column.
	 * @param string|null $value    The value.
	 * @param string      $sql_mode The session's sql_mode.
	 * @return bool
	 */
	private static function generates( bool $is_given, $value, string $sql_mode ): bool {
		if ( ! $is_given || null === $value ) {
			return true;
		}
		$modes = array_map( 'trim', explode( ',', strtoupper( $sql_mode ) ) );
		return '0' === $value && ! in_array( 'NO_AUTO_VALUE_ON_ZERO', $modes, true );
	}

	/**
	 * A value of a key the upsert read uses, as a template fragment and its arguments; null when it is not exact.
	 *
	 * @param array  $column         The column's details.
	 * @param string $value          The value.
	 * @param string $client_charset The session's character_set_client.
	 * @return array|null
	 */
	private static function key_literal( array $column, string $value, string $client_charset ) {
		if ( 'integer' === $column['kind'] ) {
			if ( ! empty( $column['zerofill'] ) ) {
				return null;
			}
			$canonical = self::canonical_integer( $value, $column );
			return null === $canonical ? null : array( $canonical, array() );
		}
		if ( ! isset( $column['type'] ) || 'varchar' !== $column['type'] || ! isset( $column['max_length'] ) ) {
			return null;
		}
		$client_charset = strtolower( $client_charset );
		$column_charset = (string) $column['character_set'];
		$collation      = (string) $column['collation'];
		foreach ( array( $client_charset, $column_charset, $collation ) as $name ) {
			if ( 1 !== preg_match( self::CHARACTER_SET_NAME, $name ) ) {
				return null;
			}
		}
		$length = self::character_count( $value, $client_charset );
		if ( null === $length || $length > (int) $column['max_length'] ) {
			// Without strict mode the server would cut the value, and the read would miss the row it collides with.
			return null;
		}
		return array( 'CONVERT(CONVERT(UNHEX(%s) USING ' . $client_charset . ') USING ' . $column_charset . ') COLLATE ' . $collation, array( bin2hex( $value ) ) );
	}

	/**
	 * The number of characters of bytes in a client character set, or null when they are not valid in it.
	 *
	 * @param string $value   The bytes.
	 * @param string $charset The character set.
	 * @return int|null
	 */
	private static function character_count( string $value, string $charset ) {
		switch ( $charset ) {
			case 'utf8mb4':
			case 'utf8mb3':
			case 'utf8':
				if ( 1 !== preg_match( '//u', $value ) || ( 'utf8mb4' !== $charset && 1 === preg_match( '/[\xF0-\xF4]/', $value ) ) ) {
					return null;
				}
				// Every byte that does not continue a character starts one.
				return strlen( $value ) - (int) preg_match_all( '/[\x80-\xBF]/', $value );
			case 'latin1':
				return strlen( $value );
			case 'ascii':
				return 1 === preg_match( '/[\x80-\xFF]/', $value ) ? null : strlen( $value );
			default:
				return null;
		}
	}

	/**
	 * The statement's values keyed by lower-case column name; a column named twice is ambiguous and left out.
	 *
	 * @param string[] $columns The column list.
	 * @param array    $values  The values.
	 * @return array
	 */
	private static function values_by_column( array $columns, array $values ): array {
		$by_column = array();
		$repeated  = array();
		foreach ( $columns as $index => $column_name ) {
			$lower_name = strtolower( $column_name );
			if ( array_key_exists( $lower_name, $by_column ) ) {
				$repeated[ $lower_name ] = true;
			}
			$by_column[ $lower_name ] = array_key_exists( $index, $values ) ? $values[ $index ] : null;
		}
		return array_diff_key( $by_column, $repeated );
	}

	/**
	 * Compares two strings of decimal digits without leading zeros: -1, 0 or 1.
	 *
	 * @param string $first  Digits.
	 * @param string $second Digits.
	 * @return int
	 */
	private static function compare_digits( string $first, string $second ): int {
		if ( strlen( $first ) !== strlen( $second ) ) {
			return strlen( $first ) < strlen( $second ) ? -1 : 1;
		}
		return strcmp( $first, $second ) <=> 0;
	}

	/**
	 * A string of decimal digits plus one.
	 *
	 * @param string $digits Digits.
	 * @return string
	 */
	private static function increment( string $digits ): string {
		$position = strlen( $digits ) - 1;
		while ( $position >= 0 && '9' === $digits[ $position ] ) {
			$digits[ $position ] = '0';
			--$position;
		}
		return $position < 0 ? '1' . $digits : substr_replace( $digits, (string) ( (int) $digits[ $position ] + 1 ), $position, 1 );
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
