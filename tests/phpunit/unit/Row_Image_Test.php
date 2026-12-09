<?php

namespace Tannich\Undo_Command\Tests\Unit;

use RuntimeException;
use Tannich\Undo_Command\Row_Image;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The encodings of before_data, pk_json and the after-hash, with fixed vectors.
 */
final class Row_Image_Test extends TestCase {

	// The after-hash.

	public function test_the_hashed_text_sorts_columns_byte_by_byte_and_tells_null_from_empty() {
		$row = array(
			'b' => 'x',
			'a' => null,
			'c' => '',
		);

		$this->assertSame( '1:aN1:bS1:x1:cS0:', Row_Image::hashed_text( $row ) );
		$this->assertSame( 'afd3dfac3ec1491ff43cb7dc5c8c76b7bc127c86', bin2hex( Row_Image::after_hash( $row ) ) );
	}

	public function test_the_after_hash_is_the_sha1_of_the_hashed_text_for_binary_values_and_driver_numbers() {
		$row = array(
			'z' => "\x00\xff\xc3",
			'n' => 7,
			'f' => 0.1,
			'e' => '',
		);

		$this->assertSame( bin2hex( sha1( Row_Image::hashed_text( $row ), true ) ), bin2hex( Row_Image::after_hash( $row ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_after_hash_of_a_wide_row_takes_no_copy_of_its_values() {
		$row = array(
			'id' => '1',
			'v'  => str_repeat( 'a', 8388608 ),
		);
		gc_collect_cycles();
		$before = memory_get_usage();
		$hash   = Row_Image::after_hash( $row );

		$this->assertSame( 20, strlen( $hash ) );
		$this->assertLessThan( 1048576, memory_get_peak_usage() - $before, 'Hashing an 8 MB row took a copy of it.' );
	}

	public function test_the_after_hash_does_not_depend_on_column_order() {
		$this->assertSame(
			Row_Image::after_hash(
				array(
					'ID'      => '42',
					'content' => 'été',
				)
			),
			Row_Image::after_hash(
				array(
					'content' => 'été',
					'ID'      => '42',
				)
			)
		);
		$this->assertSame(
			'592850b579edf680f23b153c41e4217c23911c74',
			bin2hex(
				Row_Image::after_hash(
					array(
						'content' => 'été',
						'ID'      => '42',
					)
				)
			)
		);
	}

	public function test_upper_case_column_names_sort_before_lower_case_ones() {
		$this->assertSame(
			'1:BS1:21:aS1:1',
			Row_Image::hashed_text(
				array(
					'a' => '1',
					'B' => '2',
				)
			)
		);
	}

	public function test_binary_bytes_are_hashed_as_they_are_with_their_byte_length() {
		$this->assertSame( "3:binS3:\x00\xff\x80", Row_Image::hashed_text( array( 'bin' => "\x00\xff\x80" ) ) );
	}

	public function test_integers_and_floats_from_a_driver_option_are_hashed_in_decimal_and_with_seventeen_digits() {
		$this->assertSame(
			'1:fS19:0.100000000000000011:iS2:421:nS2:-2',
			Row_Image::hashed_text(
				array(
					'i' => 42,
					'f' => 0.1,
					'n' => -2.0,
				)
			)
		);
		$this->assertSame(
			Row_Image::after_hash( array( 'i' => '42' ) ),
			Row_Image::after_hash( array( 'i' => 42 ) )
		);
	}

	public function test_a_changed_column_changes_the_hash() {
		$this->assertNotSame(
			Row_Image::after_hash( array( 'a' => '' ) ),
			Row_Image::after_hash( array( 'a' => null ) )
		);
		$this->assertNotSame(
			Row_Image::after_hash( array( 'a' => 'x' ) ),
			Row_Image::after_hash( array( 'a' => 'y' ) )
		);
	}

	// before_data and pk_json.

	public function test_before_data_is_compressed_json_in_server_column_order() {
		$before_data = Row_Image::before_data(
			array(
				'option_id'    => '7',
				'option_name'  => 'blogname',
				'option_value' => 'A "quoted" /path/ été',
				'autoload'     => null,
			)
		);

		$this->assertSame( '{"option_id":"7","option_name":"blogname","option_value":"A \"quoted\" /path/ été","autoload":null}', gzinflate( $before_data ) );
	}

	public function test_bytes_that_are_not_utf8_are_stored_as_base64_and_decode_to_the_same_bytes() {
		$row = array(
			'binary'  => "\x00\x01\xfe\xff",
			'invalid' => "caf\xe9",
			'text'    => 'café',
		);

		$before_data = Row_Image::before_data( $row );

		$this->assertSame( '{"binary":{"base64":"AAH+/w=="},"invalid":{"base64":"Y2Fm6Q=="},"text":"café"}', gzinflate( $before_data ) );
		$this->assertSame( $row, Row_Image::decode_before_data( $before_data ) );
	}

	public function test_null_and_the_empty_string_stay_apart() {
		$row = array(
			'a' => null,
			'b' => '',
		);

		$this->assertSame( $row, Row_Image::decode_before_data( Row_Image::before_data( $row ) ) );
	}

	public function test_a_one_megabyte_value_survives() {
		$row = array(
			'ID'    => '1',
			'value' => str_repeat( "ab\x00\xffé", 209716 ),
		);

		$this->assertSame( $row, Row_Image::decode_before_data( Row_Image::before_data( $row ) ) );
	}

	public function test_integers_and_floats_from_a_driver_option_are_stored_as_in_the_after_hash() {
		$this->assertSame(
			'{"i":"42","f":"0.10000000000000001"}',
			gzinflate(
				Row_Image::before_data(
					array(
						'i' => 42,
						'f' => 0.1,
					)
				)
			)
		);
	}

	public function test_columns_named_like_list_indexes_stay_an_object() {
		$this->assertSame( '{"0":"a","1":"b"}', gzinflate( Row_Image::before_data( array( 'a', 'b' ) ) ) );
	}

	public function test_pk_json_holds_the_strings_the_server_returns_in_key_order() {
		$row = array(
			'key_name' => 'k',
			'post_id'  => '5',
			'ID'       => '42',
		);

		$this->assertSame( '{"ID":"42"}', Row_Image::pk_json( $row, array( 'ID' ) ) );
		$this->assertSame( '{"post_id":"5","key_name":"k"}', Row_Image::pk_json( $row, array( 'post_id', 'key_name' ) ) );
		$this->assertSame(
			array(
				'post_id'  => '5',
				'key_name' => 'k',
			),
			Row_Image::pk_values( '{"post_id":"5","key_name":"k"}' )
		);
	}

	public function test_a_binary_key_is_base64_in_pk_json() {
		$this->assertSame( '{"k":{"base64":"/w=="}}', Row_Image::pk_json( array( 'k' => "\xff" ), array( 'k' ) ) );
		$this->assertSame( array( 'k' => "\xff" ), Row_Image::pk_values( '{"k":{"base64":"/w=="}}' ) );
	}

	public function test_a_missing_key_column_fails_instead_of_giving_a_wrong_key() {
		$this->expectException( RuntimeException::class );

		Row_Image::pk_json( array( 'a' => '1' ), array( 'ID' ) );
	}

	public function test_a_column_name_that_json_cannot_encode_fails_instead_of_giving_a_wrong_row() {
		$this->expectException( RuntimeException::class );

		Row_Image::before_data( array( "bad\xff" => '1' ) );
	}

	public function test_the_encoding_cost_of_control_bytes_is_six_times_their_length_and_of_plain_text_about_once() {
		$megabyte = 1048576;

		$control_cost = Row_Image::encoding_bytes( array( 'v' => str_repeat( "\x01", $megabyte ) ) );
		$plain_cost   = Row_Image::encoding_bytes( array( 'v' => str_repeat( 'x', $megabyte ) ) );

		$this->assertGreaterThanOrEqual( 3 * 6 * $megabyte, $control_cost );
		$this->assertLessThan( 4 * $megabyte, $plain_cost );
	}

	public function test_the_encoding_cost_covers_the_real_json_text_of_every_kind_of_value() {
		$row = array(
			'quotes'    => str_repeat( '"\\', 1000 ),
			'controls'  => str_repeat( "\x00\x1f\n\t", 1000 ),
			'separator' => str_repeat( "\u{2028}\u{2029}", 1000 ),
			'binary'    => str_repeat( "\xff\xfe", 1000 ),
			'null'      => null,
			'number'    => 42,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The flags Row_Image uses.
		$json = json_encode(
			array_map( array( Row_Image::class, 'json_value' ), $row ),
			JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		$this->assertGreaterThanOrEqual( 3 * strlen( $json ), Row_Image::encoding_bytes( $row ) );
	}
}
