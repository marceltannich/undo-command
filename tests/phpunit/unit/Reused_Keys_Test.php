<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Conflicts;
use Tannich\Undo_Command\Reused_Keys;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

// phpcs:disable WordPress.DB.SlowDBQuery -- Column names of table details, no query.

/**
 * The keys a deleted row is checked by: primary key, unique indexes, and the
 * logical keys of docs/design.md "Conflicts" for core tables.
 */
final class Reused_Keys_Test extends TestCase {

	private static function column( $kind ) {
		return array(
			'kind'          => $kind,
			'type'          => 'text' === $kind ? 'varchar' : ( 'integer' === $kind ? 'bigint' : 'float' ),
			'character_set' => 'text' === $kind ? 'utf8mb4' : null,
			'collation'     => 'text' === $kind ? 'utf8mb4_unicode_520_ci' : null,
		);
	}

	private static function details( $name, array $primary_key, array $columns, array $unique_keys = array() ) {
		$column_details = array();
		foreach ( $columns as $column_name => $kind ) {
			$column_details[ $column_name ] = self::column( $kind );
		}
		return array(
			'name'        => $name,
			'primary_key' => $primary_key,
			'unique_keys' => $unique_keys,
			'columns'     => $column_details,
		);
	}

	private static function summary( array $key_sets ) {
		return array_map(
			static function ( $key_set ) {
				return ( Conflicts::LOGICAL_KEY_REUSED === $key_set['kind'] ? 'logical ' : ( $key_set['primary'] ? 'primary ' : 'unique ' ) ) . implode( ',', $key_set['columns'] );
			},
			$key_sets
		);
	}

	private static function meta_details( $name, $object_column ) {
		return self::details(
			$name,
			array( 'meta_id' ),
			array(
				'meta_id'      => 'integer',
				$object_column => 'integer',
				'meta_key'     => 'text',
				'meta_value'   => 'text',
			)
		);
	}

	public function data_core_tables_with_a_logical_key() {
		return array(
			'postmeta'    => array( 'postmeta', 'post_id' ),
			'usermeta'    => array( 'usermeta', 'user_id' ),
			'termmeta'    => array( 'termmeta', 'term_id' ),
			'commentmeta' => array( 'commentmeta', 'comment_id' ),
		);
	}

	/**
	 * @dataProvider data_core_tables_with_a_logical_key
	 */
	public function test_meta_tables_are_checked_by_object_and_meta_key( $base_name, $object_column ) {
		$key_sets = Reused_Keys::key_sets( self::meta_details( 'wp_' . $base_name, $object_column ), 'wp_', 0 );

		$this->assertSame( array( 'primary meta_id', 'logical ' . $object_column . ',meta_key' ), self::summary( $key_sets ) );
	}

	public function test_users_are_checked_by_login_and_by_an_email_that_is_not_empty() {
		$details  = self::details(
			'wp_users',
			array( 'ID' ),
			array(
				'ID'         => 'integer',
				'user_login' => 'text',
				'user_email' => 'text',
			)
		);
		$key_sets = Reused_Keys::key_sets( $details, 'wp_', 0 );

		$this->assertSame( array( 'primary ID', 'logical user_login', 'logical user_email' ), self::summary( $key_sets ) );
		$this->assertSame( array( 'user_email' ), $key_sets[2]['empty_is_no_key'] );
		$this->assertSame( array(), $key_sets[1]['empty_is_no_key'] );
	}

	public function test_terms_are_checked_by_slug_alone() {
		$details = self::details(
			'wp_terms',
			array( 'term_id' ),
			array(
				'term_id' => 'integer',
				'name'    => 'text',
				'slug'    => 'text',
			)
		);

		$this->assertSame( array( 'primary term_id', 'logical slug' ), self::summary( Reused_Keys::key_sets( $details, 'wp_', 0 ) ) );
	}

	public function test_a_unique_index_is_a_key_and_one_with_a_column_that_has_no_exact_literal_is_left_to_the_database() {
		$details = self::details(
			'wp_options',
			array( 'option_id' ),
			array(
				'option_id'   => 'integer',
				'option_name' => 'text',
				'ratio'       => 'float',
			),
			array( array( 'option_name' ), array( 'ratio' ) )
		);

		$this->assertSame( array( 'primary option_id', 'unique option_name' ), self::summary( Reused_Keys::key_sets( $details, 'wp_', 0 ) ) );
	}

	public function test_a_table_of_another_prefix_or_a_plugin_table_has_no_logical_key() {
		$this->assertSame( array( 'primary meta_id' ), self::summary( Reused_Keys::key_sets( self::meta_details( 'other_postmeta', 'post_id' ), 'wp_', 0 ) ) );
		$this->assertSame( array( 'primary meta_id' ), self::summary( Reused_Keys::key_sets( self::meta_details( 'wp_shop_postmeta', 'post_id' ), 'wp_', 0 ) ) );
	}

	public function test_table_names_compare_as_the_server_compares_them() {
		$this->assertSame( array( 'primary meta_id' ), self::summary( Reused_Keys::key_sets( self::meta_details( 'WP_POSTMETA', 'post_id' ), 'wp_', 0 ) ) );
		$this->assertSame( array( 'primary meta_id', 'logical post_id,meta_key' ), self::summary( Reused_Keys::key_sets( self::meta_details( 'WP_POSTMETA', 'post_id' ), 'wp_', 1 ) ) );
		$this->assertSame( array( 'primary meta_id', 'logical post_id,meta_key' ), self::summary( Reused_Keys::key_sets( self::meta_details( 'WP_PostMeta', 'post_id' ), 'Wp_', 2 ) ) );
	}

	public function test_a_core_table_without_the_logical_key_columns_has_no_logical_key() {
		$details = self::details(
			'wp_postmeta',
			array( 'meta_id' ),
			array(
				'meta_id'  => 'integer',
				'meta_key' => 'text',
			)
		);

		$this->assertSame( array( 'primary meta_id' ), self::summary( Reused_Keys::key_sets( $details, 'wp_', 0 ) ) );
	}
}
