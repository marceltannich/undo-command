<?php

namespace Tannich\Undo_Command\Tests\Integration;

use WP_UnitTestCase;

final class Database_Connection_Test extends WP_UnitTestCase {

	public function test_wpdb_is_connected_to_mysql_and_answers_a_query() {
		global $wpdb;

		$this->assertTrue( $wpdb->check_connection( false ) );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT 1' ) );
	}
}
