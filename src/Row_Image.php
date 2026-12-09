<?php
/**
 * How a row is stored in the journal and how its after-image is hashed.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * The encodings of docs/design.md "Before-images" and "The after-hash".
 *
 * `before_data` is the gzdeflate()d JSON object of the row, columns in the
 * order the server returned them. A value is JSON null for SQL NULL, a
 * string when it is valid UTF-8, and `{"base64": ...}` otherwise, so that
 * every byte survives. Integers and floats from a driver option are written
 * as in the after-hash. `pk_json` uses the same values. Every function is
 * binary safe.
 *
 * @since 1.0.0
 */
final class Row_Image {

	/**
	 * Bytes the journal's `pk_json` column holds.
	 *
	 * @since 1.0.0
	 */
	const PK_JSON_BYTES = 255;

	/**
	 * Flags for every JSON the journal stores: an object also for columns
	 * named like list indexes, text as it is, so that `pk_json` stays short.
	 */
	private const JSON_FLAGS = JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/**
	 * Memory that encoding a row takes whatever it holds: zlib's state in gzdeflate() and PHP's working memory.
	 */
	private const ENCODING_FIXED_BYTES = 524288;

	/**
	 * Memory that encoding takes for each value besides its text: the array of encoded values and json_encode()'s work.
	 */
	private const ENCODING_BYTES_PER_VALUE = 400;

	/**
	 * A column value as text, the way the after-hash and the JSON write it.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value A value as wpdb returned it: string, null, or int and float from a driver option.
	 * @return string|null Null for SQL NULL.
	 */
	public static function value_text( $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return sprintf( '%.17g', $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		return (string) $value;
	}

	/**
	 * The JSON value of a column: null, the text when it is valid UTF-8, or `{"base64": ...}`.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value A value as wpdb returned it.
	 * @return string|array|null
	 */
	public static function json_value( $value ) {
		$text = self::value_text( $value );
		if ( null === $text || self::is_utf8( $text ) ) {
			return $text;
		}

		return array( 'base64' => base64_encode( $text ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps bytes that are not UTF-8 intact in JSON.
	}

	/**
	 * The compressed `before_data` of a row.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row The row as wpdb returned it with ARRAY_A, columns in server order.
	 * @throws RuntimeException When the row cannot be encoded or compressed; never returns a wrong row.
	 * @return string
	 */
	public static function before_data( array $row ): string {
		$compressed = gzdeflate( self::json( $row ) );
		if ( false === $compressed ) {
			throw new RuntimeException( 'a row could not be compressed' );
		}

		return $compressed;
	}

	/**
	 * How much memory before_data() may need for a row at its peak, in bytes, without encoding it.
	 *
	 * JSON escapes a control byte as six bytes, base64 makes four bytes of
	 * three, and the JSON text exists up to three times at once: while it
	 * grows, and next to its compressed copy, which can be as long as the
	 * text when the data does not compress. Each byte is counted by its
	 * escaped length, so that ordinary text is not counted six times. A fixed
	 * part covers zlib's state, and each value adds a fixed cost.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row The row as wpdb returned it.
	 * @return int
	 */
	public static function encoding_bytes( array $row ): int {
		$base64_bytes = 0;
		$json_bytes   = 2;
		foreach ( $row as $column_name => $value ) {
			$json_bytes += 2 + self::json_text_bytes( (string) $column_name );
			$text        = self::value_text( $value );
			if ( null === $text ) {
				$json_bytes += 4;
			} elseif ( self::is_utf8( $text ) ) {
				$json_bytes += self::json_text_bytes( $text );
			} else {
				$encoded_bytes = 4 * intdiv( strlen( $text ) + 2, 3 );
				$base64_bytes += $encoded_bytes;
				$json_bytes   += $encoded_bytes + 14;
			}
		}

		return 2 * $base64_bytes + 3 * $json_bytes + self::ENCODING_FIXED_BYTES + self::ENCODING_BYTES_PER_VALUE * count( $row );
	}

	/**
	 * The `pk_json` of a row, such as `{"ID":"42"}`.
	 *
	 * @since 1.0.0
	 *
	 * @param array    $row                 The row as wpdb returned it.
	 * @param string[] $primary_key_columns The primary key columns in key order, as the server names them.
	 * @throws RuntimeException When a key column is missing from the row or the key cannot be encoded.
	 * @return string
	 */
	public static function pk_json( array $row, array $primary_key_columns ): string {
		$key = array();
		foreach ( $primary_key_columns as $column_name ) {
			if ( ! array_key_exists( $column_name, $row ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
				throw new RuntimeException( sprintf( 'the primary key column %s is missing from the row', $column_name ) );
			}
			$key[ $column_name ] = $row[ $column_name ];
		}

		return self::json( $key );
	}

	/**
	 * The values of a `pk_json`, as bytes, keyed by column.
	 *
	 * @since 1.0.0
	 *
	 * @param string $pk_json A `pk_json` written by pk_json().
	 * @throws RuntimeException When the text is not such a key.
	 * @return array
	 */
	public static function pk_values( string $pk_json ): array {
		return self::decode_values( $pk_json );
	}

	/**
	 * The row stored in a `before_data`, values as bytes or null, columns in stored order.
	 *
	 * @since 1.0.0
	 *
	 * @param string $before_data A `before_data` written by before_data().
	 * @throws RuntimeException When it cannot be decoded.
	 * @return array
	 */
	public static function decode_before_data( string $before_data ): array {
		$json = gzinflate( $before_data );
		if ( false === $json ) {
			throw new RuntimeException( 'a before-image could not be decompressed' );
		}

		return self::decode_values( $json );
	}

	/**
	 * The after-hash of a row: SHA-1, 20 raw bytes, independent of column order and PHP version.
	 *
	 * Columns sorted by name byte by byte; each adds `<length of name>:<name>`,
	 * then `N` for SQL NULL or `S<length of value>:<value>`. Lengths in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row The row as wpdb returned it.
	 * @return string
	 */
	public static function after_hash( array $row ): string {
		// Column by column, so that a wide row is never copied into one text.
		$context = hash_init( 'sha1' );
		foreach ( self::sorted_column_names( $row ) as $column_name ) {
			$value_text = self::value_text( $row[ $column_name ] );
			hash_update( $context, strlen( $column_name ) . ':' . $column_name . ( null === $value_text ? 'N' : 'S' . strlen( $value_text ) . ':' ) );
			if ( null !== $value_text ) {
				hash_update( $context, $value_text );
			}
		}
		return hash_final( $context, true );
	}

	/**
	 * The text the after-hash is taken of.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row The row as wpdb returned it.
	 * @return string
	 */
	public static function hashed_text( array $row ): string {
		$hashed_text = '';
		foreach ( self::sorted_column_names( $row ) as $column_name ) {
			$hashed_text .= strlen( $column_name ) . ':' . $column_name;
			$value_text   = self::value_text( $row[ $column_name ] );
			$hashed_text .= null === $value_text ? 'N' : 'S' . strlen( $value_text ) . ':' . $value_text;
		}

		return $hashed_text;
	}

	/**
	 * The column names of a row, sorted byte by byte.
	 *
	 * @param array $row The row.
	 * @return string[]
	 */
	private static function sorted_column_names( array $row ): array {
		$column_names = array_map( 'strval', array_keys( $row ) );
		usort( $column_names, 'strcmp' );
		return $column_names;
	}

	/**
	 * The JSON object of a row or key.
	 *
	 * @param array $values Values keyed by column, in order.
	 * @throws RuntimeException When JSON fails, for example on a column name that is not UTF-8.
	 * @return string
	 */
	private static function json( array $values ): string {
		$encoded = array();
		foreach ( $values as $column_name => $value ) {
			$encoded[ $column_name ] = self::json_value( $value );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exact flags matter; wp_json_encode() may change the text on a failure.
		$json = json_encode( $encoded, self::JSON_FLAGS );
		if ( false === $json ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( 'a row could not be encoded as JSON: ' . json_last_error_msg() );
		}

		return $json;
	}

	/**
	 * Decodes a JSON object of values written by json().
	 *
	 * @param string $json The JSON.
	 * @throws RuntimeException When it is not such an object.
	 * @return array
	 */
	private static function decode_values( string $json ): array {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'a stored row is not a JSON object' );
		}

		$values = array();
		foreach ( $decoded as $column_name => $value ) {
			if ( is_array( $value ) ) {
				if ( ! isset( $value['base64'] ) || ! is_string( $value['base64'] ) ) {
					throw new RuntimeException( 'a stored value has an unknown shape' );
				}
				$value = base64_decode( $value['base64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reverses json_value().
				if ( false === $value ) {
					throw new RuntimeException( 'a stored value is not valid base64' );
				}
			}
			$values[ (string) $column_name ] = $value;
		}

		return $values;
	}

	/**
	 * The length of a UTF-8 string as a JSON string with the journal's flags, at most.
	 *
	 * Quotes and backslashes take two bytes, \b, \t, \n, \f and \r two, other
	 * control bytes six. U+2028 and U+2029 are escaped as six bytes; every
	 * byte 0xE2 is counted as if it started one of them.
	 *
	 * @param string $text Valid UTF-8.
	 * @return int
	 */
	private static function json_text_bytes( string $text ): int {
		$bytes = strlen( $text ) + 2;
		if ( '' === $text ) {
			return $bytes;
		}
		foreach ( count_chars( $text, 1 ) as $byte => $count ) {
			if ( $byte < 0x20 ) {
				$bytes += ( in_array( $byte, array( 0x08, 0x09, 0x0A, 0x0C, 0x0D ), true ) ? 1 : 5 ) * $count;
			} elseif ( 0x22 === $byte || 0x5C === $byte ) {
				$bytes += $count;
			} elseif ( 0xE2 === $byte ) {
				$bytes += 3 * $count;
			}
		}
		return $bytes;
	}

	/**
	 * Whether bytes are valid UTF-8.
	 *
	 * @param string $text The bytes.
	 * @return bool
	 */
	private static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}
