<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Missing_Journal_Tables.php';

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Statement;
use WP_UnitTestCase;

/**
 * The journal tables are created for real, not as the temporary tables the
 * WordPress test case turns every CREATE TABLE into: information_schema and
 * SHOW TABLES do not list temporary tables, so the test would not prove what
 * `wp undo enable` does. CREATE and DROP commit the test transaction, so tear_down()
 * removes everything the test created.
 */
final class Journal_Schema_Test extends WP_UnitTestCase {

	use Missing_Journal_Tables;

	/**
	 * The definition in docs/design.md "The journal", per table: column name,
	 * type with integer display widths removed, nullable, default, extra.
	 */
	const EXPECTED_COLUMNS = array(
		'undo_entries' => array(
			array( 'id', 'bigint unsigned', 'NO', null, 'auto_increment' ),
			array( 'blog_id', 'bigint unsigned', 'NO', '0', '' ),
			array( 'command', 'blob', 'NO', null, '' ),
			array( 'wp_user', 'bigint unsigned', 'NO', '0', '' ),
			array( 'system_user', 'varbinary(64)', 'NO', '', '' ),
			array( 'started_at', 'datetime', 'NO', null, '' ),
			array( 'finished_at', 'datetime', 'YES', null, '' ),
			array( 'status', 'varbinary(20)', 'NO', null, '' ),
			array( 'partial_reasons', 'blob', 'YES', null, '' ),
			array( 'row_count', 'int unsigned', 'NO', '0', '' ),
			array( 'byte_count', 'bigint unsigned', 'NO', '0', '' ),
			array( 'excluded_count', 'int unsigned', 'NO', '0', '' ),
			array( 'undone_by', 'bigint unsigned', 'YES', null, '' ),
		),
		'undo_rows'    => array(
			array( 'id', 'bigint unsigned', 'NO', null, 'auto_increment' ),
			array( 'entry_id', 'bigint unsigned', 'NO', null, '' ),
			array( 'seq', 'int unsigned', 'NO', null, '' ),
			array( 'table_name', 'varbinary(255)', 'NO', null, '' ),
			array( 'pk_json', 'varbinary(255)', 'NO', null, '' ),
			array( 'operation', 'char(1)', 'NO', null, '' ),
			array( 'before_data', 'longblob', 'YES', null, '' ),
			array( 'after_hash', 'binary(20)', 'YES', null, '' ),
		),
	);

	/**
	 * Per table: index name, unique, columns in order.
	 */
	const EXPECTED_KEYS = array(
		'undo_entries' => array(
			array( 'PRIMARY', true, array( 'id' ) ),
			array( 'blog_status', false, array( 'blog_id', 'status' ) ),
		),
		'undo_rows'    => array(
			array( 'PRIMARY', true, array( 'id' ) ),
			array( 'entry_seq', false, array( 'entry_id', 'seq' ) ),
			array( 'pk_table', false, array( 'pk_json', 'table_name', 'entry_id' ) ),
		),
	);

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		global $wpdb;

		foreach ( array( 'undo_entries', 'undo_rows' ) as $suffix ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $wpdb->base_prefix . $suffix ) );
		}
		parent::tear_down();
	}

	public function test_install_creates_both_tables_with_the_columns_of_the_design() {
		global $wpdb;

		( new Journal_Schema( $wpdb ) )->install();

		foreach ( self::EXPECTED_COLUMNS as $suffix => $expected_columns ) {
			$this->assertSame( $expected_columns, $this->columns_of( $wpdb->base_prefix . $suffix ), $suffix );
		}
	}

	public function test_install_creates_both_tables_with_the_keys_of_the_design() {
		global $wpdb;

		( new Journal_Schema( $wpdb ) )->install();

		foreach ( self::EXPECTED_KEYS as $suffix => $expected_keys ) {
			$this->assertSame( $expected_keys, $this->keys_of( $wpdb->base_prefix . $suffix ), $suffix );
		}
	}

	public function test_install_uses_the_charset_and_collation_of_the_site() {
		global $wpdb;

		( new Journal_Schema( $wpdb ) )->install();

		$expected_collation = $wpdb->collate;
		if ( '' === $expected_collation ) {
			$expected_collation = $wpdb->get_var( $wpdb->prepare( 'SELECT DEFAULT_COLLATION_NAME FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = %s', $wpdb->charset ) );
		}

		foreach ( array( 'undo_entries', 'undo_rows' ) as $suffix ) {
			$collation = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$wpdb->base_prefix . $suffix
				)
			);
			$this->assertSame( $expected_collation, $collation, $suffix );
		}
	}

	public function test_install_uses_the_base_prefix() {
		global $wpdb;

		$journal = new Journal( $wpdb );

		$this->assertSame( $wpdb->base_prefix . 'undo_entries', $journal->entries_table() );
		$this->assertSame( $wpdb->base_prefix . 'undo_rows', $journal->rows_table() );
	}

	public function test_second_install_changes_nothing() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $journal->install() );
		$definitions_after_first_install = $this->show_create_tables();

		$created_tables = $journal->install();

		$this->assertSame( array(), $created_tables, 'The second install created a table.' );
		$this->assertSame( '', $journal->install_error() );
		$this->assertSame( $definitions_after_first_install, $this->show_create_tables() );
	}

	public function test_second_install_leaves_journal_rows_alone() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$entries_table = $journal->entries_table();
		// A plain INSERT: wpdb::insert() would cache the column lengths of
		// this table name for the rest of the process, and a later test that
		// creates a table with the same name and other columns would fail.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Statement::quote_identifier( $entries_table ) . ' (command, started_at, status) VALUES (%s, %s, %s)', 'wp option update blogname Example', '2026-01-01 00:00:00', 'ready' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed test table name.
		$rows_before = $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $entries_table ), ARRAY_A );

		$journal->install();

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed test table name.
		$this->assertSame( $rows_before, $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $entries_table ), ARRAY_A ) );
		$this->assertCount( 1, $rows_before );
	}

	public function test_install_recreates_a_missing_table_and_keeps_the_other() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );
		$journal->install();
		$rows_table = $journal->rows_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed test table name.
		$wpdb->query( 'DROP TABLE ' . Statement::quote_identifier( $rows_table ) );
		$this->assertSame( array( $rows_table ), $this->missing_journal_tables( $journal ) );
		$this->assertSame( array( $rows_table ), $journal->missing_tables_for( $journal->lower_case_table_names() ) );

		$this->assertSame( array( $rows_table ), $journal->install() );

		$this->assertSame( array(), $this->missing_journal_tables( $journal ) );
		$this->assertSame( '', $journal->missing_table_error( $journal->lower_case_table_names() ) );
		$this->assertSame( self::EXPECTED_COLUMNS['undo_rows'], $this->columns_of( $rows_table ) );
	}

	public function test_missing_tables_names_both_tables_before_install() {
		global $wpdb;

		$journal = new Journal_Schema( $wpdb );

		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $this->missing_journal_tables( $journal ) );
		$this->assertSame( array( $journal->entries_table(), $journal->rows_table() ), $journal->missing_tables_for( $journal->lower_case_table_names() ) );
		$this->assertSame(
			sprintf( "The journal table %s is missing. Run 'wp undo enable' to create it", $journal->entries_table() ),
			$journal->missing_table_error( $journal->lower_case_table_names() )
		);
	}

	public function test_install_reports_the_database_error_when_a_table_cannot_be_created() {
		global $wpdb;

		$break_rows_table = static function ( $query ) {
			return str_replace( 'operation char(1)', 'operation no_such_type', $query );
		};
		add_filter( 'query', $break_rows_table );
		$suppress = $wpdb->suppress_errors( true );

		$journal = new Journal_Schema( $wpdb );
		$journal->install();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_rows_table );

		$this->assertSame( array( $journal->rows_table() ), $this->missing_journal_tables( $journal ) );
		$this->assertStringContainsString( 'no_such_type', $journal->install_error() );
	}

	public function test_install_quotes_a_table_name_that_needs_quoting() {
		global $wpdb;

		// wpdb::set_prefix() would refuse this prefix, but a drop-in may not.
		$base_prefix       = $wpdb->base_prefix;
		$wpdb->base_prefix = 'wptests-';
		$journal           = new Journal_Schema( $wpdb );

		try {
			$created_tables = $journal->install();
			$install_error  = $journal->install_error();
			$missing_tables = $this->missing_journal_tables( $journal );
			$rows_columns   = $this->columns_of( 'wptests-undo_rows' );
		} finally {
			foreach ( array( 'wptests-undo_entries', 'wptests-undo_rows' ) as $table_name ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
			}
			$wpdb->base_prefix = $base_prefix;
		}

		$this->assertSame( '', $install_error );
		$this->assertSame( array( 'wptests-undo_entries', 'wptests-undo_rows' ), $created_tables );
		$this->assertSame( array(), $missing_tables );
		$this->assertSame( self::EXPECTED_COLUMNS['undo_rows'], $rows_columns );
	}

	private function columns_of( $table ) {
		global $wpdb;

		$columns = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
				$table
			),
			ARRAY_N
		);

		return array_map(
			static function ( $column ) {
				// MariaDB keeps integer display widths (bigint(20) unsigned),
				// MySQL 8 drops them (bigint unsigned). Both mean the same type.
				$column[1] = preg_replace( '/^((?:tiny|small|medium|big)?int)\(\d+\)/', '$1', $column[1] );
				// MariaDB quotes string defaults in information_schema ('')
				// and writes a missing default as the string NULL.
				if ( 'NULL' === $column[3] ) {
					$column[3] = null;
				} elseif ( null !== $column[3] && preg_match( "/^'(.*)'$/s", $column[3], $matches ) ) {
					$column[3] = $matches[1];
				}
				$column[4] = strtolower( $column[4] );
				return $column;
			},
			$columns
		);
	}

	private function keys_of( $table ) {
		global $wpdb;

		$index_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME = %s DESC, INDEX_NAME, SEQ_IN_INDEX',
				$table,
				'PRIMARY'
			),
			ARRAY_N
		);

		$keys = array();
		foreach ( $index_rows as $index_row ) {
			list( $index_name, $non_unique, $column_name ) = $index_row;
			if ( ! isset( $keys[ $index_name ] ) ) {
				$keys[ $index_name ] = array( $index_name, '0' === (string) $non_unique, array() );
			}
			$keys[ $index_name ][2][] = $column_name;
		}

		return array_values( $keys );
	}

	private function show_create_tables() {
		global $wpdb;

		$definitions = array();
		foreach ( array( 'undo_entries', 'undo_rows' ) as $suffix ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Identifier quoted by the helper.
			$definitions[ $suffix ] = $wpdb->get_row( 'SHOW CREATE TABLE ' . Statement::quote_identifier( $wpdb->base_prefix . $suffix ), ARRAY_N )[1];
		}

		return $definitions;
	}
}
