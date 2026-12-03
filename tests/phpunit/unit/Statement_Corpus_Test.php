<?php

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads local corpus files.

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Runs every statement in tests/corpus/statements/ through Statement::parse()
 * and compares the result with the .expected.json next to it.
 *
 * Fields that an .expected.json leaves out must have their empty value:
 * table, where and transaction null, set_columns, columns and values empty.
 */
final class Statement_Corpus_Test extends TestCase {

	const KNOWN_FIELDS = array( 'source', 'class', 'table', 'where', 'set_columns', 'columns', 'values', 'transaction', 'reasons' );

	private static function corpus_directory() {
		return dirname( __DIR__, 2 ) . '/corpus/statements';
	}

	public static function corpus_statements() {
		$cases = array();
		foreach ( glob( self::corpus_directory() . '/*.sql' ) as $sql_file ) {
			$name           = basename( $sql_file, '.sql' );
			$cases[ $name ] = array( $sql_file, self::corpus_directory() . "/$name.expected.json" );
		}
		ksort( $cases );
		return $cases;
	}

	public function test_corpus_is_not_empty() {
		$this->assertGreaterThanOrEqual( 50, count( self::corpus_statements() ) );
	}

	public function test_every_statement_has_an_expectation_and_every_expectation_a_statement() {
		$statements   = array_map(
			static function ( $path ) {
				return basename( $path, '.sql' );
			},
			glob( self::corpus_directory() . '/*.sql' )
		);
		$expectations = array_map(
			static function ( $path ) {
				return basename( $path, '.expected.json' );
			},
			glob( self::corpus_directory() . '/*.expected.json' )
		);

		$this->assertSame( array(), array_values( array_diff( $statements, $expectations ) ), '.sql files without .expected.json' );
		$this->assertSame( array(), array_values( array_diff( $expectations, $statements ) ), '.expected.json files without .sql' );

		$other_files = array_diff( scandir( self::corpus_directory() ), array( '.', '..' ) );
		$other_files = array_filter(
			$other_files,
			static function ( $file ) {
				return '.sql' !== substr( $file, -4 ) && '.expected.json' !== substr( $file, -14 );
			}
		);
		$this->assertSame( array(), array_values( $other_files ), 'Files in the corpus that are neither .sql nor .expected.json' );
	}

	/**
	 * @dataProvider corpus_statements
	 */
	public function test_statement_matches_its_expectation( $sql_file, $expected_file ) {
		$this->assertFileExists( $expected_file );

		$expected = json_decode( file_get_contents( $expected_file ), true );
		$this->assertIsArray( $expected, "$expected_file is not valid JSON" );
		$this->assertSame( array(), array_values( array_diff( array_keys( $expected ), self::KNOWN_FIELDS ) ), "Unknown fields in $expected_file" );
		$this->assertArrayHasKey( 'source', $expected, "$expected_file has no source" );
		$this->assertNotSame( '', trim( $expected['source'] ) );
		$this->assertArrayHasKey( 'class', $expected );
		$this->assertArrayHasKey( 'reasons', $expected );

		$statement = Statement::parse( file_get_contents( $sql_file ) );

		$actual = array(
			'class'       => $statement->get_class(),
			'table'       => $statement->get_table(),
			'where'       => $statement->get_where(),
			'set_columns' => $statement->get_set_columns(),
			'columns'     => $statement->get_columns(),
			'values'      => $statement->get_values(),
			'transaction' => $statement->get_transaction(),
			'reasons'     => $statement->get_reasons(),
		);

		$wanted = array(
			'class'       => $expected['class'],
			'table'       => array_key_exists( 'table', $expected ) ? $expected['table'] : null,
			'where'       => array_key_exists( 'where', $expected ) ? $expected['where'] : null,
			'set_columns' => array_key_exists( 'set_columns', $expected ) ? $expected['set_columns'] : array(),
			'columns'     => array_key_exists( 'columns', $expected ) ? $expected['columns'] : array(),
			'values'      => array_key_exists( 'values', $expected ) ? $expected['values'] : array(),
			'transaction' => array_key_exists( 'transaction', $expected ) ? $expected['transaction'] : null,
			'reasons'     => $expected['reasons'],
		);

		$this->assertSame( $wanted, $actual, basename( $sql_file ) );
	}
}
