<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Table_Details;
use RuntimeException;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Package_Queries;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * Table names as the server compares them, and the reasons a table's details give a write.
 */
final class Table_Details_Test extends TestCase {

	public function test_names_are_compared_exactly_with_lower_case_table_names_zero() {
		$this->assertSame( 'WP_Posts', Table_Details::normalised_name( 'WP_Posts', 0 ) );
		$this->assertNotSame( Table_Details::normalised_name( 'wp_posts', 0 ), Table_Details::normalised_name( 'WP_POSTS', 0 ) );
	}

	public function test_names_are_compared_without_case_with_lower_case_table_names_one() {
		$this->assertSame( Table_Details::normalised_name( 'wp_posts', 1 ), Table_Details::normalised_name( 'WP_POSTS', 1 ) );
	}

	public function test_names_are_compared_without_case_with_lower_case_table_names_two() {
		$this->assertSame( Table_Details::normalised_name( 'wp_posts', 2 ), Table_Details::normalised_name( 'Wp_Posts', 2 ) );
	}

	private static function column( $kind, array $flags = array() ) {
		return array_merge(
			array(
				'kind'          => $kind,
				'character_set' => 'text' === $kind ? 'utf8mb4' : null,
				'collation'     => 'text' === $kind ? 'utf8mb4_unicode_520_ci' : null,
				'invisible'     => false,
				'generated'     => false,
				'on_update'     => false,
			),
			$flags
		);
	}

	private static function details( array $primary_key, array $triggers = array(), array $cascades = array(), array $columns = array() ) {
		if ( array() === $columns ) {
			$columns = array();
			foreach ( $primary_key as $column_name ) {
				$columns[ $column_name ] = self::column( 'integer' );
			}
		}
		return array(
			'name'        => 'wp_example',
			'key'         => 'wp_example',
			'temporary'   => false,
			'primary_key' => $primary_key,
			'unique_keys' => array(),
			'columns'     => $columns,
			'triggers'    => $triggers,
			'cascades'    => $cascades,
		);
	}

	public function test_a_table_without_a_primary_key_gives_no_primary_key() {
		$this->assertSame( 'no_primary_key', Table_Details::reason_for( self::details( array() ), 'UPDATE' ) );
	}

	public function test_only_a_trigger_for_the_statements_own_event_counts() {
		$details = self::details( array( 'id' ), array( 'UPDATE' => true ) );

		$this->assertSame( 'trigger', Table_Details::reason_for( $details, 'UPDATE' ) );
		$this->assertSame( '', Table_Details::reason_for( $details, 'DELETE' ) );
	}

	public function test_only_a_cascading_foreign_key_for_the_statements_own_event_counts() {
		$details = self::details( array( 'id' ), array(), array( 'DELETE' => true ) );

		$this->assertSame( 'foreign_key', Table_Details::reason_for( $details, 'DELETE' ) );
		$this->assertSame( '', Table_Details::reason_for( $details, 'UPDATE' ) );
	}

	public function data_key_columns_the_package_cannot_compare_exactly() {
		return array(
			'float'          => array( self::column( 'float' ) ),
			'timestamp'      => array( self::column( 'timestamp' ) ),
			'enum, set, bit' => array( self::column( 'other' ) ),
			'generated'      => array( self::column( 'integer', array( 'generated' => true ) ) ),
			'on update'      => array( self::column( 'temporal', array( 'on_update' => true ) ) ),
			'invisible'      => array( self::column( 'integer', array( 'invisible' => true ) ) ),
		);
	}

	/**
	 * @dataProvider data_key_columns_the_package_cannot_compare_exactly
	 */
	public function test_a_key_column_the_package_cannot_compare_exactly_gives_unsupported_statement( $column ) {
		$details = self::details( array( 'k' ), array(), array(), array( 'k' => $column ) );

		$this->assertSame( 'unsupported_statement', Table_Details::reason_for( $details, 'UPDATE' ) );
		$this->assertNotSame( '', Table_Details::unsupported_because( $details ) );
	}

	public function data_key_columns_the_package_compares_exactly() {
		return array(
			'integer'  => array( self::column( 'integer' ) ),
			'decimal'  => array( self::column( 'decimal' ) ),
			'datetime' => array( self::column( 'temporal' ) ),
			'text'     => array( self::column( 'text' ) ),
			'binary'   => array( self::column( 'binary' ) ),
		);
	}

	/**
	 * @dataProvider data_key_columns_the_package_compares_exactly
	 */
	public function test_a_key_column_the_package_compares_exactly_gives_no_reason( $column ) {
		$this->assertSame( '', Table_Details::reason_for( self::details( array( 'k' ), array(), array(), array( 'k' => $column ) ), 'DELETE' ) );
	}

	public function test_a_temporary_table_that_shadows_the_name_gives_unsupported_statement() {
		$details              = self::details( array( 'id' ) );
		$details['temporary'] = true;

		$this->assertSame( 'unsupported_statement', Table_Details::reason_for( $details, 'DELETE' ) );
	}

	public function test_an_invisible_column_outside_the_key_gives_unsupported_statement() {
		$details = self::details(
			array( 'id' ),
			array(),
			array(),
			array(
				'id'     => self::column( 'integer' ),
				'hidden' => self::column( 'text', array( 'invisible' => true ) ),
			)
		);

		$this->assertSame( 'unsupported_statement', Table_Details::reason_for( $details, 'UPDATE' ) );
	}

	public function test_a_timestamp_column_is_noticed() {
		$details = self::details(
			array( 'id' ),
			array(),
			array(),
			array(
				'id' => self::column( 'integer' ),
				'ts' => self::column( 'timestamp' ),
			)
		);

		$this->assertTrue( Table_Details::has_timestamp_column( $details ) );
		$this->assertFalse( Table_Details::has_timestamp_column( self::details( array( 'id' ) ) ) );
	}

	private function looked_up_columns( $table_name, $lower_case_table_names ) {
		$database = new Fake_Database();
		$journal  = new Journal( $database );
		try {
			( new Table_Details( $database, new Package_Queries( $database, $journal ) ) )->of( $table_name, 'site_database', $lower_case_table_names );
		} catch ( RuntimeException $no_such_table ) {
			// Only the lookup text matters here.
			unset( $no_such_table );
		}
		foreach ( $database->queries as $query ) {
			if ( false !== strpos( $query, 'information_schema.COLUMNS' ) ) {
				return $query;
			}
		}
		return '';
	}

	public function test_the_columns_lookup_compares_the_name_as_the_server_stores_it() {
		$this->assertStringContainsString( "AND TABLE_NAME = 'Wp_Posts' ORDER BY", $this->looked_up_columns( 'Wp_Posts', 0 ) );
		$this->assertStringContainsString( "AND TABLE_NAME = 'wp_posts' ORDER BY", $this->looked_up_columns( 'Wp_Posts', 1 ) );
		$this->assertStringContainsString( "AND LOWER(TABLE_NAME) = LOWER('Wp_Posts') ORDER BY", $this->looked_up_columns( 'Wp_Posts', 2 ) );
	}

	public function test_a_failed_lookup_names_the_error_number_and_never_the_server_message() {
		$database          = new Fake_Database();
		$database->failure = static function ( $query ) {
			return false !== strpos( $query, 'information_schema.COLUMNS' ) ? "Table 'secret_name' doesn't exist" : null;
		};
		$journal           = new Journal( $database );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'a table lookup failed (MySQL error 0)' );
		( new Table_Details( $database, new Package_Queries( $database, $journal ) ) )->of( 'wp_posts', 'site_database', 0 );
	}
}
