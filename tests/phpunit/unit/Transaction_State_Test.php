<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Statement;
use Tannich\Undo_Command\Transaction_State;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class Transaction_State_Test extends TestCase {

	private static function after( array $statements, Transaction_State $state = null ) {
		$state = null === $state ? new Transaction_State() : $state;
		foreach ( $statements as $sql ) {
			$state->apply( Statement::parse( $sql ), Transaction_State::may_open_unseen( $sql ), false );
		}
		return $state;
	}

	public function test_nothing_is_open_at_the_start() {
		$this->assertFalse( ( new Transaction_State() )->may_be_open() );
	}

	public function test_start_transaction_opens_and_commit_or_rollback_closes() {
		$this->assertTrue( self::after( array( 'START TRANSACTION' ) )->may_be_open() );
		$this->assertFalse( self::after( array( 'START TRANSACTION', 'COMMIT' ) )->may_be_open() );
		$this->assertFalse( self::after( array( 'BEGIN', 'ROLLBACK' ) )->may_be_open() );
		$this->assertTrue( self::after( array( 'START TRANSACTION', 'COMMIT AND CHAIN' ) )->may_be_open() );
	}

	public function test_autocommit_off_outlives_commit_and_rollback() {
		$this->assertTrue( self::after( array( 'SET autocommit = 0', 'COMMIT' ) )->may_be_open() );
		$this->assertTrue( self::after( array( 'SET autocommit = 0', 'ROLLBACK' ) )->may_be_open() );
		$this->assertFalse( self::after( array( 'SET autocommit = 0', 'SET autocommit = 1' ) )->may_be_open() );
	}

	public function test_autocommit_on_also_ends_an_explicit_transaction() {
		$this->assertFalse( self::after( array( 'START TRANSACTION', 'SET autocommit = 1' ) )->may_be_open() );
	}

	public function test_a_failed_commit_keeps_the_transaction_open() {
		$state = self::after( array( 'START TRANSACTION' ) );
		$state->apply( Statement::parse( 'COMMIT' ), false, true );

		$this->assertTrue( $state->may_be_open() );
	}

	public function test_other_statements_make_the_state_unknown_for_good_but_a_set_does_not() {
		$this->assertTrue( self::after( array( 'CALL p()', 'COMMIT' ) )->may_be_open() );
		$this->assertFalse( self::after( array( 'SET @a = 1', 'SET NAMES utf8mb4' ) )->may_be_open() );
	}

	public function test_the_servers_autocommit_is_taken_over() {
		$state = new Transaction_State();
		$state->note_server_autocommit( false );
		$this->assertTrue( $state->may_be_open() );

		$state->note_server_autocommit( true );
		$this->assertFalse( $state->may_be_open() );
	}

	public function test_the_packages_rollback_ends_an_explicit_or_unknown_transaction_but_not_autocommit_off() {
		$state = self::after( array( 'CALL p()', 'START TRANSACTION' ) );
		$state->note_rollback();
		$this->assertFalse( $state->may_be_open() );

		$state = self::after( array( 'SET autocommit = 0' ) );
		$state->note_rollback();
		$this->assertTrue( $state->may_be_open() );
	}

	public function test_a_write_of_class_other_cannot_open_a_transaction() {
		$this->assertFalse( self::after( array( "UPDATE wp_options SET option_value = FOUND_ROWS() WHERE option_name = 'a'", 'INSERT INTO t SELECT * FROM u', 'DELETE a, b FROM a JOIN b', 'REPLACE INTO t VALUES (1)' ) )->may_be_open() );
	}

	public function test_a_statement_behind_a_leading_comment_counts_as_unknown() {
		$this->assertTrue( self::after( array( '/* x */ SET @a = 1' ) )->may_be_open() );
	}

	public function data_statements_and_whether_they_may_open_a_transaction_unseen() {
		return array(
			'user variable'                             => array( 'SET @a = 1', false ),
			'SET NAMES without a space'                 => array( '  set@a=1', false ),
			'UPDATE'                                    => array( 'UPDATE t SET a = FOUND_ROWS()', false ),
			'CALL'                                      => array( "\nCALL p()", true ),
			'leading comment'                           => array( '/* x */ SET @a = 1', true ),
			'completion_type'                           => array( "SET completion_type = 'CHAIN'", true ),
			'completion_type with other variable'       => array( 'SET @a = 1, @@session.COMPLETION_TYPE = 1', true ),
			'SET STATEMENT FOR UPDATE'                  => array( "SET STATEMENT sql_mode = '' FOR UPDATE t SET a = 1", false ),
			'SET STATEMENT FOR CALL'                    => array( "SET STATEMENT sql_mode = '' FOR CALL p()", true ),
			'SET STATEMENT FOR EXECUTE IMMEDIATE'       => array( "SET STATEMENT sql_mode = '' FOR EXECUTE IMMEDIATE 'SET autocommit = 0'", true ),
			'FOR CALL hidden after FOR UPDATE'          => array( "SET STATEMENT sql_mode = '' FOR UPDATE t SET a = 'x FOR CALL p()'", true ),
			'STATEMENT behind a comment'                => array( 'SET/*c*/STATEMENT a=1 FOR CALL p()', true ),
			'STATEMENT behind a comment and FOR UPDATE' => array( 'SET /* c */ STATEMENT a=1 FOR UPDATE t SET b = 1', true ),
		);
	}

	/**
	 * @dataProvider data_statements_and_whether_they_may_open_a_transaction_unseen
	 */
	public function test_statements_of_class_other_count_by_their_effect( $sql, $expected ) {
		$this->assertSame( $expected, Transaction_State::may_open_unseen( $sql ) );
	}

	public function test_may_open_says_before_a_statement_runs_whether_a_transaction_may_be_open_after_it() {
		$statements = array(
			'START TRANSACTION'                    => true,
			'BEGIN'                                => true,
			'SET autocommit = 0'                   => true,
			'XA START \'x\''                       => true,
			'CALL some_procedure()'                => true,
			'LOCK TABLES wp_posts WRITE'           => true,
			'/* note */ SET @a = 1'                => true,
			'SET SESSION completion_type = 1'      => true,
			'COMMIT'                               => false,
			'ROLLBACK'                             => false,
			'SET autocommit = 1'                   => false,
			'SET @a = 1'                           => false,
			'UPDATE wp_posts SET post_title = \'a\' WHERE ID = 1' => false,
			'INSERT INTO wp_posts (ID) VALUES (5)' => false,
			'SELECT 1'                             => false,
		);
		foreach ( $statements as $sql => $expected ) {
			$this->assertSame( $expected, Transaction_State::may_open( Statement::parse( $sql ), $sql ), $sql );
			$this->assertSame( self::after( array( $sql ) )->may_be_open(), Transaction_State::may_open( Statement::parse( $sql ), $sql ), $sql );
		}
	}
}
