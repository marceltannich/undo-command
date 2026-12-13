<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Insert_Keys;
use Tannich\Undo_Command\Key_Queries;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The key of an insert and the read of an upsert, from the statement's
 * literals only (docs/design.md "Inserts" and "Upserts").
 */
final class Insert_Keys_Test extends TestCase {

	const SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

	private static function integer_column( $type = 'bigint', $unsigned = true, $auto_increment = false ) {
		return array(
			'kind'           => 'integer',
			'type'           => $type,
			'unsigned'       => $unsigned,
			'auto_increment' => $auto_increment,
			'max_length'     => null,
			'character_set'  => null,
			'collation'      => null,
			'invisible'      => false,
			'generated'      => false,
			'on_update'      => false,
		);
	}

	private static function varchar_column( $max_length = 191, $collation = 'utf8mb4_unicode_520_ci', $character_set = 'utf8mb4', $type = 'varchar' ) {
		return array(
			'kind'           => 'text',
			'type'           => $type,
			'unsigned'       => false,
			'auto_increment' => false,
			'max_length'     => $max_length,
			'character_set'  => $character_set,
			'collation'      => $collation,
			'invisible'      => false,
			'generated'      => false,
			'on_update'      => false,
		);
	}

	private static function details( array $columns, array $primary_key, array $unique_keys = array(), array $unique_key_prefixes = array() ) {
		return array(
			'name'                 => 'wp_example',
			'key'                  => 'wp_example',
			'temporary'            => false,
			'primary_key'          => $primary_key,
			'primary_key_prefixed' => false,
			'unique_keys'          => $unique_keys,
			'unique_key_prefixes'  => $unique_key_prefixes,
			'columns'              => $columns,
			'triggers'             => array(),
			'cascades'             => array(),
		);
	}

	private static function auto_id_table( $type = 'bigint', $unsigned = true ) {
		return self::details(
			array(
				'id' => self::integer_column( $type, $unsigned, true ),
				'v'  => self::varchar_column( 64 ),
			),
			array( 'id' )
		);
	}

	private static function plain_id_table( $type = 'bigint', $unsigned = true ) {
		return self::details(
			array(
				'id' => self::integer_column( $type, $unsigned ),
				'v'  => self::varchar_column( 64 ),
			),
			array( 'id' )
		);
	}

	private static function options_table() {
		return self::details(
			array(
				'option_id'    => self::integer_column( 'bigint', true, true ),
				'option_name'  => self::varchar_column( 191 ),
				'option_value' => array_merge( self::varchar_column( null ), array( 'type' => 'longtext' ) ),
				'autoload'     => self::varchar_column( 20 ),
			),
			array( 'option_id' ),
			array( array( 'option_name' ) )
		);
	}

	/**
	 * @dataProvider explicit_key_values
	 */
	public function test_an_explicit_key_value_is_taken_only_when_it_is_a_plain_integer_within_the_column( $type, $unsigned, $value, $expected ) {
		$key = Insert_Keys::insert_key( self::plain_id_table( $type, $unsigned ), array( 'id', 'v' ), array( $value, 'a' ), self::SQL_MODE );

		if ( null === $expected ) {
			$this->assertNull( $key );
			return;
		}
		$this->assertSame(
			array(
				'values'    => array( 'id' => $expected ),
				'generated' => null,
			),
			$key
		);
	}

	public function explicit_key_values() {
		return array(
			'42 unquoted or quoted'                   => array( 'bigint', true, '42', '42' ),
			'-1 in a signed column'                   => array( 'bigint', false, '-1', '-1' ),
			'-1 in an unsigned column'                => array( 'bigint', true, '-1', null ),
			'007, which the server prints as 7'       => array( 'bigint', true, '007', null ),
			'4.0, which the server rounds'            => array( 'bigint', true, '4.0', null ),
			'1e3, which the server reads as 1000'     => array( 'bigint', true, '1e3', null ),
			'an empty string, which becomes 0'        => array( 'bigint', true, '', null ),
			'-0'                                      => array( 'bigint', false, '-0', null ),
			'+5'                                      => array( 'bigint', false, '+5', null ),
			'a space before the digits'               => array( 'bigint', true, ' 5', null ),
			'127 in TINYINT'                          => array( 'tinyint', false, '127', '127' ),
			'128 in TINYINT, which the server clamps' => array( 'tinyint', false, '128', null ),
			'-128 in TINYINT'                         => array( 'tinyint', false, '-128', '-128' ),
			'-129 in TINYINT'                         => array( 'tinyint', false, '-129', null ),
			'255 in TINYINT UNSIGNED'                 => array( 'tinyint', true, '255', '255' ),
			'the largest BIGINT UNSIGNED'             => array( 'bigint', true, '18446744073709551615', '18446744073709551615' ),
			'one above the largest BIGINT UNSIGNED'   => array( 'bigint', true, '18446744073709551616', null ),
			'the smallest BIGINT'                     => array( 'bigint', false, '-9223372036854775808', '-9223372036854775808' ),
			'one below the smallest BIGINT'           => array( 'bigint', false, '-9223372036854775809', null ),
			'2^63 in a signed BIGINT'                 => array( 'bigint', false, '9223372036854775808', null ),
			'4294967295 in INT UNSIGNED'              => array( 'int', true, '4294967295', '4294967295' ),
			'4294967296 in INT UNSIGNED'              => array( 'int', true, '4294967296', null ),
			'NULL in a key column that is not filled' => array( 'bigint', true, null, null ),
		);
	}

	/**
	 * @dataProvider generated_key_values
	 */
	public function test_the_auto_increment_column_is_generated_when_left_out_null_or_zero_without_no_auto_value_on_zero( $columns, $values, $sql_mode, $expected ) {
		$this->assertSame( $expected, Insert_Keys::insert_key( self::auto_id_table(), $columns, $values, $sql_mode ) );
	}

	public function generated_key_values() {
		$generated = array(
			'values'    => array(),
			'generated' => 'id',
		);
		$zero      = array(
			'values'    => array( 'id' => '0' ),
			'generated' => null,
		);
		return array(
			'left out'                                  => array( array( 'v' ), array( 'a' ), self::SQL_MODE, $generated ),
			'NULL'                                      => array( array( 'id', 'v' ), array( null, 'a' ), self::SQL_MODE, $generated ),
			'0'                                         => array( array( 'id', 'v' ), array( '0', 'a' ), self::SQL_MODE, $generated ),
			'NULL with NO_AUTO_VALUE_ON_ZERO'           => array( array( 'id', 'v' ), array( null, 'a' ), self::SQL_MODE . ',NO_AUTO_VALUE_ON_ZERO', $generated ),
			'0 with NO_AUTO_VALUE_ON_ZERO is explicit'  => array( array( 'id', 'v' ), array( '0', 'a' ), self::SQL_MODE . ',NO_AUTO_VALUE_ON_ZERO', $zero ),
			'an explicit 1000 is taken from the values' => array(
				array( 'ID', 'v' ),
				array( '1000', 'a' ),
				self::SQL_MODE,
				array(
					'values'    => array( 'id' => '1000' ),
					'generated' => null,
				),
			),
			'00 is neither generated nor exact'         => array( array( 'id', 'v' ), array( '00', 'a' ), self::SQL_MODE, null ),
		);
	}

	public function test_a_key_column_left_out_that_is_not_auto_increment_gives_no_key() {
		$this->assertNull( Insert_Keys::insert_key( self::plain_id_table(), array( 'v' ), array( 'a' ), self::SQL_MODE ) );
	}

	public function test_a_primary_key_column_that_is_not_an_integer_gives_no_key() {
		$details = self::details( array( 'k' => self::varchar_column( 16 ) ), array( 'k' ) );

		$this->assertNull( Insert_Keys::insert_key( $details, array( 'k' ), array( '42' ), self::SQL_MODE ) );
	}

	public function test_a_composite_integer_key_takes_every_column_from_the_values() {
		$details = self::details(
			array(
				'object_id'        => self::integer_column( 'bigint', true ),
				'term_taxonomy_id' => self::integer_column( 'bigint', true ),
				'term_order'       => self::integer_column( 'int', false ),
			),
			array( 'object_id', 'term_taxonomy_id' )
		);

		$this->assertSame(
			array(
				'values'    => array(
					'object_id'        => '7',
					'term_taxonomy_id' => '3',
				),
				'generated' => null,
			),
			Insert_Keys::insert_key( $details, array( 'term_taxonomy_id', 'object_id', 'term_order' ), array( '3', '7', '0' ), self::SQL_MODE )
		);
	}

	public function test_the_generated_value_comes_from_the_insert_id_as_decimal_text_and_zero_gives_none() {
		$details = self::auto_id_table();
		$key     = Insert_Keys::insert_key( $details, array( 'v' ), array( 'a' ), self::SQL_MODE );

		$this->assertSame( array( 'id' => '18446744073709551615' ), Insert_Keys::inserted_key_values( $details, $key, '18446744073709551615' ) );
		$this->assertNull( Insert_Keys::inserted_key_values( $details, $key, '0' ) );
	}

	public function test_the_upsert_read_of_the_primary_key_only() {
		$database = new Fake_Database();
		$read     = Insert_Keys::upsert_where( $database, self::plain_id_table(), array( 'id', 'v' ), array( '42', 'a' ), 'utf8mb4', self::SQL_MODE );

		$this->assertSame(
			array(
				'refused' => false,
				'where'   => '(`id` = 42)',
			),
			$read
		);
		$this->assertSame(
			'SELECT `id`, (IFNULL(LENGTH(`id`), 0) + IFNULL(LENGTH(`v`), 0)) AS undo_command_row_bytes FROM `wp_example` WHERE ((`id` = 42)) ORDER BY `id` LIMIT 500',
			Key_Queries::key_page_query( $database, '`wp_example`', $read['where'], self::plain_id_table(), null, 'utf8mb4' )
		);
	}

	public function test_the_upsert_read_of_a_unique_varchar_only() {
		$read = Insert_Keys::upsert_where( new Fake_Database(), self::options_table(), array( 'option_name', 'option_value', 'autoload' ), array( 'blogname', 'x', 'on' ), 'utf8mb4', self::SQL_MODE );

		$this->assertSame(
			array(
				'refused' => false,
				'where'   => "(`option_name` = CONVERT(CONVERT(UNHEX('" . bin2hex( 'blogname' ) . "') USING utf8mb4) USING utf8mb4) COLLATE utf8mb4_unicode_520_ci)",
			),
			$read
		);
	}

	public function test_the_upsert_read_of_both_keys() {
		$read = Insert_Keys::upsert_where( new Fake_Database(), self::options_table(), array( 'option_id', 'option_name', 'option_value' ), array( '5', 'blogname', 'x' ), 'utf8mb4', self::SQL_MODE );

		$this->assertSame(
			"(`option_id` = 5) OR (`option_name` = CONVERT(CONVERT(UNHEX('" . bin2hex( 'blogname' ) . "') USING utf8mb4) USING utf8mb4) COLLATE utf8mb4_unicode_520_ci)",
			$read['where']
		);
	}

	public function test_a_key_with_a_null_value_is_left_out_of_the_upsert_read() {
		$details = self::details(
			array(
				'id'   => self::integer_column( 'bigint', true ),
				'slug' => self::varchar_column( 64 ),
			),
			array( 'id' ),
			array( array( 'slug' ) )
		);
		$read    = Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'id', 'slug' ), array( '9', null ), 'utf8mb4', self::SQL_MODE );

		$this->assertSame( '(`id` = 9)', $read['where'] );
	}

	public function test_no_key_left_means_no_upsert_read() {
		$read = Insert_Keys::upsert_where( new Fake_Database(), self::auto_id_table(), array( 'v' ), array( 'a' ), 'utf8mb4', self::SQL_MODE );

		$this->assertSame(
			array(
				'refused' => false,
				'where'   => null,
			),
			$read
		);
	}

	/**
	 * @dataProvider refused_upsert_keys
	 */
	public function test_an_upsert_key_the_read_cannot_compare_exactly_refuses_the_statement( $column, $value ) {
		$details = self::details(
			array(
				'id' => self::integer_column( 'bigint', true, true ),
				'k'  => $column,
			),
			array( 'id' ),
			array( array( 'k' ) )
		);

		$this->assertTrue( Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'k' ), array( $value ), 'utf8mb4', self::SQL_MODE )['refused'] );
	}

	public function refused_upsert_keys() {
		$other_type = static function ( $type, $kind ) {
			return array_merge(
				self::varchar_column( 16 ),
				array(
					'type' => $type,
					'kind' => $kind,
				)
			);
		};
		return array(
			'CHAR'                          => array( $other_type( 'char', 'text' ), 'a' ),
			'DECIMAL'                       => array( $other_type( 'decimal', 'decimal' ), '1.5' ),
			'DATE'                          => array( $other_type( 'date', 'temporal' ), '2026-01-01' ),
			'VARBINARY'                     => array( $other_type( 'varbinary', 'binary' ), 'a' ),
			'a VARCHAR value too long'      => array( self::varchar_column( 3 ), 'abcd' ),
			'a non-canonical integer'       => array( self::integer_column( 'int', false ), '007' ),
			'an integer out of range'       => array( self::integer_column( 'tinyint', false ), '300' ),
			'bytes not valid in the client' => array( self::varchar_column( 16 ), "\xC3\x28" ),
		);
	}

	public function test_a_varchar_value_is_measured_in_characters() {
		$details = self::details(
			array(
				'id' => self::integer_column( 'bigint', true, true ),
				'k'  => self::varchar_column( 3 ),
			),
			array( 'id' ),
			array( array( 'k' ) )
		);

		$this->assertFalse( Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'k' ), array( 'äöü' ), 'utf8mb4', self::SQL_MODE )['refused'] );
		$this->assertTrue( Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'k' ), array( 'äöüx' ), 'utf8mb4', self::SQL_MODE )['refused'] );
	}

	public function test_a_unique_key_with_a_column_missing_from_the_list_refuses_the_statement() {
		$details = self::details(
			array(
				'id' => self::integer_column( 'bigint', true, true ),
				'a'  => self::varchar_column( 16 ),
				'b'  => self::varchar_column( 16 ),
			),
			array( 'id' ),
			array( array( 'a', 'b' ) )
		);

		$this->assertTrue( Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'a' ), array( 'x' ), 'utf8mb4', self::SQL_MODE )['refused'] );
	}

	public function test_a_unique_key_on_a_column_prefix_refuses_the_statement() {
		$details = self::details(
			array(
				'id' => self::integer_column( 'bigint', true, true ),
				'a'  => self::varchar_column( 255 ),
			),
			array( 'id' ),
			array( array( 'a' ) ),
			array( true )
		);

		$this->assertTrue( Insert_Keys::upsert_where( new Fake_Database(), $details, array( 'a' ), array( 'x' ), 'utf8mb4', self::SQL_MODE )['refused'] );
	}
}
