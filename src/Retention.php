<?php
/**
 * How long the journal keeps entries.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Deletes entries older than 30 days, and their rows, when an entry closes.
 *
 * See docs/design.md "Retention and limits". Entries go first, then their
 * rows, so that an interrupted prune leaves rows without an entry, never an
 * entry that lost some of its rows; the next prune that deletes expired
 * entries finds rows whose entry does not exist and deletes them. Every statement is short and goes by primary
 * key, so that a second process that records at the same time is never
 * blocked or touched. One close deletes at most 1,000 entries and 50,000
 * rows. The policy is here; Journal runs the queries. The caps are fixed in
 * 1.0.0: tests lower them through the constructor, nothing else can.
 *
 * @since 1.0.0
 */
final class Retention {

	/**
	 * Entries are kept for this many days.
	 *
	 * @since 1.0.0
	 */
	const DAYS = 30;

	/**
	 * Entry ids read per query.
	 *
	 * @since 1.0.0
	 */
	const ENTRIES_PER_READ = 100;

	/**
	 * Row ids read per query.
	 *
	 * @since 1.0.0
	 */
	const ROWS_PER_READ = 1000;

	/**
	 * Entries one close deletes at most.
	 *
	 * @since 1.0.0
	 */
	const ENTRIES_PER_CLOSE = 1000;

	/**
	 * Rows one close deletes at most.
	 *
	 * @since 1.0.0
	 */
	const ROWS_PER_CLOSE = 50000;

	/**
	 * Warning when a prune failed, printed once per command; the number is the error of the package's own query.
	 *
	 * @since 1.0.0
	 */
	const FAILURE_WARNING = 'wp undo could not delete entries older than 30 days (MySQL error %d).';

	/**
	 * Entries one close deletes at most.
	 *
	 * @var int
	 */
	private $entries_per_close;

	/**
	 * Rows one close deletes at most.
	 *
	 * @var int
	 */
	private $rows_per_close;

	/**
	 * Creates the policy. Only tests pass arguments.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entries_per_close Entries one close deletes at most.
	 * @param int $rows_per_close    Rows one close deletes at most.
	 */
	public function __construct( int $entries_per_close = self::ENTRIES_PER_CLOSE, int $rows_per_close = self::ROWS_PER_CLOSE ) {
		$this->entries_per_close = max( 0, $entries_per_close );
		$this->rows_per_close    = max( 0, $rows_per_close );
	}

	/**
	 * The `started_at` before which an entry is deleted: the given time in UTC less 30 days.
	 *
	 * @since 1.0.0
	 *
	 * @param int $now A Unix timestamp.
	 * @return string `Y-m-d H:i:s`.
	 */
	public static function cutoff( int $now ): string {
		return gmdate( 'Y-m-d H:i:s', $now - self::DAYS * 86400 );
	}

	/**
	 * Deletes old entries, their rows and, when it deleted any entry, rows left by an earlier prune, within the caps.
	 *
	 * Each query runs on its own under autocommit; the caller makes sure no
	 * transaction may be open. A failure stops the prune for this close.
	 *
	 * @since 1.0.0
	 *
	 * @param Journal $journal The journal, which runs the queries.
	 * @param int     $now     The closing process's clock, a Unix timestamp.
	 * @throws RuntimeException When a query fails; its code is the server's error number.
	 * @return array `entries` and `rows` deleted.
	 */
	public function prune( Journal $journal, int $now ): array {
		$cutoff        = self::cutoff( $now );
		$entries_left  = $this->entries_per_close;
		$rows_left     = $this->rows_per_close;
		$entries_total = 0;
		while ( $entries_left > 0 && $rows_left > 0 ) {
			$entry_ids = $journal->old_entry_ids( $cutoff, min( self::ENTRIES_PER_READ, $entries_left ) );
			if ( array() === $entry_ids ) {
				break;
			}
			$journal->delete_entries( $entry_ids, $cutoff );
			$entries_left  -= count( $entry_ids );
			$entries_total += count( $entry_ids );
			$rows_left     -= $this->delete_rows(
				$rows_left,
				function ( int $limit ) use ( $journal, $entry_ids ) {
					return $journal->row_ids_of_entries( $entry_ids, $limit );
				},
				$journal
			);
			if ( count( $entry_ids ) < self::ENTRIES_PER_READ ) {
				break;
			}
		}

		if ( $entries_total > 0 ) {
			// The sweep reads the whole rows index; it runs only where an interrupted prune could have left rows.
			$rows_left -= $this->delete_rows(
				$rows_left,
				function ( int $limit ) use ( $journal ) {
					return $journal->orphaned_row_ids( $limit );
				},
				$journal
			);
		}

		return array(
			'entries' => $entries_total,
			'rows'    => $this->rows_per_close - $rows_left,
		);
	}

	/**
	 * Deletes rows by id in pages until none are left or the cap is reached.
	 *
	 * @param int      $rows_left How many rows this close may still delete.
	 * @param callable $row_ids   Returns at most the given number of row ids.
	 * @param Journal  $journal   The journal.
	 * @throws RuntimeException When a query fails.
	 * @return int How many rows were deleted.
	 */
	private function delete_rows( int $rows_left, callable $row_ids, Journal $journal ): int {
		$deleted = 0;
		while ( $rows_left - $deleted > 0 ) {
			$limit = min( self::ROWS_PER_READ, $rows_left - $deleted );
			$ids   = $row_ids( $limit );
			if ( array() === $ids ) {
				break;
			}
			$journal->delete_rows_by_id( $ids );
			$deleted += count( $ids );
			if ( count( $ids ) < $limit ) {
				break;
			}
		}
		return $deleted;
	}
}
