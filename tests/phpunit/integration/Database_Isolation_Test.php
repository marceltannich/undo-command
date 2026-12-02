<?php

namespace Tannich\Undo_Command\Tests\Integration;

use WP_UnitTestCase;

final class Database_Isolation_Test extends WP_UnitTestCase {

	public function test_integration_database_is_not_the_behat_database() {
		$behat_database = getenv( 'WP_CLI_TEST_DBNAME' );
		if ( false === $behat_database || '' === $behat_database ) {
			$behat_database = 'wp_cli_test';
		}

		$this->assertNotSame( $behat_database, DB_NAME, 'Behat drops and recreates its database before every scenario.' );
	}

	public function test_connected_database_is_the_configured_one() {
		global $wpdb;

		$this->assertSame( DB_NAME, $wpdb->get_var( 'SELECT DATABASE()' ) );
	}

	public function test_database_has_no_table_with_undo_in_its_name() {
		global $wpdb;

		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%undo%' ) );

		$this->assertSame( array(), $tables );
	}
}
