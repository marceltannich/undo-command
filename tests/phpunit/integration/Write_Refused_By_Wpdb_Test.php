<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * wpdb refuses a statement whose text does not fit the table's character
 * set ("Could not perform query because it contains invalid data") after
 * the `query` filter ran, so the recorder has read the rows of a statement
 * that never reaches the server. The command must see exactly what it sees
 * without the package, and the entry must not hold anything that an undo
 * would get wrong.
 */
final class Write_Refused_By_Wpdb_Test extends Recording_Test_Case {

	private function run_command( $table_name ) {
		global $wpdb;
		$result         = array(
			'update'     => $wpdb->query( "UPDATE {$table_name} SET v = '\u{6F22}' WHERE id = 1" ),
			'last_error' => $wpdb->last_error,
		);
		$result['next'] = $wpdb->query( "UPDATE {$table_name} SET v = 'plain' WHERE id = 2" );
		$result['rows'] = $this->rows_of( $table_name );
		return $result;
	}

	public function test_an_update_wpdb_refuses_leaves_the_command_and_the_rows_as_without_the_package() {
		$table_name = $this->create_table( 'refused', 'id int unsigned NOT NULL, v varchar(64) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=ascii' );
		global $wpdb;
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'one'), (2, 'two')" );

		$without = $this->run_command( $table_name );
		$this->assertFalse( $without['update'], 'Fixture: wpdb refuses the statement.' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'two' WHERE id = 2" );

		$recorder = $this->started_recorder();
		$with     = $this->run_command( $table_name );
		$recorder->close();

		$this->assertSame( $without, $with, 'The command saw another result with the package.' );
		$entry   = $this->only_entry();
		$reasons = $this->reasons_of( $entry );
		$this->assertSame( array(), $reasons, 'A statement wpdb refused made the entry partial, although no row changed: ' . implode( ', ', $reasons ) );
		$this->assertSame( 'ready', $entry['status'] );
	}
}
