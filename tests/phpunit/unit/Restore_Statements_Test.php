<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Restore_Statements;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The exact SQL a restore sends: values binary safe, generated columns never assigned.
 */
final class Restore_Statements_Test extends TestCase {

	private static function column( $kind, array $flags = array() ) {
		return array_merge(
			array(
				'kind'          => $kind,
				'type'          => 'integer' === $kind ? 'bigint' : 'longtext',
				'character_set' => 'text' === $kind ? 'utf8mb4' : null,
				'collation'     => 'text' === $kind ? 'utf8mb4_unicode_520_ci' : null,
				'invisible'     => false,
				'generated'     => false,
				'on_update'     => false,
			),
			$flags
		);
	}

	private static function options_details() {
		return array(
			'name'        => 'wp_options',
			'key'         => 'wp_options',
			'temporary'   => false,
			'primary_key' => array( 'option_id' ),
			'unique_keys' => array(),
			'columns'     => array(
				'option_id'    => self::column( 'integer' ),
				'option_name'  => self::column( 'text' ),
				'option_value' => self::column( 'text' ),
				'autoload'     => self::column( 'text' ),
				'name_length'  => self::column( 'integer', array( 'generated' => true ) ),
			),
			'triggers'    => array(),
			'cascades'    => array(),
		);
	}

	private static function before_row() {
		return array(
			'option_id'    => '7',
			'option_name'  => 'blogname',
			'option_value' => "100% 'quoted' \\ value",
			'autoload'     => null,
			'name_length'  => '8',
		);
	}

	public function test_an_update_sets_every_stored_column_but_the_key_and_generated_ones_from_hex() {
		$sql = Restore_Statements::update( new Fake_Database(), '`wp_options`', self::options_details(), self::before_row(), 'utf8mb4' );

		$this->assertSame(
			"UPDATE `wp_options` SET `option_name` = CONVERT(UNHEX('" . bin2hex( 'blogname' ) . "') USING utf8mb4), `option_value` = CONVERT(UNHEX('" . bin2hex( "100% 'quoted' \\ value" ) . "') USING utf8mb4), `autoload` = NULL WHERE `option_id` IN (7)",
			$sql
		);
	}

	public function test_an_insert_writes_every_stored_column_but_generated_ones() {
		$sql = Restore_Statements::insert( new Fake_Database(), '`wp_options`', self::options_details(), self::before_row() );

		$this->assertSame(
			"INSERT INTO `wp_options` (`option_id`, `option_name`, `option_value`, `autoload`) VALUES (CONVERT(UNHEX('37') USING utf8mb4), CONVERT(UNHEX('" . bin2hex( 'blogname' ) . "') USING utf8mb4), CONVERT(UNHEX('" . bin2hex( "100% 'quoted' \\ value" ) . "') USING utf8mb4), NULL)",
			$sql
		);
	}

	public function test_a_value_that_is_not_utf8_is_sent_as_its_bytes() {
		$row                 = self::before_row();
		$row['option_value'] = "\xff\xfe\x00binary";

		$sql = Restore_Statements::update( new Fake_Database(), '`wp_options`', self::options_details(), $row, 'utf8mb4' );

		$this->assertStringContainsString( "`option_value` = UNHEX('fffe0062696e617279')", $sql );
	}

	public function test_a_delete_finds_the_row_by_its_key() {
		$sql = Restore_Statements::delete( new Fake_Database(), '`wp_options`', self::options_details(), array( 'option_id' => '7' ), 'utf8mb4' );

		$this->assertSame( 'DELETE FROM `wp_options` WHERE `option_id` IN (7)', $sql );
	}

	public function test_an_update_of_a_table_with_only_key_columns_sends_nothing() {
		$details            = self::options_details();
		$details['columns'] = array( 'option_id' => self::column( 'integer' ) );

		$this->assertSame( '', Restore_Statements::update( new Fake_Database(), '`wp_options`', $details, array( 'option_id' => '7' ), 'utf8mb4' ) );
	}

	public function test_the_counted_bytes_equal_the_length_of_the_statement() {
		$database = new Fake_Database();
		$row      = self::before_row();
		$details  = self::options_details();

		$this->assertSame( strlen( Restore_Statements::update( $database, '`wp_options`', $details, $row, 'utf8mb4' ) ), Restore_Statements::update_bytes( $database, '`wp_options`', $details, $row, 'utf8mb4' ) );
		$this->assertSame( strlen( Restore_Statements::insert( $database, '`wp_options`', $details, $row ) ), Restore_Statements::insert_bytes( '`wp_options`', $details, $row ) );
	}

	private static function bits_details() {
		$details            = self::options_details();
		$details['columns'] = array(
			'option_id' => self::column( 'integer' ),
			'flags'     => self::column( 'other', array( 'type' => 'bit' ) ),
			'one'       => self::column( 'other', array( 'type' => 'bit' ) ),
		);
		return $details;
	}

	public function test_bit_values_are_written_as_numbers_not_as_the_bytes_of_their_digits() {
		$row = array(
			'option_id' => '7',
			'flags'     => '341',
			'one'       => '0',
		);

		$this->assertSame( 'UPDATE `wp_options` SET `flags` = 341, `one` = 0 WHERE `option_id` IN (7)', Restore_Statements::update( new Fake_Database(), '`wp_options`', self::bits_details(), $row, 'utf8mb4' ) );
		$this->assertSame( "INSERT INTO `wp_options` (`option_id`, `flags`, `one`) VALUES (CONVERT(UNHEX('37') USING utf8mb4), 341, 0)", Restore_Statements::insert( new Fake_Database(), '`wp_options`', self::bits_details(), $row ) );
		$this->assertSame( strlen( Restore_Statements::insert( new Fake_Database(), '`wp_options`', self::bits_details(), $row ) ), Restore_Statements::insert_bytes( '`wp_options`', self::bits_details(), $row ) );
	}

	public function test_a_bit_value_that_is_not_a_number_is_refused() {
		$this->expectException( \RuntimeException::class );

		Restore_Statements::value_literal( "1' OR '1", array( 'type' => 'bit' ) );
	}
}
