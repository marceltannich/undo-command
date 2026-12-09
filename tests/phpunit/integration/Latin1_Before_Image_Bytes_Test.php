<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal;

require_once __DIR__ . '/Recording_Test_Case.php';

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Test statements on test tables named by the test itself.

/**
 * A `latin1` column read through a `utf8mb4` connection comes back as UTF-8
 * text. Every one of the 256 bytes it can store must survive the way back:
 * the text in the before-image, sent as `utf8mb4` and converted to `latin1`,
 * is the stored bytes again, also the five bytes that cp1252 leaves undefined.
 */
final class Latin1_Before_Image_Bytes_Test extends Recording_Test_Case {

	public function test_every_byte_of_a_latin1_column_comes_back_from_its_before_image() {
		global $wpdb;
		$table_name = $this->create_table( 'latin1_bytes', 'id int NOT NULL, flag int NOT NULL DEFAULT 0, v varchar(300) NULL, PRIMARY KEY (id)', 'ENGINE=InnoDB DEFAULT CHARSET=latin1' );
		$all_bytes  = '';
		for ( $byte = 0; $byte < 256; ++$byte ) {
			$all_bytes .= chr( $byte );
		}
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( "INSERT INTO {$table_name} (id, v) VALUES (1, CONVERT(UNHEX(%s) USING latin1))", bin2hex( $all_bytes ) ) ) );
		$this->assertSame( strtoupper( bin2hex( $all_bytes ) ), $wpdb->get_var( "SELECT HEX(v) FROM {$table_name} WHERE id = 1" ), 'Fixture: all 256 bytes stored.' );

		$recorder = $this->started_recorder();
		$this->assertSame( 1, $wpdb->query( "UPDATE {$table_name} SET flag = 1 WHERE id = 1" ) );
		$recorder->close();

		$entry = $this->only_entry();
		$this->assertSame( Journal::STATUS_READY, $entry['status'], (string) $entry['partial_reasons'] );
		$before = $this->journal_rows( $entry['id'] )[0]['before'];
		$this->assertSame( '0', $before['flag'] );
		$this->assertSame(
			strtoupper( bin2hex( $all_bytes ) ),
			$wpdb->get_var( $wpdb->prepare( 'SELECT HEX(CONVERT(CONVERT(UNHEX(%s) USING utf8mb4) USING latin1))', bin2hex( (string) $before['v'] ) ) )
		);
	}
}
