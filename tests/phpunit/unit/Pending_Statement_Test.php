<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Pending_Statement;
use Tannich\Undo_Command\Statement;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * When the statement the filter saw last counts as sent, as a read arrives.
 */
final class Pending_Statement_Test extends TestCase {

	const UPDATE = "UPDATE wp_posts SET post_title = 'a' WHERE ID = 1";

	const CHECKED_UPDATE = "UPDATE wp_posts SET post_title = 'caf\u{e9}' WHERE ID = 1";

	const CHECK_READS = array(
		'exact'    => array( 'SHOW FULL COLUMNS FROM `wp_posts`' ),
		'prefixes' => array( "SELECT CONVERT( CONVERT( 'UPDATE wp_posts SET post_title = \\'caf\u{e9}\\' WHERE ID = 1' USING " ),
	);

	private static function noted( $query, $checked_by_wpdb, $last_query_before = 'SELECT 1' ) {
		$pending = new Pending_Statement();
		$pending->note( Statement::parse( $query ), $query, $last_query_before, $checked_by_wpdb ? self::CHECK_READS : array() );
		return $pending;
	}

	public function test_a_statement_is_sent_once_last_query_holds_it() {
		$this->assertFalse( self::noted( self::CHECKED_UPDATE, true )->has_not_run( self::CHECKED_UPDATE, 'SHOW FULL COLUMNS FROM `wp_posts`' ) );
	}

	public function test_a_statement_is_not_sent_while_last_query_is_the_one_from_before() {
		$this->assertTrue( self::noted( self::UPDATE, false )->has_not_run( 'SELECT 1', 'SELECT 2' ) );
	}

	public function test_an_empty_last_query_after_a_statement_wpdb_does_not_check_means_it_ran_and_was_flushed() {
		$this->assertFalse( self::noted( self::UPDATE, false )->has_not_run( '', 'SHOW FULL COLUMNS FROM `wp_posts`' ) );
	}

	public function test_wpdbs_own_check_reads_come_before_a_statement_whose_text_it_checks() {
		$pending = self::noted( self::CHECKED_UPDATE, true );

		$this->assertTrue( $pending->has_not_run( '', 'SHOW FULL COLUMNS FROM `wp_posts`' ) );
		$this->assertTrue( $pending->has_not_run( 'SHOW FULL COLUMNS FROM `wp_posts`', "SELECT CONVERT( CONVERT( 'UPDATE wp_posts SET post_title = \\'caf\u{e9}\\' WHERE ID = 1' USING ascii ) USING utf8mb4 ) AS x_0" ) );
	}

	public function test_a_read_that_only_looks_like_wpdbs_check_reads_means_a_checked_statement_ran() {
		$pending = self::noted( self::CHECKED_UPDATE, true );

		$this->assertFalse( $pending->has_not_run( '', 'SHOW FULL COLUMNS FROM wp_options' ) );
		$this->assertFalse( $pending->has_not_run( '', "SELECT CONVERT( 'x' USING latin1 )" ) );
	}

	public function test_a_checked_statement_that_wpdb_refused_is_told_apart_from_one_that_ran() {
		$pending = self::noted( self::CHECKED_UPDATE, true );

		$this->assertTrue( $pending->was_refused( self::CHECKED_UPDATE, true ) );
		$this->assertFalse( $pending->was_refused( self::CHECKED_UPDATE, false ) );
		$this->assertFalse( self::noted( self::UPDATE, false )->was_refused( self::UPDATE, true ), 'wpdb refuses only statements whose text it checks.' );
	}

	public function test_another_read_after_a_flush_means_a_checked_statement_ran() {
		$this->assertFalse( self::noted( self::CHECKED_UPDATE, true )->has_not_run( '', 'SELECT 1' ) );
	}

	public function test_take_hands_over_the_statement_once_and_ends_the_wait() {
		$pending = self::noted( 'SET autocommit = 0', false );

		$taken = $pending->take();

		$this->assertSame( Statement::TRANSACTION, $taken[0]->get_class() );
		$this->assertFalse( $pending->is_pending() );
		$this->assertNull( $pending->take() );
		$this->assertFalse( $pending->has_not_run( 'SELECT 1', 'SELECT 2' ) );
	}

	public function test_a_forgotten_statement_is_not_settled() {
		$pending = self::noted( self::UPDATE, false );

		$pending->forget();

		$this->assertFalse( $pending->is_pending() );
		$this->assertNull( $pending->take() );
	}
}
