<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Structure;
use Tannich\Undo_Command\Table_Details;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The comparison of an existing table with the journal definition, fed with
 * information_schema rows as MySQL 8.0 and MariaDB 10.6 report them. Cases a
 * test server cannot produce (engine substitution, two tables matching one
 * name) are only testable here.
 */
final class Journal_Structure_Test extends TestCase {

	const BASE_TABLE = array(
		'table_type' => 'BASE TABLE',
		'engine'     => 'InnoDB',
	);

	/**
	 * MariaDB writes column defaults differently, so the comparison has to
	 * know which server reported them.
	 */
	const MARIADB_TABLE = array(
		'table_type' => 'BASE TABLE',
		'engine'     => 'InnoDB',
		'is_mariadb' => true,
	);

	/**
	 * The rows table as MySQL 8.0 reports it.
	 */
	private static function rows_columns_as_mysql_reports_them() {
		return array(
			self::column( 'id', 'bigint unsigned', 'NO', null, 'auto_increment' ),
			self::column( 'entry_id', 'bigint unsigned', 'NO', null ),
			self::column( 'seq', 'int unsigned', 'NO', null ),
			self::column( 'table_name', 'varbinary(255)', 'NO', null ),
			self::column( 'pk_json', 'varbinary(255)', 'NO', null ),
			self::column( 'operation', 'char(1)', 'NO', null ),
			self::column( 'before_data', 'longblob', 'YES', null ),
			self::column( 'after_hash', 'binary(20)', 'YES', null ),
		);
	}

	private static function rows_keys() {
		return array(
			self::key_part( 'PRIMARY', 0, 1, 'id' ),
			self::key_part( 'entry_seq', 1, 1, 'entry_id' ),
			self::key_part( 'entry_seq', 1, 2, 'seq' ),
			self::key_part( 'pk_table', 1, 1, 'pk_json' ),
			self::key_part( 'pk_table', 1, 2, 'table_name' ),
			self::key_part( 'pk_table', 1, 3, 'entry_id' ),
		);
	}

	/**
	 * The entries table as MariaDB 10.6 reports it: display widths, quoted
	 * string defaults and NULL as text.
	 */
	private static function entries_columns_as_mariadb_reports_them() {
		return array(
			self::column( 'id', 'bigint(20) unsigned', 'NO', null, 'auto_increment' ),
			self::column( 'blog_id', 'bigint(20) unsigned', 'NO', '0' ),
			self::column( 'command', 'blob', 'NO', null ),
			self::column( 'wp_user', 'bigint(20) unsigned', 'NO', '0' ),
			self::column( 'system_user', 'varbinary(64)', 'NO', "''" ),
			self::column( 'started_at', 'datetime', 'NO', null ),
			self::column( 'finished_at', 'datetime', 'YES', 'NULL' ),
			self::column( 'status', 'varbinary(20)', 'NO', null ),
			self::column( 'partial_reasons', 'blob', 'YES', 'NULL' ),
			self::column( 'row_count', 'int(10) unsigned', 'NO', '0' ),
			self::column( 'byte_count', 'bigint(20) unsigned', 'NO', '0' ),
			self::column( 'excluded_count', 'int(10) unsigned', 'NO', '0' ),
			self::column( 'undone_by', 'bigint(20) unsigned', 'YES', 'NULL' ),
		);
	}

	private static function entries_keys() {
		return array(
			self::key_part( 'PRIMARY', 0, 1, 'id' ),
			self::key_part( 'blog_status', 1, 1, 'blog_id' ),
			self::key_part( 'blog_status', 1, 2, 'status' ),
		);
	}

	private static function column( $name, $type, $nullable, $default_value, $extra = '' ) {
		return array(
			'column_name'    => $name,
			'column_type'    => $type,
			'is_nullable'    => $nullable,
			'column_default' => $default_value,
			'extra'          => $extra,
		);
	}

	private static function key_part( $name, $non_unique, $sequence, $column_name, $sub_part = null ) {
		return array(
			'index_name'   => $name,
			'non_unique'   => (string) $non_unique,
			'seq_in_index' => (string) $sequence,
			'column_name'  => $column_name,
			'sub_part'     => $sub_part,
		);
	}

	private static function replace_column( array $columns, $name, array $replacement ) {
		foreach ( $columns as $position => $column ) {
			if ( $name === $column['column_name'] ) {
				$columns[ $position ] = $replacement;
			}
		}
		return $columns;
	}

	public function test_the_design_as_mysql_reports_it_matches() {
		$this->assertSame( '', Journal_Structure::difference( 'undo_rows', self::BASE_TABLE, self::rows_columns_as_mysql_reports_them(), self::rows_keys() ) );
	}

	public function test_the_design_as_mariadb_reports_it_matches() {
		$this->assertSame( '', Journal_Structure::difference( 'undo_entries', self::MARIADB_TABLE, self::entries_columns_as_mariadb_reports_them(), self::entries_keys() ) );
	}

	public function test_key_parts_in_any_row_order_match() {
		$this->assertSame( '', Journal_Structure::difference( 'undo_rows', self::BASE_TABLE, self::rows_columns_as_mysql_reports_them(), array_reverse( self::rows_keys() ) ) );
	}

	public function test_mysql_8_upper_case_engine_name_from_a_lower_case_create_matches() {
		$table = array(
			'table_type' => 'BASE TABLE',
			'engine'     => 'innodb',
		);

		$this->assertSame( '', Journal_Structure::difference( 'undo_rows', $table, self::rows_columns_as_mysql_reports_them(), self::rows_keys() ) );
	}

	public function data_differences() {
		$rows_columns    = self::rows_columns_as_mysql_reports_them();
		$entries_columns = self::entries_columns_as_mariadb_reports_them();
		$rows_keys       = self::rows_keys();
		$entries_keys    = self::entries_keys();

		return array(
			'view'                                => array(
				'undo_rows',
				array(
					'table_type' => 'VIEW',
					'engine'     => null,
				),
				$rows_columns,
				$rows_keys,
				'it is a view',
			),
			'MariaDB sequence'                    => array(
				'undo_rows',
				array(
					'table_type' => 'SEQUENCE',
					'engine'     => 'InnoDB',
				),
				$rows_columns,
				$rows_keys,
				'it is a sequence',
			),
			'engine substituted by the server'    => array(
				'undo_rows',
				array(
					'table_type' => 'BASE TABLE',
					'engine'     => 'MyISAM',
				),
				$rows_columns,
				$rows_keys,
				'engine is MyISAM, expected InnoDB',
			),
			'column type'                         => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'pk_json', self::column( 'pk_json', 'varbinary(20)', 'NO', null ) ),
				$rows_keys,
				'column pk_json is varbinary(20), expected varbinary(255)',
			),
			'signed integer'                      => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'row_count', self::column( 'row_count', 'int(11)', 'NO', '0' ) ),
				$entries_keys,
				'column row_count is int, expected int unsigned',
			),
			'no AUTO_INCREMENT'                   => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'id', self::column( 'id', 'bigint unsigned', 'NO', null ) ),
				$rows_keys,
				'column id has no AUTO_INCREMENT',
			),
			'AUTO_INCREMENT on another column'    => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'seq', self::column( 'seq', 'int unsigned', 'NO', null, 'auto_increment' ) ),
				$rows_keys,
				'column seq has AUTO_INCREMENT, expected none',
			),
			'nullable where NOT NULL is expected' => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'command', self::column( 'command', 'blob', 'YES', 'NULL' ) ),
				$entries_keys,
				'column command allows NULL, expected NOT NULL',
			),
			'NOT NULL where NULL is expected'     => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'after_hash', self::column( 'after_hash', 'binary(20)', 'NO', null ) ),
				$rows_keys,
				'column after_hash is NOT NULL, expected NULL',
			),
			'other default'                       => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'blog_id', self::column( 'blog_id', 'bigint(20) unsigned', 'NO', '1' ) ),
				$entries_keys,
				"column blog_id has default '1', expected default '0'",
			),
			'default where none is expected'      => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'status', self::column( 'status', 'varbinary(20)', 'NO', "'ready'" ) ),
				$entries_keys,
				"column status has default 'ready', expected no default",
			),
			'no default where one is expected'    => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'system_user', self::column( 'system_user', 'varbinary(64)', 'NO', null ) ),
				$entries_keys,
				"column system_user has no default, expected default ''",
			),
			'unexpected column'                   => array(
				'undo_rows',
				self::BASE_TABLE,
				array_merge( $rows_columns, array( self::column( 'extra', 'int', 'YES', null ) ) ),
				$rows_keys,
				'unexpected column extra',
			),
			'missing column'                      => array(
				'undo_rows',
				self::BASE_TABLE,
				array_slice( $rows_columns, 0, 7 ),
				$rows_keys,
				'missing column after_hash',
			),
			'columns in another order'            => array(
				'undo_rows',
				self::BASE_TABLE,
				array_merge( array( $rows_columns[0], $rows_columns[2], $rows_columns[1] ), array_slice( $rows_columns, 3 ) ),
				$rows_keys,
				'column entry_id is in position 3, expected 2',
			),
			'other primary key'                   => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array(
					self::key_part( 'PRIMARY', 0, 1, 'id' ),
					self::key_part( 'PRIMARY', 0, 2, 'entry_id' ),
					self::key_part( 'entry_seq', 1, 1, 'entry_id' ),
					self::key_part( 'entry_seq', 1, 2, 'seq' ),
				),
				'primary key is (id, entry_id), expected (id)',
			),
			'no primary key'                      => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array_slice( $rows_keys, 1 ),
				'missing primary key',
			),
			'missing key'                         => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array_slice( $rows_keys, 0, 1 ),
				'missing key entry_seq',
			),
			'missing key pk_table'                => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array_slice( $rows_keys, 0, 3 ),
				'missing key pk_table',
			),
			'key with other columns'              => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array_slice( $rows_keys, 0, 2 ),
				'key entry_seq is (entry_id), expected (entry_id, seq)',
			),
			'key with a prefix length'            => array(
				'undo_entries',
				self::MARIADB_TABLE,
				$entries_columns,
				array(
					self::key_part( 'PRIMARY', 0, 1, 'id' ),
					self::key_part( 'blog_status', 1, 1, 'blog_id' ),
					self::key_part( 'blog_status', 1, 2, 'status', '5' ),
				),
				'key blog_status is (blog_id, status(5)), expected (blog_id, status)',
			),
			'unique key'                          => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array(
					self::key_part( 'PRIMARY', 0, 1, 'id' ),
					self::key_part( 'entry_seq', 0, 1, 'entry_id' ),
					self::key_part( 'entry_seq', 0, 2, 'seq' ),
				),
				'key entry_seq is unique, expected not unique',
			),
			'unexpected key'                      => array(
				'undo_rows',
				self::BASE_TABLE,
				$rows_columns,
				array_merge( $rows_keys, array( self::key_part( 'by_table', 1, 1, 'table_name' ) ) ),
				'unexpected key by_table',
			),
			'command as text, which search-replace rewrites' => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'command', self::column( 'command', 'text', 'NO', null ) ),
				$entries_keys,
				'column command is text, expected blob',
			),
			'status as varchar, which search-replace rewrites' => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'status', self::column( 'status', 'varchar(20)', 'NO', null ) ),
				$entries_keys,
				'column status is varchar(20), expected varbinary(20)',
			),
			'blob widened to mediumblob'          => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'partial_reasons', self::column( 'partial_reasons', 'mediumblob', 'YES', 'NULL' ) ),
				$entries_keys,
				'column partial_reasons is mediumblob, expected blob',
			),
			'text instead of bytes'               => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'table_name', self::column( 'table_name', 'varchar(255)', 'NO', null ) ),
				$rows_keys,
				'column table_name is varchar(255), expected varbinary(255)',
			),
			'blob narrowed to tinyblob'           => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'command', self::column( 'command', 'tinyblob', 'NO', null ) ),
				$entries_keys,
				'column command is tinyblob, expected blob',
			),
			'longblob is not a text column'       => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'before_data', self::column( 'before_data', 'longtext', 'YES', null ) ),
				$rows_keys,
				'column before_data is longtext, expected longblob',
			),
			'ON UPDATE on MySQL'                  => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'finished_at', self::column( 'finished_at', 'datetime', 'YES', 'NULL', 'on update CURRENT_TIMESTAMP' ) ),
				$entries_keys,
				'column finished_at has ON UPDATE CURRENT_TIMESTAMP',
			),
			'ON UPDATE on MariaDB'                => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'finished_at', self::column( 'finished_at', 'datetime', 'YES', 'NULL', 'on update current_timestamp()' ) ),
				$entries_keys,
				'column finished_at has ON UPDATE CURRENT_TIMESTAMP',
			),
			'virtual generated column'            => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'operation', self::column( 'operation', 'char(1)', 'NO', null, 'VIRTUAL GENERATED' ) ),
				$rows_keys,
				'column operation is generated',
			),
			'stored generated column'             => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'operation', self::column( 'operation', 'char(1)', 'NO', null, 'STORED GENERATED' ) ),
				$rows_keys,
				'column operation is generated',
			),
			'invisible column'                    => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'seq', self::column( 'seq', 'int unsigned', 'NO', null, 'INVISIBLE' ) ),
				$rows_keys,
				'column seq is invisible',
			),
			'invisible AUTO_INCREMENT id'         => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'id', self::column( 'id', 'bigint unsigned', 'NO', null, 'auto_increment INVISIBLE' ) ),
				$rows_keys,
				'column id is invisible',
			),
			'expression default'                  => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'after_hash', self::column( 'after_hash', 'binary(20)', 'YES', null, 'DEFAULT_GENERATED' ) ),
				$rows_keys,
				'column after_hash has an expression as its default',
			),
			'unknown EXTRA'                       => array(
				'undo_rows',
				self::BASE_TABLE,
				self::replace_column( $rows_columns, 'seq', self::column( 'seq', 'int unsigned', 'NO', null, 'SOMETHING NEW' ) ),
				$rows_keys,
				"column seq has EXTRA 'SOMETHING NEW'",
			),
			'string NULL default on MySQL'        => array(
				'undo_entries',
				self::BASE_TABLE,
				self::replace_column(
					array(
						self::column( 'id', 'bigint unsigned', 'NO', null, 'auto_increment' ),
						self::column( 'blog_id', 'bigint unsigned', 'NO', '0' ),
						self::column( 'command', 'blob', 'NO', null ),
						self::column( 'wp_user', 'bigint unsigned', 'NO', '0' ),
						self::column( 'system_user', 'varbinary(64)', 'NO', '' ),
						self::column( 'started_at', 'datetime', 'NO', null ),
						self::column( 'finished_at', 'datetime', 'YES', null ),
						self::column( 'status', 'varbinary(20)', 'NO', null ),
						self::column( 'partial_reasons', 'blob', 'YES', null ),
						self::column( 'row_count', 'int unsigned', 'NO', '0' ),
						self::column( 'byte_count', 'bigint unsigned', 'NO', '0' ),
						self::column( 'excluded_count', 'int unsigned', 'NO', '0' ),
						self::column( 'undone_by', 'bigint unsigned', 'YES', null ),
					),
					'status',
					self::column( 'status', 'varbinary(20)', 'NO', 'NULL' )
				),
				$entries_keys,
				"column status has default 'NULL', expected no default",
			),
			'string NULL default on MariaDB'      => array(
				'undo_entries',
				self::MARIADB_TABLE,
				self::replace_column( $entries_columns, 'status', self::column( 'status', 'varbinary(20)', 'NO', "'NULL'" ) ),
				$entries_keys,
				"column status has default 'NULL', expected no default",
			),
		);
	}

	/**
	 * @dataProvider data_differences
	 */
	public function test_names_the_first_difference( $journal_table, $table_row, $column_rows, $index_rows, $expected_difference ) {
		$this->assertSame( $expected_difference, Journal_Structure::difference( $journal_table, $table_row, $column_rows, $index_rows ) );
	}

	public function test_text_columns_that_search_replace_would_rewrite_do_not_match_even_when_widened() {
		$columns = self::replace_column(
			self::replace_column( self::entries_columns_as_mariadb_reports_them(), 'command', self::column( 'command', 'mediumtext', 'NO', null ) ),
			'partial_reasons',
			self::column( 'partial_reasons', 'longtext', 'YES', 'NULL' )
		);

		$this->assertSame( 'column command is mediumtext, expected blob', Journal_Structure::difference( 'undo_entries', self::MARIADB_TABLE, $columns, self::entries_keys() ) );
	}

	public function data_attachments() {
		return array(
			'CHECK constraint'              => array(
				array(
					array(
						'kind' => 'check',
						'name' => 'only_x',
					),
				),
				'it has a CHECK constraint only_x',
			),
			'foreign key from the journal'  => array(
				array(
					array(
						'kind' => 'foreign key',
						'name' => 'entry_fk',
					),
				),
				'it has a foreign key entry_fk',
			),
			'foreign key to the journal'    => array(
				array(
					array(
						'kind'  => 'referencing foreign key',
						'name'  => 'points_here',
						'table' => 'wp_other',
					),
				),
				'it is referenced by the foreign key points_here of table wp_other',
			),
			'trigger'                       => array(
				array(
					array(
						'kind' => 'trigger',
						'name' => 'rewrite_status',
					),
				),
				'it has a trigger rewrite_status',
			),
			'the first of several is named' => array(
				array(
					array(
						'kind' => 'trigger',
						'name' => 'first_trigger',
					),
					array(
						'kind' => 'check',
						'name' => 'second_check',
					),
				),
				'it has a trigger first_trigger',
			),
		);
	}

	/**
	 * @dataProvider data_attachments
	 */
	public function test_constraints_and_triggers_are_differences( $attachment_rows, $expected_difference ) {
		$this->assertSame(
			$expected_difference,
			Journal_Structure::difference( 'undo_rows', self::BASE_TABLE, self::rows_columns_as_mysql_reports_them(), self::rows_keys(), $attachment_rows )
		);
	}

	public function test_a_column_difference_is_named_before_a_trigger() {
		$columns = self::replace_column( self::rows_columns_as_mysql_reports_them(), 'seq', self::column( 'seq', 'int', 'NO', null ) );
		$trigger = array(
			array(
				'kind' => 'trigger',
				'name' => 'rewrite_status',
			),
		);

		$this->assertSame( 'column seq is int, expected int unsigned', Journal_Structure::difference( 'undo_rows', self::BASE_TABLE, $columns, self::rows_keys(), $trigger ) );
	}

	public function test_a_view_is_named_before_anything_else_is_compared() {
		$view = array(
			'table_type' => 'VIEW',
			'engine'     => null,
		);

		$this->assertSame( 'it is a view', Journal_Structure::difference( 'undo_rows', $view, array(), array() ) );
	}

	public function test_names_match_exactly_when_lower_case_table_names_is_0() {
		$this->assertSame(
			array( 'WP_Site_undo_rows' ),
			Table_Details::matching_names( 'WP_Site_undo_rows', array( 'wp_site_undo_rows', 'WP_Site_undo_rows' ), 0 )
		);
		$this->assertSame( array(), Table_Details::matching_names( 'WP_Site_undo_rows', array( 'wp_site_undo_rows' ), 0 ) );
	}

	public function data_case_insensitive_settings() {
		return array(
			'lower_case_table_names 1' => array( 1 ),
			'lower_case_table_names 2' => array( 2 ),
		);
	}

	/**
	 * @dataProvider data_case_insensitive_settings
	 */
	public function test_names_match_without_regard_to_case_when_lower_case_table_names_is_not_0( $lower_case_table_names ) {
		$this->assertSame(
			array( 'wp_site_undo_rows' ),
			Table_Details::matching_names( 'WP_Site_undo_rows', array( 'wp_site_undo_rows', 'wp_site_undo_rows_old' ), $lower_case_table_names )
		);
	}

	public function test_two_tables_matching_one_name_are_both_returned() {
		$this->assertSame(
			array( 'wp_undo_rows', 'WP_UNDO_ROWS' ),
			Table_Details::matching_names( 'wp_undo_rows', array( 'wp_undo_rows', 'WP_UNDO_ROWS' ), 2 )
		);
	}
}
