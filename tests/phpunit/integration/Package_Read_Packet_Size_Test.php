<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.PHP.IniSet.memory_limit_Disallowed -- Test statements on test tables named by the test itself; the statements need more memory than the default.

/**
 * The before-image read repeats the statement's `WHERE`. A statement that
 * the server accepts, because it is just below `max_allowed_packet`, must
 * not turn into a package read the server refuses: the server drops the
 * connection for such a packet, and wpdb connects again, which loses the
 * command's session (user variables, an open transaction).
 */
final class Package_Read_Packet_Size_Test extends Recording_Test_Case {

	private $memory_limit_before = null;

	public function set_up() {
		parent::set_up();
		$this->memory_limit_before = ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '2048M' );
	}

	public function tear_down() {
		parent::tear_down();
		ini_set( 'memory_limit', $this->memory_limit_before );
	}

	/**
	 * An UPDATE of row 1 whose WHERE holds most of the statement, $room bytes below max_allowed_packet.
	 */
	private function update_near_the_packet_limit( $table_name, $room ) {
		global $wpdb;
		$max_allowed_packet = (int) $wpdb->get_var( 'SELECT @@SESSION.max_allowed_packet' );
		$start              = "UPDATE {$table_name} SET v = 'changed' WHERE id = 1 OR v = '";
		$end                = "'";
		return $start . str_repeat( 'a', $max_allowed_packet - $room - strlen( $start ) - strlen( $end ) ) . $end;
	}

	public function test_a_statement_just_below_max_allowed_packet_keeps_the_commands_session() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'packet', 3 );
		$update     = $this->update_near_the_packet_limit( $table_name, 64 );

		// Without recording the server runs it on the same connection.
		$connection_id = $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$wpdb->query( 'SET @undo_test_marker = 42' );
		$this->assertSame( 1, $wpdb->query( $update ) );
		$this->assertSame( $connection_id, $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
		$this->assertSame( '42', $wpdb->get_var( 'SELECT @undo_test_marker' ) );
		$wpdb->query( "UPDATE {$table_name} SET v = 'value 1' WHERE id = 1" );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( $update ), (string) $wpdb->last_error );
		$connection_after = $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$marker_after     = $wpdb->get_var( 'SELECT @undo_test_marker' );
		$recorder->close();

		$this->assertSame( $connection_id, $connection_after, 'The connection was dropped and opened again.' );
		$this->assertSame( '42', $marker_after, 'The session lost its user variable.' );
		$entry = $this->only_entry();
		// The rows could not be read with this WHERE, so the entry cannot hold them.
		$this->assertSame( Journal::STATUS_PARTIAL, $entry['status'] );
	}

	public function test_a_statement_just_below_max_allowed_packet_inside_a_transaction_keeps_the_transaction() {
		global $wpdb;
		$table_name = $this->create_numbered_table( 'packet_tx', 3 );
		$update     = $this->update_near_the_packet_limit( $table_name, 64 );

		$recorder = $this->started_recorder();
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "UPDATE {$table_name} SET v = 'in transaction' WHERE id = 3" );
		$this->assertSame( 1, $wpdb->query( $update ), (string) $wpdb->last_error );
		$wpdb->query( 'ROLLBACK' );
		$recorder->close();

		// Without recording the ROLLBACK takes back both updates.
		$this->assertSame( 'value 3', $this->rows_of( $table_name )[2]['v'], 'The first update was committed outside the transaction or lost with the connection.' );
		$this->assertSame( 'value 1', $this->rows_of( $table_name )[0]['v'], 'The second update ran outside the transaction and was not rolled back.' );
	}
}
