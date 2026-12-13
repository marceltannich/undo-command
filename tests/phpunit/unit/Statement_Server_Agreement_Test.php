<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Statements on which the tokenizer and MySQL disagree.
 *
 * Every statement here was run against MySQL 8.0 and MariaDB 10.6; the
 * comment on each case says what the server did. The tests do not prescribe
 * one answer where two are safe: a statement may always come back as `other`
 * or with a reason. What they forbid is a write that comes back clean (no
 * reasons) with a `WHERE` that selects other rows than the server writes.
 */
final class Statement_Server_Agreement_Test extends TestCase {

	/**
	 * Asserts that a clean update or delete carries exactly the expected WHERE; a partial result is accepted.
	 *
	 * @param string      $sql            Statement.
	 * @param string|null $expected_where WHERE the server applies, null for the whole table.
	 */
	private function assert_where_is_right_or_partial( $sql, $expected_where ) {
		$statement = Statement::parse( $sql );

		$this->assertNotSame( Statement::READ, $statement->get_class(), $sql );
		if ( array() !== $statement->get_reasons() ) {
			return;
		}
		$this->assertContains( $statement->get_class(), array( Statement::UPDATE, Statement::DELETE ), $sql );
		$this->assertSame( $expected_where, $statement->get_where(), $sql );
	}

	/**
	 * User variables whose name is a keyword: `@where`, `@limit`, `@order`.
	 *
	 * MySQL reads `@where` as one token, a user variable. The tokenizer reads
	 * `@` and then the keyword WHERE, so the `SET` expression ends early.
	 *
	 * @return array
	 */
	public static function keyword_user_variables() {
		return array(
			// MariaDB 10.6: 2 of 2 rows changed. Parsed as WHERE "+ 0", which selects no row.
			'@where in SET, no WHERE'   => array( 'UPDATE wp_postmeta SET meta_value = @where + 0', null ),
			// Parsed WHERE starts with the keyword WHERE: not valid inside parentheses.
			'@where in SET, real WHERE' => array( 'UPDATE wp_postmeta SET meta_value = @where WHERE meta_id = 5', 'meta_id = 5' ),
			// Parsed WHERE "- 1 WHERE meta_id = 5".
			'@where in SET, arithmetic' => array( 'UPDATE wp_postmeta SET meta_value = @where - 1 WHERE meta_id = 5', 'meta_id = 5' ),
			// User variable names may contain a dot: @a.where is one variable.
			'@a.where in SET, no WHERE' => array( 'UPDATE wp_postmeta SET meta_value = @a.where + 0', null ),
		);
	}

	/**
	 * @dataProvider keyword_user_variables
	 */
	public function test_keyword_named_user_variable_does_not_end_the_set_list( $sql, $expected_where ) {
		$this->assert_where_is_right_or_partial( $sql, $expected_where );
	}

	/**
	 * A decimal number glued to the next keyword.
	 *
	 * MySQL ends a number with a `.` or an exponent at the first letter, so
	 * `1.5WHERE` is the number 1.5 and the keyword WHERE. Verified on MySQL 8.0
	 * and MariaDB 10.6: `UPDATE t SET x = 1.5WHERE id = 1` changes one row,
	 * `DELETE FROM t WHERE id > 0.0LIMIT 1` deletes one row. The tokenizer
	 * reads `5WHERE` as one word and misses the keyword.
	 *
	 * @return array
	 */
	public static function glued_numbers() {
		return array(
			// Parsed as an update of the whole table.
			'decimal before WHERE'             => array( 'UPDATE wp_posts SET menu_order = 1.5WHERE ID = 5', 'ID = 5' ),
			'leading dot before WHERE'         => array( 'UPDATE wp_posts SET menu_order = .5WHERE ID = 5', 'ID = 5' ),
			'trailing dot before WHERE'        => array( 'UPDATE wp_posts SET menu_order = 1.WHERE ID = 5', 'ID = 5' ),
			'exponent before WHERE'            => array( 'UPDATE wp_posts SET menu_order = 1E0WHERE ID = 5', 'ID = 5' ),
			// Parsed WHERE "menu_order > 1.5ORDER BY ID": not valid inside parentheses.
			'decimal before ORDER BY in WHERE' => array( 'DELETE FROM wp_posts WHERE menu_order > 1.5ORDER BY ID', 'menu_order > 1.5' ),
		);
	}

	/**
	 * @dataProvider glued_numbers
	 */
	public function test_number_glued_to_a_keyword_ends_at_the_keyword( $sql, $expected_where ) {
		$this->assert_where_is_right_or_partial( $sql, $expected_where );
	}

	/**
	 * MySQL applies the LIMIT; the parser returns a clean delete with "ID > 0.5LIMIT 1" as WHERE and no `limit` reason.
	 */
	public function test_limit_glued_to_a_number_is_not_missed() {
		$statement = Statement::parse( 'DELETE FROM wp_posts WHERE ID > 0.5LIMIT 1' );

		$this->assertNotSame( array(), $statement->get_reasons(), 'A LIMIT that MySQL applies must never produce a clean entry.' );
	}

	/**
	 * `SET GLOBAL autocommit` changes the default for new sessions only.
	 *
	 * The open transaction of the current session stays open, so `close`
	 * would let journal writes go ahead inside the user's transaction.
	 *
	 * @return array
	 */
	public static function global_autocommit() {
		return array(
			array( 'SET GLOBAL autocommit = 1' ),
			array( 'SET @@global.autocommit = 1' ),
			array( 'SET PERSIST autocommit = ON' ),
			array( 'SET PERSIST_ONLY autocommit = 1' ),
			array( 'SET @@persist.autocommit = 1' ),
		);
	}

	/**
	 * @dataProvider global_autocommit
	 */
	public function test_global_autocommit_never_closes_the_session_transaction( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertNotSame( Statement::TRANSACTION_CLOSE, $statement->get_transaction(), $sql );
		$this->assertNotSame( array(), $statement->get_reasons(), $sql );
	}

	/**
	 * A reason must describe the statement: `limit` only when MySQL applies a LIMIT.
	 *
	 * @return array
	 */
	public static function limit_that_is_not_a_limit() {
		return array(
			// Parsed as reason limit, WHERE "ID = @".
			'@limit in WHERE'               => array( 'UPDATE wp_posts SET post_title = 1 WHERE ID = @limit' ),
			// Parsed as reason limit, WHERE null although the statement has one.
			'@limit in SET'                 => array( 'UPDATE wp_posts SET post_title = @limit WHERE ID = 1' ),
			// A keyword after a qualifying dot is a column name. Parsed as reason limit, WHERE "wp_posts.".
			'column named limit, qualified' => array( 'DELETE FROM wp_posts WHERE wp_posts.limit = 5' ),
		);
	}

	/**
	 * @dataProvider limit_that_is_not_a_limit
	 */
	public function test_limit_reason_only_for_a_real_limit( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertNotContains( Statement::REASON_LIMIT, $statement->get_reasons(), $sql );
	}

	/**
	 * Spellings of a session `autocommit` assignment that MySQL 8.0 and MariaDB 10.6 accept.
	 *
	 * Each one set `@@session.autocommit` to 0 on both servers. A system
	 * variable may have whitespace around the scope dot, and its name may be
	 * quoted in backticks.
	 *
	 * @return array
	 */
	public static function session_autocommit_off_spellings() {
		return array(
			'spaces around the scope dot' => array( 'SET @@session . autocommit = 0' ),
			'space before the scope dot'  => array( 'SET @@SESSION .autocommit = 0' ),
			'quoted name'                 => array( 'SET @@`autocommit` = 0' ),
			'quoted name with scope'      => array( 'SET @@session.`autocommit` = 0' ),
		);
	}

	/**
	 * Turning autocommit off opens a transaction; missing it lets journal writes run inside the user's transaction.
	 *
	 * @dataProvider session_autocommit_off_spellings
	 */
	public function test_every_spelling_of_autocommit_off_opens_a_transaction( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertSame( Statement::TRANSACTION, $statement->get_class(), $sql );
		$this->assertSame( Statement::TRANSACTION_OPEN, $statement->get_transaction(), $sql );
	}

	/**
	 * MariaDB 10.6 accepts a bare `@` as a user variable with an empty name (`SET @ = 2` works; MySQL 8.0 refuses it).
	 *
	 * The rule for a `WHERE` is that user variables make the statement "other".
	 */
	public function test_bare_at_sign_in_where_is_a_user_variable() {
		$statement = Statement::parse( 'DELETE FROM wp_posts WHERE ID = @ OR ID = 1' );

		$this->assertSame( Statement::OTHER, $statement->get_class() );
	}

	/**
	 * MariaDB 10.6 accepts the name of a scoped system variable as a string
	 * literal: both statements set `@@session.autocommit` to 0 there.
	 * MySQL 8.0 refuses them.
	 *
	 * @return array
	 */
	public static function quoted_session_autocommit_off() {
		return array(
			'single-quoted name' => array( "SET @@session.'autocommit' = 0" ),
			'double-quoted name' => array( 'SET @@session."autocommit" = 0' ),
		);
	}

	/**
	 * @dataProvider quoted_session_autocommit_off
	 */
	public function test_autocommit_name_in_quotes_opens_a_transaction( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertSame( Statement::TRANSACTION, $statement->get_class(), $sql );
		$this->assertSame( Statement::TRANSACTION_OPEN, $statement->get_transaction(), $sql );
	}

	/**
	 * Row limits in a subquery that are not spelled LIMIT.
	 *
	 * MariaDB 10.6 supports `OFFSET n ROWS` and `FETCH FIRST n ROWS ONLY`.
	 * Both statements ran there. Like `LIMIT` inside the WHERE, they pick
	 * rows that a second run of the WHERE need not pick again.
	 *
	 * @return array
	 */
	public static function subquery_row_limits_without_limit() {
		return array(
			'FETCH FIRST' => array( 'UPDATE wp_posts SET menu_order = 5 WHERE ID IN (SELECT ID FROM (SELECT ID FROM wp_posts ORDER BY post_date DESC FETCH FIRST 1 ROWS ONLY) d)' ),
			'OFFSET ROWS' => array( 'DELETE FROM wp_posts WHERE ID IN (SELECT ID FROM (SELECT ID FROM wp_posts ORDER BY ID OFFSET 1 ROWS) d)' ),
		);
	}

	/**
	 * @dataProvider subquery_row_limits_without_limit
	 */
	public function test_row_limit_in_a_subquery_is_never_clean( $sql ) {
		$statement = Statement::parse( $sql );

		$this->assertNotSame( array(), $statement->get_reasons(), $sql );
	}
}
