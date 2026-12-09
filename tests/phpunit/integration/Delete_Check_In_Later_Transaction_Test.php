<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * A recorded DELETE outside a transaction is followed by a check that the
 * rows it read are gone. When that check has to wait (the DELETE left
 * warnings the command may still read), it must not run later inside a
 * transaction the command opened since: under REPEATABLE READ its read of
 * the table would fix the command's snapshot early, which design.md
 * "Transactions inside a command" rules out for every package read.
 */
final class Delete_Check_In_Later_Transaction_Test extends Recording_Test_Case {

	private $isolation_before = null;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->isolation_before = $wpdb->get_var( self::is_mariadb() ? 'SELECT @@SESSION.tx_isolation' : 'SELECT @@SESSION.transaction_isolation' );
		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
	}

	public function tear_down() {
		global $wpdb;
		parent::tear_down();
		if ( null !== $this->isolation_before ) {
			$level = str_replace( '-', ' ', strtoupper( (string) $this->isolation_before ) );
			if ( in_array( $level, array( 'READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE' ), true ) ) {
				$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $level );
			}
		}
	}

	/**
	 * Runs the command and returns what its read of row 2 inside the transaction saw.
	 */
	private function run_command( $table_name, $second ) {
		global $wpdb;
		// Deletes row 1 and leaves a warning: '1x' is compared as a number.
		$this->assertSame( 1, $wpdb->query( "DELETE FROM {$table_name} WHERE id = '1x'" ), $wpdb->last_error );
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( 'SET @undo_test_marker = 1' );
		// Another process commits a change to another row before the command's first read.
		$second->query( "UPDATE {$table_name} SET v = 'by another process' WHERE id = 2" );
		$seen = $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 2" );
		$wpdb->query( 'COMMIT' );
		return $seen;
	}

	public function test_the_check_after_a_delete_does_not_fix_the_snapshot_of_a_transaction_opened_later() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'gonesnap', 3 );
		$second     = $this->second_connection();

		$this->assertSame( 'by another process', $this->run_command( $table_name, $second ), 'Fixture: without recording, the snapshot starts at the SELECT.' );
		$second->query( "UPDATE {$table_name} SET v = CONCAT('value ', id)" );
		$wpdb->query( "INSERT INTO {$table_name} (id, v) VALUES (1, 'value 1')" );

		$seen_queries = array();
		$this->add_probe(
			function ( $query ) use ( &$seen_queries, $table_name ) {
				if ( ( false !== strpos( (string) $query, '/* undo-command */' ) && false !== strpos( (string) $query, $table_name ) ) || 0 === strpos( (string) $query, 'START TRANSACTION' ) || 0 === strpos( (string) $query, 'SET @undo_test_b' ) ) {
					$seen_queries[] = $query;
				}
				return $query;
			}
		);

		$recorder = $this->started_recorder();
		$seen     = $this->run_command( $table_name, $second );
		$recorder->close();
		$second->close();

		$this->assertSame( 'by another process', $seen, 'A package read inside the command\'s transaction fixed its snapshot early. Package reads of the table and the transaction statements, in order: ' . implode( ' | ', $seen_queries ) );
	}
}
