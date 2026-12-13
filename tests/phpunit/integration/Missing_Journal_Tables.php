<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Table_Details;

/**
 * Which journal tables do not exist, asked of information_schema one table at a time.
 */
trait Missing_Journal_Tables {

	/**
	 * @return string[] Table names, entries table first.
	 */
	protected function missing_journal_tables( Journal_Schema $schema ): array {
		global $wpdb;

		$lower_case_table_names = (int) $wpdb->get_var( 'SELECT @@lower_case_table_names' );
		$missing_tables         = array();
		foreach ( array( $schema->entries_table(), $schema->rows_table() ) as $table_name ) {
			$candidate_names = $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(%s)', $table_name ) );
			$this->assertSame( '', $wpdb->last_error );
			if ( array() === Table_Details::matching_names( $table_name, $candidate_names, $lower_case_table_names ) ) {
				$missing_tables[] = $table_name;
			}
		}
		return $missing_tables;
	}
}
