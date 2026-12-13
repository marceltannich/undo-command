<?php
/**
 * The comparison of an existing journal table with its definition.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Compares the structure that information_schema reports for a journal table
 * with the definition in Journal_Schema::COLUMNS and Journal_Schema::KEYS.
 *
 * Pure functions without queries: Journal reads the rows and passes them in,
 * so that the comparison can be tested without a database.
 *
 * @since 1.0.0
 */
final class Journal_Structure {

	/**
	 * Compares an existing table with the definition of one journal table.
	 *
	 * Anything that changes how a write to the journal behaves is a
	 * difference: column EXTRA other than AUTO_INCREMENT on `id` (ON UPDATE,
	 * generated, invisible, expression defaults), CHECK constraints, foreign
	 * keys from or to the table, and triggers. Character set and collation
	 * are not compared, so a `text` column may also be `mediumtext` or
	 * `longtext`, which a conversion to utf8mb4 produces. Integer display
	 * widths are ignored: MariaDB reports `bigint(20) unsigned` where MySQL 8
	 * reports `bigint unsigned`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $journal_table   A key of Journal_Schema::COLUMNS and Journal_Schema::KEYS.
	 * @param array  $table_row       `table_type` and `engine` from information_schema.TABLES, and
	 *                                `is_mariadb` (true when the server is MariaDB, which writes
	 *                                column defaults differently).
	 * @param array  $column_rows     `column_name`, `column_type`, `is_nullable`, `column_default` and
	 *                                `extra` from information_schema.COLUMNS, in ordinal order.
	 * @param array  $index_rows      `index_name`, `non_unique`, `seq_in_index`, `column_name` and
	 *                                `sub_part` from information_schema.STATISTICS.
	 * @param array  $attachment_rows CHECK constraints, foreign keys and triggers, each with `kind`
	 *                                (`check`, `foreign key`, `referencing foreign key`, `trigger`),
	 *                                `name` and, for a referencing foreign key, `table`.
	 * @return string The first difference, or '' when the table matches.
	 */
	public static function difference( string $journal_table, array $table_row, array $column_rows, array $index_rows, array $attachment_rows = array() ): string {
		if ( 'BASE TABLE' !== $table_row['table_type'] ) {
			return 'it is a ' . strtolower( (string) $table_row['table_type'] );
		}
		if ( 0 !== strcasecmp( (string) $table_row['engine'], 'InnoDB' ) ) {
			return sprintf( 'engine is %s, expected InnoDB', (string) $table_row['engine'] );
		}

		$column_difference = self::column_difference( Journal_Schema::COLUMNS[ $journal_table ], $column_rows, ! empty( $table_row['is_mariadb'] ) );
		if ( '' !== $column_difference ) {
			return $column_difference;
		}

		$key_difference = self::key_difference( Journal_Schema::KEYS[ $journal_table ], $index_rows );
		if ( '' !== $key_difference ) {
			return $key_difference;
		}

		return self::attachment_difference( $attachment_rows );
	}

	/**
	 * The first difference between the expected and the existing columns.
	 *
	 * @param array[] $expected_columns Columns from Journal_Schema::COLUMNS.
	 * @param array[] $column_rows      Rows from information_schema.COLUMNS, in ordinal order.
	 * @param bool    $is_mariadb       Whether MariaDB reported the rows.
	 * @return string
	 */
	private static function column_difference( array $expected_columns, array $column_rows, bool $is_mariadb ): string {
		$existing_columns = array();
		foreach ( $column_rows as $column_row ) {
			$existing_columns[ (string) $column_row['column_name'] ] = $column_row;
		}

		foreach ( array_keys( $expected_columns ) as $column_name ) {
			if ( ! isset( $existing_columns[ $column_name ] ) ) {
				return 'missing column ' . $column_name;
			}
		}
		foreach ( array_keys( $existing_columns ) as $column_name ) {
			if ( ! isset( $expected_columns[ $column_name ] ) ) {
				return 'unexpected column ' . $column_name;
			}
		}

		$existing_positions = array_flip( array_keys( $existing_columns ) );
		$expected_position  = 0;
		foreach ( $expected_columns as $column_name => $expected_column ) {
			if ( $existing_positions[ $column_name ] !== $expected_position ) {
				return sprintf( 'column %s is in position %d, expected %d', $column_name, $existing_positions[ $column_name ] + 1, $expected_position + 1 );
			}
			++$expected_position;

			$difference = self::single_column_difference( $column_name, $expected_column, $existing_columns[ $column_name ], $is_mariadb );
			if ( '' !== $difference ) {
				return $difference;
			}
		}

		return '';
	}

	/**
	 * The first difference of one column: type, nullability, default, EXTRA.
	 *
	 * @param string $column_name     The column name.
	 * @param array  $expected_column The column from Journal_Schema::COLUMNS.
	 * @param array  $existing_column The row from information_schema.COLUMNS.
	 * @param bool   $is_mariadb      Whether MariaDB reported the row.
	 * @return string
	 */
	private static function single_column_difference( string $column_name, array $expected_column, array $existing_column, bool $is_mariadb ): string {
		list( $expected_type, $expected_nullable, $expected_default, $expected_auto_increment ) = $expected_column;

		$existing_type = preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', strtolower( (string) $existing_column['column_type'] ) );
		// Converting a table to utf8mb4 widens TEXT so that it still holds as
		// many characters; a wider text column stores everything `text` does.
		$widened_text = 'text' === $expected_type && in_array( $existing_type, array( 'mediumtext', 'longtext' ), true );
		if ( $expected_type !== $existing_type && ! $widened_text ) {
			return sprintf( 'column %s is %s, expected %s', $column_name, $existing_type, $expected_type );
		}

		$existing_nullable = 'YES' === $existing_column['is_nullable'];
		if ( $expected_nullable !== $existing_nullable ) {
			return $existing_nullable
				? sprintf( 'column %s allows NULL, expected NOT NULL', $column_name )
				: sprintf( 'column %s is NOT NULL, expected NULL', $column_name );
		}

		$existing_default = self::normalised_default( $existing_column['column_default'], $is_mariadb );
		if ( $expected_default !== $existing_default ) {
			return sprintf( 'column %s has %s, expected %s', $column_name, self::describe_default( $existing_default ), self::describe_default( $expected_default ) );
		}

		return self::extra_difference( $column_name, (string) $existing_column['extra'], $expected_auto_increment );
	}

	/**
	 * The first difference in a column's EXTRA: only AUTO_INCREMENT on `id` is allowed.
	 *
	 * @param string $column_name             The column name.
	 * @param string $extra                   EXTRA from information_schema.COLUMNS.
	 * @param bool   $expected_auto_increment Whether the column is AUTO_INCREMENT in the design.
	 * @return string
	 */
	private static function extra_difference( string $column_name, string $extra, bool $expected_auto_increment ): string {
		$existing_auto_increment = 1 === preg_match( '/\bauto_increment\b/i', $extra );
		if ( $expected_auto_increment !== $existing_auto_increment ) {
			return $expected_auto_increment
				? sprintf( 'column %s has no AUTO_INCREMENT', $column_name )
				: sprintf( 'column %s has AUTO_INCREMENT, expected none', $column_name );
		}

		$other_extra = trim( preg_replace( '/\s+/', ' ', preg_replace( '/\bauto_increment\b/i', '', $extra ) ) );
		if ( '' === $other_extra ) {
			return '';
		}
		// MySQL writes `on update CURRENT_TIMESTAMP`, MariaDB `on update current_timestamp()`.
		if ( 1 === preg_match( '/\bon update (\S+)/i', $other_extra, $on_update ) ) {
			return sprintf( 'column %s has ON UPDATE %s', $column_name, strtoupper( preg_replace( '/\(\)$/', '', $on_update[1] ) ) );
		}
		if ( 1 === preg_match( '/\b(virtual|stored|persistent) generated\b/i', $other_extra ) ) {
			return sprintf( 'column %s is generated', $column_name );
		}
		if ( 1 === preg_match( '/\binvisible\b/i', $other_extra ) ) {
			return sprintf( 'column %s is invisible', $column_name );
		}
		if ( 1 === preg_match( '/\bdefault_generated\b/i', $other_extra ) ) {
			return sprintf( 'column %s has an expression as its default', $column_name );
		}

		return sprintf( "column %s has EXTRA '%s'", $column_name, $other_extra );
	}

	/**
	 * A column default as one string, or null for none.
	 *
	 * MySQL returns SQL NULL for no default and the bare value otherwise, so a
	 * string default 'NULL' arrives as the text NULL. MariaDB writes no default
	 * as the text NULL and quotes string defaults (`''`, `'NULL'`).
	 *
	 * @param string|null $column_default COLUMN_DEFAULT from information_schema.
	 * @param bool        $is_mariadb     Whether MariaDB reported it.
	 * @return string|null
	 */
	private static function normalised_default( $column_default, bool $is_mariadb ) {
		if ( null === $column_default ) {
			return null;
		}
		$column_default = (string) $column_default;
		if ( ! $is_mariadb ) {
			return $column_default;
		}
		if ( 'NULL' === $column_default ) {
			return null;
		}
		if ( strlen( $column_default ) >= 2 && "'" === $column_default[0] && "'" === substr( $column_default, -1 ) ) {
			return str_replace( "''", "'", substr( $column_default, 1, -1 ) );
		}

		return $column_default;
	}

	/**
	 * Describes a default for a difference message.
	 *
	 * @param string|null $column_default A normalised default.
	 * @return string
	 */
	private static function describe_default( $column_default ): string {
		return null === $column_default ? 'no default' : "default '" . $column_default . "'";
	}

	/**
	 * Names the first CHECK constraint, foreign key or trigger.
	 *
	 * @param array[] $attachment_rows See difference().
	 * @return string
	 */
	private static function attachment_difference( array $attachment_rows ): string {
		foreach ( $attachment_rows as $attachment_row ) {
			switch ( $attachment_row['kind'] ) {
				case 'check':
					return 'it has a CHECK constraint ' . $attachment_row['name'];
				case 'foreign key':
					return 'it has a foreign key ' . $attachment_row['name'];
				case 'referencing foreign key':
					return sprintf( 'it is referenced by the foreign key %s of table %s', $attachment_row['name'], $attachment_row['table'] );
				case 'trigger':
					return 'it has a trigger ' . $attachment_row['name'];
				default:
					return sprintf( 'it has a %s %s', $attachment_row['kind'], $attachment_row['name'] );
			}
		}

		return '';
	}

	/**
	 * The first difference between the expected and the existing keys.
	 *
	 * @param array[] $expected_keys Keys from Journal_Schema::KEYS.
	 * @param array[] $index_rows    Rows from information_schema.STATISTICS.
	 * @return string
	 */
	private static function key_difference( array $expected_keys, array $index_rows ): string {
		usort(
			$index_rows,
			static function ( $first, $second ) {
				return array( (string) $first['index_name'], (int) $first['seq_in_index'] ) <=> array( (string) $second['index_name'], (int) $second['seq_in_index'] );
			}
		);

		$existing_keys = array();
		foreach ( $index_rows as $index_row ) {
			$key_name = (string) $index_row['index_name'];
			if ( ! isset( $existing_keys[ $key_name ] ) ) {
				$existing_keys[ $key_name ] = array( '0' === (string) $index_row['non_unique'], array() );
			}
			$key_column = (string) $index_row['column_name'];
			if ( null !== $index_row['sub_part'] ) {
				$key_column .= '(' . $index_row['sub_part'] . ')';
			}
			$existing_keys[ $key_name ][1][] = $key_column;
		}

		foreach ( $expected_keys as $key_name => $expected_key ) {
			$label = 'PRIMARY' === $key_name ? 'primary key' : 'key ' . $key_name;
			if ( ! isset( $existing_keys[ $key_name ] ) ) {
				return 'missing ' . $label;
			}
			list( $expected_unique, $expected_key_columns ) = $expected_key;
			list( $existing_unique, $existing_key_columns ) = $existing_keys[ $key_name ];
			if ( $expected_key_columns !== $existing_key_columns ) {
				return sprintf( '%s is (%s), expected (%s)', $label, implode( ', ', $existing_key_columns ), implode( ', ', $expected_key_columns ) );
			}
			if ( $expected_unique !== $existing_unique ) {
				return sprintf( '%s is %s, expected %s', $label, $existing_unique ? 'unique' : 'not unique', $expected_unique ? 'unique' : 'not unique' );
			}
		}
		foreach ( array_keys( $existing_keys ) as $key_name ) {
			if ( ! isset( $expected_keys[ $key_name ] ) ) {
				return 'unexpected key ' . $key_name;
			}
		}

		return '';
	}
}
