<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads a local source file and writes timings to STDERR.
// phpcs:disable WordPress.PHP.IniSet -- the pcre limits are lowered on purpose and restored afterwards.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- builds a value as WordPress stores it.

namespace Tannich\Undo_Command\Tests\Unit;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class Statement_Test extends TestCase {

	public function test_class_constants_have_the_documented_values() {
		$this->assertSame( 'read', Statement::READ );
		$this->assertSame( 'update', Statement::UPDATE );
		$this->assertSame( 'delete', Statement::DELETE );
		$this->assertSame( 'insert', Statement::INSERT );
		$this->assertSame( 'upsert', Statement::UPSERT );
		$this->assertSame( 'schema', Statement::SCHEMA );
		$this->assertSame( 'transaction', Statement::TRANSACTION );
		$this->assertSame( 'other', Statement::OTHER );
		$this->assertSame( 'schema', Statement::REASON_SCHEMA );
		$this->assertSame( 'transaction', Statement::REASON_TRANSACTION );
		$this->assertSame( 'limit', Statement::REASON_LIMIT );
		$this->assertSame( 'unsupported_statement', Statement::REASON_UNSUPPORTED_STATEMENT );
		$this->assertSame( 'parse_failure', Statement::REASON_PARSE_FAILURE );
		$this->assertSame( 'open', Statement::TRANSACTION_OPEN );
		$this->assertSame( 'close', Statement::TRANSACTION_CLOSE );
	}

	public function test_statement_is_immutable_and_built_only_by_parse() {
		$class = new ReflectionClass( Statement::class );

		$this->assertTrue( $class->isFinal() );
		$this->assertTrue( $class->getConstructor()->isPrivate() );
		foreach ( $class->getProperties() as $property ) {
			$this->assertTrue( $property->isPrivate(), $property->getName() . ' is not private' );
		}

		$public_methods = array_map(
			static function ( ReflectionMethod $method ) {
				return $method->getName();
			},
			$class->getMethods( ReflectionMethod::IS_PUBLIC )
		);
		sort( $public_methods );
		$this->assertSame(
			array( 'get_class', 'get_columns', 'get_reasons', 'get_set_columns', 'get_set_columns_from_values', 'get_table', 'get_transaction', 'get_values', 'get_where', 'parse', 'quote_identifier', 'sets_autocommit' ),
			$public_methods
		);
	}

	public function test_statement_depends_on_no_wordpress_or_wp_cli_code() {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/Statement.php' );

		$this->assertStringNotContainsString( 'wpdb', $source );
		$this->assertStringNotContainsString( 'WP_CLI', $source );
		$this->assertStringNotContainsString( 'apply_filters', $source );
		$this->assertStringNotContainsString( 'esc_sql', $source );
	}

	public function test_statement_runs_no_preg_function() {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/Statement.php' );

		$this->assertStringNotContainsString( 'preg_', $source, 'A preg_* call on statement text can fail on large input. If one is added, it must turn NULL or false into parse_failure.' );
	}

	/**
	 * @dataProvider statements_that_pcre_limits_would_break
	 */
	public function test_classification_does_not_depend_on_pcre_limits( $sql, $expected_class ) {
		$jit             = ini_get( 'pcre.jit' );
		$backtrack_limit = ini_get( 'pcre.backtrack_limit' );
		$recursion_limit = ini_get( 'pcre.recursion_limit' );
		ini_set( 'pcre.jit', '0' );
		ini_set( 'pcre.backtrack_limit', '1' );
		ini_set( 'pcre.recursion_limit', '1' );

		try {
			$statement = Statement::parse( $sql );
		} finally {
			ini_set( 'pcre.jit', $jit );
			ini_set( 'pcre.backtrack_limit', $backtrack_limit );
			ini_set( 'pcre.recursion_limit', $recursion_limit );
		}

		$this->assertSame( $expected_class, $statement->get_class() );
		$this->assertNotContains( Statement::REASON_PARSE_FAILURE, $statement->get_reasons() );
	}

	public static function statements_that_pcre_limits_would_break() {
		$literal = str_repeat( 'a\\\'b', 20000 );
		return array(
			'update with long escaped literal' => array( "UPDATE wp_options SET option_value = '$literal' WHERE option_id = 1", Statement::UPDATE ),
			'delete'                           => array( 'DELETE FROM wp_posts WHERE ID = 1', Statement::DELETE ),
			'write disguised behind comments'  => array( "/* SELECT */ UPDATE wp_posts SET post_title = '$literal'", Statement::UPDATE ),
		);
	}

	/**
	 * @dataProvider class_reason_pairs
	 */
	public function test_each_class_carries_exactly_its_reasons( $sql, $expected_class, $expected_reasons ) {
		$statement = Statement::parse( $sql );

		$this->assertSame( $expected_class, $statement->get_class() );
		$this->assertSame( $expected_reasons, $statement->get_reasons() );
	}

	public static function class_reason_pairs() {
		return array(
			'read has no reason'           => array( 'SELECT 1', Statement::READ, array() ),
			'schema carries schema'        => array( 'DROP TABLE wp_x', Statement::SCHEMA, array( 'schema' ) ),
			'transaction carries its name' => array( 'BEGIN', Statement::TRANSACTION, array( 'transaction' ) ),
			'other is unsupported'         => array( 'LOAD DATA INFILE "x" INTO TABLE t', Statement::OTHER, array( 'unsupported_statement' ) ),
			'update without limit'         => array( 'UPDATE t SET a = 1', Statement::UPDATE, array() ),
			'delete with limit'            => array( 'DELETE FROM t LIMIT 1', Statement::DELETE, array( 'limit' ) ),
			'insert'                       => array( 'INSERT INTO t (a) VALUES (1)', Statement::INSERT, array() ),
			'upsert'                       => array( 'INSERT INTO t (a) VALUES (1) ON DUPLICATE KEY UPDATE a = 2', Statement::UPSERT, array() ),
		);
	}

	public function test_other_carries_no_table_or_where() {
		$statement = Statement::parse( 'UPDATE wp_posts p SET p.post_title = 1 WHERE p.ID = 1' );

		$this->assertSame( Statement::OTHER, $statement->get_class() );
		$this->assertNull( $statement->get_table() );
		$this->assertNull( $statement->get_where() );
		$this->assertSame( array(), $statement->get_set_columns() );
		$this->assertSame( array(), $statement->get_columns() );
		$this->assertSame( array(), $statement->get_values() );
		$this->assertNull( $statement->get_transaction() );
	}

	public function test_where_can_be_wrapped_in_parentheses_after_a_trailing_line_comment() {
		$statement = Statement::parse( "DELETE FROM wp_posts WHERE ID = 3 -- trailing\n" );

		$this->assertSame( '(' . $statement->get_where() . ')', '(ID = 3)' );
	}

	public function test_where_is_taken_from_the_original_text_not_the_masked_copy() {
		$statement = Statement::parse( "DELETE FROM wp_posts WHERE post_title = 'a `b` /* c */ \\' d' AND `my col` = 1" );

		$this->assertSame( "post_title = 'a `b` /* c */ \\' d' AND `my col` = 1", $statement->get_where() );
	}

	public function test_insert_values_keep_binary_bytes() {
		$bytes     = "\x00\x01\xff\xfe\x80";
		$statement = Statement::parse( "INSERT INTO t (a) VALUES ('" . addslashes( $bytes ) . "')" );

		$this->assertSame( Statement::INSERT, $statement->get_class() );
		$this->assertSame( array( $bytes ), $statement->get_values() );
	}

	public function test_insert_values_with_invalid_utf8_around_quotes_are_split_at_the_quotes_only() {
		$statement = Statement::parse( "INSERT INTO t (a, b) VALUES ('\xc3', '\xa9\\'')" );

		$this->assertSame( array( "\xc3", "\xa9'" ), $statement->get_values() );
	}

	/**
	 * @dataProvider read_prefixes
	 */
	public function test_read_prefixes_are_reads( $sql ) {
		$this->assertSame( Statement::READ, Statement::parse( $sql )->get_class() );
	}

	public static function read_prefixes() {
		return array(
			'select'             => array( 'SELECT 1' ),
			'select lower'       => array( 'select 1' ),
			'select tab'         => array( "SELECT\t1" ),
			'select parenthesis' => array( 'SELECT(1)' ),
			'select quote'       => array( "SELECT'a'" ),
			'show'               => array( 'SHOW TABLES' ),
			'describe'           => array( 'DESCRIBE t' ),
			'desc'               => array( 'DESC t' ),
			'explain'            => array( 'EXPLAIN SELECT 1' ),
			'explain format'     => array( 'EXPLAIN FORMAT=JSON SELECT 1' ),
			'leading whitespace' => array( "\n\r\t SELECT 1" ),
			'leading comments'   => array( "/**/#x\n-- y\n--\tz\n/* a */SELECT 1" ),
			'select keyword end' => array( 'SELECT' ),
		);
	}

	/**
	 * @dataProvider not_reads
	 */
	public function test_statements_that_only_look_like_reads_are_not_reads( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertNotSame( Statement::READ, $statement->get_class() );
		$this->assertNotSame( array(), $statement->get_reasons() );
	}

	public static function not_reads() {
		return array(
			'identifier character after select' => array( 'SELECT_x' ),
			'dollar after select'               => array( 'SELECT$x' ),
			'multibyte after select'            => array( "SELECT\xc3\xa9" ),
			'show prefix of longer word'        => array( 'SHOWS' ),
			'explain analyze'                   => array( 'EXPLAIN ANALYZE SELECT 1' ),
			'explain then comment analyze'      => array( "EXPLAIN -- x\nANALYZE SELECT 1" ),
			'desc analyze'                      => array( 'DESC ANALYZE SELECT 1' ),
			'leading parenthesis'               => array( '(SELECT 1)' ),
			'with'                              => array( 'WITH a AS (SELECT 1) SELECT * FROM a' ),
			'unterminated leading comment'      => array( '/* SELECT 1' ),
			'executable leading comment'        => array( '/*!SELECT 1*/ DELETE FROM t' ),
			'mariadb executable leading'        => array( '/*M!SELECT 1*/ DELETE FROM t' ),
			'double dash without space'         => array( "--SELECT\nDELETE FROM t" ),
			'executable comment after explain'  => array( 'EXPLAIN /*!ANALYZE */ SELECT 1' ),
			'empty'                             => array( '' ),
		);
	}

	public function test_double_dash_followed_by_a_control_character_starts_a_comment() {
		$statement = Statement::parse( "DELETE FROM t WHERE a = 1 --\x01 LIMIT 1" );

		$this->assertSame( 'a = 1', $statement->get_where() );
		$this->assertSame( array(), $statement->get_reasons() );
	}

	public function test_hash_comment_ends_at_the_newline() {
		$statement = Statement::parse( "DELETE FROM t # comment\nWHERE a = 1" );

		$this->assertSame( 'a = 1', $statement->get_where() );
	}

	public function test_block_comment_that_looks_closed_by_its_own_opener_is_unterminated() {
		$this->assertSame( Statement::OTHER, Statement::parse( 'DELETE FROM t /*/ WHERE a = 1' )->get_class() );
	}

	public function test_set_columns_are_listed_once_in_statement_order() {
		$statement = Statement::parse( 'UPDATE t SET b = 1, a = 2, `b` = 3, t.a = 4' );

		$this->assertSame( array( 'b', 'a' ), $statement->get_set_columns() );
	}

	public function test_quote_identifier_wraps_the_name_in_backticks() {
		$this->assertSame( '`wp_posts`', Statement::quote_identifier( 'wp_posts' ) );
		$this->assertSame( '`my table`', Statement::quote_identifier( 'my table' ) );
	}

	public function test_quote_identifier_doubles_inner_backticks() {
		$this->assertSame( '`a``b`', Statement::quote_identifier( 'a`b' ) );
		$this->assertSame( '````', Statement::quote_identifier( '`' ) );
	}

	public function test_quote_identifier_accepts_64_multibyte_characters() {
		$name = str_repeat( "\xc3\xa9", 64 );

		$this->assertSame( "`$name`", Statement::quote_identifier( $name ) );
	}

	/**
	 * @dataProvider invalid_identifiers
	 */
	public function test_quote_identifier_rejects_invalid_names( $name ) {
		$this->expectException( InvalidArgumentException::class );

		Statement::quote_identifier( $name );
	}

	public static function invalid_identifiers() {
		return array(
			'empty'                   => array( '' ),
			'nul byte'                => array( "wp_\x00posts" ),
			'65 characters'           => array( str_repeat( 'a', 65 ) ),
			'65 multibyte characters' => array( str_repeat( "\xc3\xa9", 65 ) ),
		);
	}

	public function test_quoted_identifier_round_trips_through_parse() {
		$name      = 'odd `name` here';
		$statement = Statement::parse( 'DELETE FROM ' . Statement::quote_identifier( $name ) . ' WHERE 1' );

		$this->assertSame( $name, $statement->get_table() );
	}

	/**
	 * @dataProvider large_statements
	 */
	public function test_large_statement_is_classified_within_time_and_memory_limits( $shape, $size, $time_limit ) {
		list( $statement_sql, $expected ) = self::$shape( $size );
		$length                           = strlen( $statement_sql );
		$this->assertGreaterThanOrEqual( $size, $length );

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$memory_before = memory_get_usage();
		$start         = microtime( true );

		$statement = Statement::parse( $statement_sql );

		$seconds     = microtime( true ) - $start;
		$memory_used = memory_get_peak_usage() - $memory_before;

		fwrite(
			STDERR,
			sprintf(
				"\nStatement::parse() on %s, %.1f MB: %.0f ms, peak memory growth %.1f MB (%.2f times the statement)\n",
				$shape,
				$length / 1048576,
				$seconds * 1000,
				$memory_used / 1048576,
				$memory_used / $length
			)
		);

		$this->assertSame( $expected['class'], $statement->get_class() );
		$this->assertSame( $expected['table'], $statement->get_table() );
		$this->assertSame( $expected['set_columns'], $statement->get_set_columns() );
		$this->assertTrue( $expected['where'] === $statement->get_where(), 'The WHERE differs from the expected one.' );
		$this->assertTrue( $expected['values'] === $statement->get_values(), 'The values differ from the expected ones.' );
		$this->assertSame( array(), $statement->get_reasons() );
		$this->assertLessThan( $time_limit, $seconds );
		$this->assertLessThan( 5 * $length, $memory_used );
	}

	/**
	 * Time grows with the number of tokens, not with the number of bytes: a
	 * 16 MB literal is one token, a 16 MB IN list is millions.
	 */
	public static function large_statements() {
		return array(
			'1 MB single literal'                    => array( 'single_literal_update', 1048576, 2.0 ),
			'16 MB single literal'                   => array( 'single_literal_update', 16777216, 2.0 ),
			'16 MB IN list of empty strings'         => array( 'empty_string_in_list_delete', 16777216, 10.0 ),
			'16 MB of empty comments'                => array( 'empty_comments_update', 16777216, 10.0 ),
			'16 MB of newline escapes'               => array( 'newline_escapes_insert', 16777216, 10.0 ),
			'16 MB IN list of numbers'               => array( 'number_in_list_delete', 16777216, 10.0 ),
			'16 MB of parentheses'                   => array( 'nested_parentheses_delete', 16777216, 10.0 ),
			'16 MB IN list of identifiers'           => array( 'identifier_in_list_delete', 16777216, 10.0 ),
			'16 MB OR chain'                         => array( 'or_chain_delete', 16777216, 10.0 ),
			'16 MB IN list of qualified identifiers' => array( 'qualified_identifier_in_list_delete', 16777216, 10.0 ),
		);
	}

	private static function expected( $statement_class, $table, $where, $set_columns = array(), $values = array() ) {
		return array(
			'class'       => $statement_class,
			'table'       => $table,
			'where'       => $where,
			'set_columns' => $set_columns,
			'values'      => $values,
		);
	}

	/**
	 * An update_option() of a large serialized array, escaped as wpdb escapes
	 * it: every double quote of the serialized data gets a backslash.
	 *
	 * Built by appending to one string, so that building it needs less memory
	 * than parsing it. PHP before 8.2 cannot reset the peak, and an array of
	 * many small strings would hide the parser's own peak.
	 */
	private static function single_literal_update( $size ) {
		$elements = '';
		$index    = 0;
		do {
			$item      = "Line $index: it's \"quoted\"; WHERE LIMIT 1 /* not a comment */ -- # Z\xC3\xBCrich \xF0\x9F\x98\x80";
			$elements .= addslashes( "i:$index;" . serialize( $item ) );
			++$index;
			$length = strlen( $elements );
		} while ( $length < $size );

		return array(
			"UPDATE `wp_options` SET `option_value` = 'a:$index:{" . $elements . "}', `autoload` = 'off' WHERE `option_name` = 'large_option'",
			self::expected( Statement::UPDATE, 'wp_options', "`option_name` = 'large_option'", array( 'option_value', 'autoload' ) ),
		);
	}

	private static function empty_string_in_list_delete( $size ) {
		$where = 'post_name IN (' . str_repeat( "'', ", (int) ( $size / 4 ) ) . "'')";
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	private static function empty_comments_update( $size ) {
		$comments = str_repeat( '/**/', (int) ( $size / 8 ) );
		return array(
			"UPDATE wp_posts SET post_status = 'draft' $comments WHERE ID = 1 $comments",
			self::expected( Statement::UPDATE, 'wp_posts', 'ID = 1', array( 'post_status' ) ),
		);
	}

	private static function newline_escapes_insert( $size ) {
		$count = (int) ( $size / 2 );
		return array(
			"INSERT INTO wp_options (option_name, option_value) VALUES ('large_option', '" . str_repeat( '\\n', $count ) . "')",
			self::expected( Statement::INSERT, 'wp_options', null, array(), array( 'large_option', str_repeat( "\n", $count ) ) ),
		);
	}

	private static function number_in_list_delete( $size ) {
		$numbers = '1';
		$next    = 2;
		do {
			$numbers .= ',' . $next;
			++$next;
			$length = strlen( $numbers );
		} while ( $length < $size );
		$where = "ID IN ($numbers)";
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	private static function nested_parentheses_delete( $size ) {
		$depth = (int) ( $size / 2 );
		$where = str_repeat( '(', $depth ) . 'ID = 1' . str_repeat( ')', $depth );
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	private static function identifier_in_list_delete( $size ) {
		$where = 'ID IN (' . str_repeat( 'a,', (int) ( $size / 2 ) ) . 'a)';
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	private static function or_chain_delete( $size ) {
		$where = 'a=1' . str_repeat( ' OR a=1', (int) ( $size / 7 ) );
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	private static function qualified_identifier_in_list_delete( $size ) {
		$where = 'ID IN (' . str_repeat( 'wp_posts.a,', (int) ( $size / 11 ) ) . 'wp_posts.a)';
		return array(
			'DELETE FROM wp_posts WHERE ' . $where,
			self::expected( Statement::DELETE, 'wp_posts', $where ),
		);
	}

	public function test_distinct_set_columns_stay_fast_for_80000_columns() {
		$assignments = array();
		for ( $index = 0; $index < 80000; $index++ ) {
			$assignments[] = "c$index = 1";
		}
		$statement_sql = 'UPDATE wp_example SET ' . implode( ', ', $assignments ) . ', c0 = 2 WHERE id = 1';

		$start     = microtime( true );
		$statement = Statement::parse( $statement_sql );
		$seconds   = microtime( true ) - $start;

		$this->assertSame( Statement::UPDATE, $statement->get_class() );
		$this->assertCount( 80000, $statement->get_set_columns() );
		$this->assertSame( 'c79999', $statement->get_set_columns()[79999] );
		$this->assertLessThan( 2.0, $seconds );
	}

	public function data_upsert_assignments_and_the_columns_kept_from_values() {
		return array(
			'add_option shape'              => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('a', 'b', 'on') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", array( 'option_name', 'option_value', 'autoload' ) ),
			'lower case and no backticks'   => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') on duplicate key update option_name = values(OPTION_NAME)", array( 'option_name' ) ),
			'literal'                       => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') ON DUPLICATE KEY UPDATE option_name = 'c'", array() ),
			'VALUES of another column'      => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') ON DUPLICATE KEY UPDATE option_name = VALUES(option_value)", array() ),
			'VALUES in a longer expression' => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name) || 'x'", array() ),
			'second assignment of a column' => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_name = 'c'", array() ),
			'mixed'                         => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), option_name = CONCAT('x', option_name)", array( 'option_value' ) ),
		);
	}

	/**
	 * @dataProvider data_upsert_assignments_and_the_columns_kept_from_values
	 */
	public function test_set_columns_from_values_lists_only_columns_assigned_values_of_themselves( $sql, $expected_columns ) {
		$this->assertSame( $expected_columns, Statement::parse( $sql )->get_set_columns_from_values() );
	}

	public function data_transaction_statements_and_whether_they_set_autocommit() {
		return array(
			'SET autocommit = 0'                       => array( 'SET autocommit = 0', true ),
			'SET SESSION autocommit = 1'               => array( 'SET SESSION autocommit = 1', true ),
			'SET @@autocommit = OFF'                   => array( 'SET @@autocommit = OFF', true ),
			'SET with another variable'                => array( "SET autocommit = 1, sql_mode = ''", true ),
			'START TRANSACTION'                        => array( 'START TRANSACTION', false ),
			'BEGIN'                                    => array( 'BEGIN', false ),
			'COMMIT'                                   => array( 'COMMIT', false ),
			'ROLLBACK'                                 => array( 'ROLLBACK', false ),
			'SET NAMES is not a transaction statement' => array( 'SET NAMES utf8mb4', false ),
		);
	}

	/**
	 * @dataProvider data_transaction_statements_and_whether_they_set_autocommit
	 */
	public function test_sets_autocommit_tells_set_autocommit_apart_from_other_transaction_control( $sql, $expected ) {
		$this->assertSame( $expected, Statement::parse( $sql )->sets_autocommit() );
	}
}
