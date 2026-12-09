<?php

namespace Tannich\Undo_Command\Tests\Integration;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * Under REPEATABLE READ, InnoDB fixes a transaction's snapshot at its first
 * plain read of a table, not at START TRANSACTION and not at an UPDATE,
 * which reads with locks. A before-image read inside the command's
 * transaction is such a plain read. It must not move the snapshot: the
 * command's own reads later in the transaction see what they see without
 * the package.
 */
final class Transaction_Snapshot_Test extends Recording_Test_Case {

	private $isolation_before = null;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// MariaDB before 11.1 names the variable tx_isolation.
		$this->isolation_before = $wpdb->get_var( self::is_mariadb() ? 'SELECT @@SESSION.tx_isolation' : 'SELECT @@SESSION.transaction_isolation' );
		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
	}

	public function tear_down() {
		global $wpdb;
		parent::tear_down();
		if ( null !== $this->isolation_before ) {
			// Both servers accept the level in this form, e.g. REPEATABLE READ for REPEATABLE-READ.
			$level = str_replace( '-', ' ', strtoupper( (string) $this->isolation_before ) );
			if ( in_array( $level, array( 'READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE' ), true ) ) {
				$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $level );
			}
		}
	}

	/**
	 * Runs the command's transaction and returns what its read of row 2 saw.
	 */
	private function run_transaction( $table_name, $second ) {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET v = 'by the command' WHERE id = 1" ) );
		// Another process commits a change to another row.
		$second->query( "UPDATE {$table_name} SET v = 'by another process' WHERE id = 2" );
		$seen = $wpdb->get_var( "SELECT v FROM {$table_name} WHERE id = 2" );
		$wpdb->query( 'COMMIT' );
		return $seen;
	}

	public function test_a_before_image_read_inside_a_transaction_does_not_fix_the_commands_snapshot_early() {
		$table_name = $this->create_numbered_table( 'snapshot', 2 );
		$second     = $this->second_connection();

		// Without recording: the snapshot starts at the SELECT and sees the other change.
		$this->assertSame( 'by another process', $this->run_transaction( $table_name, $second ) );
		$second->query( "UPDATE {$table_name} SET v = CONCAT('value ', id)" );

		$recorder = $this->started_recorder();
		$seen     = $this->run_transaction( $table_name, $second );
		$recorder->close();
		$second->close();

		$this->assertSame( 'by another process', $seen, 'The command read an older snapshot than it does without the package.' );
	}
}
