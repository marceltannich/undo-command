<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * The package takes its own queries out of `$wpdb->queries` again, so that a
 * command and a profiler see only the command's queries. `$wpdb->num_queries`
 * (get_num_queries()) is the same count without SAVEQUERIES; it should not
 * count the package's queries either.
 */
final class Query_Count_Seen_By_Command_Test extends Recording_Test_Case {

	private function queries_of_command( $table_name ) {
		global $wpdb;
		$before = get_num_queries();
		$wpdb->query( "UPDATE {$table_name} SET v = 'changed' WHERE id <= 2" );
		$wpdb->query( "DELETE FROM {$table_name} WHERE id = 3" );
		$wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
		return get_num_queries() - $before;
	}

	public function test_get_num_queries_counts_only_the_commands_queries() {
		$table_name = $this->create_numbered_table( 'numq', 3 );
		$without    = $this->queries_of_command( $table_name );
		$this->assertSame( 3, $without, 'Fixture: three queries without recording.' );

		global $wpdb;
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (3, 'value 3')" );
		$this->started_recorder();
		$this->assertSame( $without, $this->queries_of_command( $table_name ), 'get_num_queries() counted the package\'s own queries.' );
	}
}
