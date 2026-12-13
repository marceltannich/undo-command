<?php
/**
 * Reading rows before a write.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Reads, keeps and writes the rows of the command: the before-images of
 * single-table updates, deletes and upserts, and the rows inserts add.
 *
 * See docs/design.md "Before-images". A read has two steps, so that memory
 * stays bounded also for wide rows: key pages of 500 rows in primary key
 * order, each with the row's size estimated on the server, then the whole
 * rows by key in groups of at most 8 MB and 50,000 values. The statement's
 * own `WHERE` is appended to the key page after prepare(), in parentheses.
 * Every column is named, FLOAT and DOUBLE columns are read as exact doubles.
 * The memory guard runs before each fetch, before each row is encoded and
 * before each journal write, against what that step is predicted to need.
 * The first image of a row wins; an inserted row is kept with operation `I`
 * and no before-image. Rows wait in memory, compressed,
 * until the journal may be written, and go to the journal in batches of at
 * most 500 rows or 4 MB, and never more than `max_allowed_packet` allows.
 *
 * @since 1.0.0
 */
final class Before_Image {

	/**
	 * Rows per key page, per after-image estimate and per check by key.
	 *
	 * @since 1.0.0
	 */
	const READ_BATCH_ROWS = 500;

	/**
	 * Estimated bytes of the rows fetched at once. A single row above it is not read: `size_limit`.
	 *
	 * @since 1.0.0
	 */
	const FETCH_BUDGET_BYTES = 8388608;

	/**
	 * Values fetched at once, so that a table with many columns is fetched in smaller groups.
	 *
	 * @since 1.0.0
	 */
	const FETCH_BUDGET_VALUES = 50000;

	/**
	 * Copies of a fetched value's bytes while it is read: the client's result buffer and the PHP string.
	 *
	 * @since 1.0.0
	 */
	const FETCH_COPIES = 2;

	/**
	 * Bytes PHP needs for each value it receives besides the value itself:
	 * wpdb keeps every row as an object and returns it as an array.
	 *
	 * @since 1.0.0
	 */
	const VALUE_OVERHEAD_BYTES = 160;

	/**
	 * Copies of a journal write's tuple bytes while it is sent: the hex values,
	 * their escaped copies in prepare(), the statement text, the text with the
	 * package marker, and the client's buffer.
	 *
	 * @since 1.0.0
	 */
	const WRITE_COPIES = 5;

	/**
	 * Rows per journal write.
	 *
	 * @since 1.0.0
	 */
	const JOURNAL_BATCH_ROWS = 500;

	/**
	 * Compressed bytes per journal write, so that one write stays below MariaDB's default max_allowed_packet.
	 *
	 * @since 1.0.0
	 */
	const JOURNAL_BATCH_BYTES = 4194304;

	/**
	 * Bytes a package read leaves free below max_allowed_packet: the package
	 * marker, a comment another `query` filter appends, and the packet header.
	 *
	 * @since 1.0.0
	 */
	const READ_MARGIN_BYTES = 16384;

	/**
	 * The max_allowed_packet assumed before the session was read: MariaDB's default, the smaller one.
	 */
	private const DEFAULT_MAX_ALLOWED_PACKET = 16777216;


	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * The journal.
	 *
	 * @var Journal
	 */
	private $journal;

	/**
	 * Sends the package's queries.
	 *
	 * @var Package_Queries
	 */
	private $queries;

	/**
	 * The size limit and the memory guard.
	 *
	 * @var Recording_Limits
	 */
	private $limits;

	/**
	 * The session's character_set_results, '' when unset.
	 *
	 * @var string
	 */
	private $results_character_set = 'utf8mb4';

	/**
	 * Bytes the row tuples of one journal write may take: max_allowed_packet less the rest of the statement.
	 *
	 * @var int
	 */
	private $packet_room = self::DEFAULT_MAX_ALLOWED_PACKET - Journal::ROWS_STATEMENT_OVERHEAD_BYTES;

	/**
	 * Bytes one package read may take: max_allowed_packet less READ_MARGIN_BYTES.
	 *
	 * @var int
	 */
	private $read_room = self::DEFAULT_MAX_ALLOWED_PACKET - self::READ_MARGIN_BYTES;

	/**
	 * Rows a recorded DELETE of the command found, also as already touched, as keys `<normalised table>\0<pk_json>`.
	 *
	 * @var bool[]
	 */
	private $found_by_delete = array();

	/**
	 * The last sequence number given to a row.
	 *
	 * @var int
	 */
	private $last_seq = 0;

	/**
	 * Rows that have a before-image, as keys `<normalised table>\0<pk_json>`.
	 *
	 * @var bool[]
	 */
	private $touched = array();

	/**
	 * Rows read but not written to the journal yet, in sequence order.
	 *
	 * @var array[]
	 */
	private $held = array();

	/**
	 * Uncompressed before_data bytes of the held rows, for the 4 MB of a journal batch.
	 *
	 * @var int
	 */
	private $held_bytes = 0;

	/**
	 * Bytes the held rows take as tuples of a journal INSERT, for max_allowed_packet.
	 *
	 * @var int
	 */
	private $held_tuple_bytes = 0;

	/**
	 * Rows in the journal: sequence number => normalised table name, pk_json and the operation it was written with.
	 *
	 * @var array[]
	 */
	private $written = array();

	/**
	 * Table details by normalised name, for the reads at close.
	 *
	 * @var array[]
	 */
	private $tables = array();

	/**
	 * Compressed bytes of every row read, held rows included; the size limit counts these.
	 *
	 * @var int
	 */
	private $counted_bytes = 0;

	/**
	 * Compressed bytes of the rows in the journal.
	 *
	 * @var int
	 */
	private $written_bytes = 0;

	/**
	 * Creates the before-image reader of one command.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb            $database The database connection.
	 * @param Journal          $journal  The journal.
	 * @param Package_Queries  $queries  Sends the package's queries.
	 * @param Recording_Limits $limits   The size limit and the memory guard.
	 */
	public function __construct( $database, Journal $journal, Package_Queries $queries, Recording_Limits $limits ) {
		$this->database = $database;
		$this->journal  = $journal;
		$this->queries  = $queries;
		$this->limits   = $limits;
	}

	/**
	 * Takes the session values that decide how keys are sent and how large a journal write may be.
	 *
	 * @since 1.0.0
	 *
	 * @param string $results_character_set The session's character_set_results, '' when unset.
	 * @param int    $max_allowed_packet    The session's max_allowed_packet in bytes, 0 when unknown.
	 */
	public function use_session( string $results_character_set, int $max_allowed_packet ) {
		$max_allowed_packet          = $max_allowed_packet > 0 ? $max_allowed_packet : self::DEFAULT_MAX_ALLOWED_PACKET;
		$this->results_character_set = $results_character_set;
		$this->packet_room           = max( 1, $max_allowed_packet - Journal::ROWS_STATEMENT_OVERHEAD_BYTES );
		$this->read_room             = max( 1, $max_allowed_packet - self::READ_MARGIN_BYTES );
	}

	/**
	 * Reads the before-image of one statement and keeps its new rows.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $where              The statement's `WHERE`, or null.
	 * @param string      $quoted_table       The statement's table, quoted.
	 * @param array       $details            Table details from Table_Details::of().
	 * @param string      $operation          `U` for an update, `D` for a delete, until the entry closes.
	 * @param bool        $exclude_option_rows Whether rows of the options table with an excluded name are left out.
	 * @param callable    $after_batch        Called after each group, so that the rows can be written at once.
	 * @param int         $most_rows          The most rows the read may find, or 0 for any number; more
	 *                                        refuse the statement before any row is fetched.
	 * @throws RuntimeException When a read fails or a row cannot be encoded.
	 * @return array `found` (rows the read found), `recorded`, `excluded`, `already_touched`, `keys`
	 *               (pk_json of every row found, for the result check of a delete), `reasons`, `complete`
	 *               (false when the read stopped early) and `stopped` ('' or the limit that stopped
	 *               recording: `size`, `memory`, `row` for a row above the fetch budget, or `packet`
	 *               for a row that does not fit into one journal write).
	 */
	public function read( $where, string $quoted_table, array $details, string $operation, bool $exclude_option_rows, callable $after_batch, int $most_rows = 0 ): array {
		$this->tables[ $details['key'] ] = $details;
		$result                          = array(
			'found'           => 0,
			'recorded'        => 0,
			'excluded'        => 0,
			'already_touched' => 0,
			'keys'            => array(),
			'reasons'         => array(),
			'complete'        => true,
			'stopped'         => '',
		);

		$size_alias        = Key_Queries::row_bytes_alias( $details );
		$option_name_alias = Key_Queries::option_name_alias( $details );
		$last_key          = null;
		$previous_page     = array();
		do {
			$key_page_query = Key_Queries::key_page_query( $this->database, $quoted_table, $where, $details, $last_key, $this->results_character_set, $exclude_option_rows );
			if ( ! $this->fits_packet( $key_page_query ) ) {
				// The server would drop the connection, and the command's session with it.
				$result['reasons'][] = Statement::REASON_UNSUPPORTED_STATEMENT;
				$result['complete']  = false;
				return $result;
			}
			$page = $this->queries->read_rows( $key_page_query );
			if ( $most_rows > 0 && count( $page ) > $most_rows ) {
				// The server could pick any of them; none is read.
				$result['found']     = count( $page );
				$result['reasons'][] = Statement::REASON_UNSUPPORTED_STATEMENT;
				$result['complete']  = false;
				return $result;
			}
			$current_page = array();
			$group        = array();
			$group_bytes  = 0;
			foreach ( $page as $key_row ) {
				$key_values = Key_Queries::key_values( $key_row, $details );
				$pk_json    = Row_Image::pk_json( $key_values, $details['primary_key'] );
				if ( isset( $previous_page[ $pk_json ] ) || isset( $current_page[ $pk_json ] ) || ! Key_Queries::key_is_exact( $key_values, $details ) ) {
					// The key order and the key comparison disagree, or the key cannot be sent back as it was read.
					$result['reasons'][] = Statement::REASON_UNSUPPORTED_STATEMENT;
					$result['complete']  = false;
					return $result;
				}
				$current_page[ $pk_json ] = true;
				++$result['found'];
				if ( 'D' === $operation ) {
					$result['keys'][] = $pk_json;
					$this->found_by_delete[ $details['key'] . "\0" . $pk_json ] = true;
				}

				if ( $exclude_option_rows && isset( $key_row[ $option_name_alias ] ) && Excluded_Writes::is_excluded_option_name( (string) $key_row[ $option_name_alias ] ) ) {
					++$result['excluded'];
					continue;
				}
				if ( isset( $this->touched[ $details['key'] . "\0" . $pk_json ] ) ) {
					++$result['already_touched'];
					continue;
				}
				if ( strlen( $pk_json ) > Row_Image::PK_JSON_BYTES ) {
					// Never cut: a cut key would find no row, or another one.
					$result['reasons'][] = Statement::REASON_UNSUPPORTED_STATEMENT;
					continue;
				}

				$row_bytes = (int) $key_row[ $size_alias ];
				if ( $row_bytes > self::FETCH_BUDGET_BYTES ) {
					return $this->stopped( $result, 'row', $after_batch );
				}
				if ( self::group_is_full( $group, $group_bytes, $row_bytes, $details ) ) {
					$stopped = $this->fetch_and_keep( $quoted_table, $details, $group, $group_bytes, $operation, $result );
					if ( '' !== $stopped ) {
						return $this->stopped( $result, $stopped, $after_batch );
					}
					$after_batch();
					$group       = array();
					$group_bytes = 0;
				}
				$group[ $pk_json ] = $key_values;
				$group_bytes      += $row_bytes;
			}//end foreach

			if ( array() !== $group ) {
				$stopped = $this->fetch_and_keep( $quoted_table, $details, $group, $group_bytes, $operation, $result );
				if ( '' !== $stopped ) {
					return $this->stopped( $result, $stopped, $after_batch );
				}
			}
			$after_batch();
			if ( $this->limits->memory_is_close() ) {
				return $this->stopped( $result, 'memory', $after_batch );
			}
			if ( count( $page ) < self::READ_BATCH_ROWS ) {
				break;
			}
			$last_key      = Key_Queries::key_values( end( $page ), $details );
			$previous_page = $current_page;
		} while ( true );

		return $result;
	}

	/**
	 * Keeps the row an insert added, with operation `I` and no before-image, unless the command touched it before.
	 *
	 * A row the command touched before keeps its first image: a delete and
	 * an insert of the same key end as `U` with the deleted row at close.
	 * The memory guard runs after the row is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $details Table details from Table_Details::of().
	 * @param string $pk_json The row's pk_json, in canonical form.
	 * @return string '' or `memory` when the memory guard stops recording.
	 */
	public function keep_inserted( array $details, string $pk_json ): string {
		$this->tables[ $details['key'] ] = $details;
		$row_key                         = $details['key'] . "\0" . $pk_json;
		if ( isset( $this->touched[ $row_key ] ) ) {
			return '';
		}
		$this->touched[ $row_key ] = true;
		$this->hold(
			array(
				'seq'         => ++$this->last_seq,
				'table_name'  => $details['name'],
				'table_key'   => $details['key'],
				'pk_json'     => $pk_json,
				'operation'   => 'I',
				'before_data' => null,
			)
		);
		return $this->limits->memory_is_close() ? 'memory' : '';
	}

	/**
	 * Takes rows out of the list of rows in the journal, after they were deleted from it.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $seqs Sequence numbers.
	 */
	public function forget_written( array $seqs ) {
		foreach ( $seqs as $seq ) {
			unset( $this->written[ $seq ] );
		}
	}

	/**
	 * Whether rows wait in memory or are in the journal.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_rows(): bool {
		return array() !== $this->held || array() !== $this->written;
	}

	/**
	 * Whether rows wait in memory.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_held_rows(): bool {
		return array() !== $this->held;
	}

	/**
	 * Whether the held rows fill at least one journal batch: 500 rows, 4 MB or max_allowed_packet.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_full_batch(): bool {
		return $this->fills_a_batch( count( $this->held ), $this->held_bytes, $this->held_tuple_bytes );
	}

	/**
	 * Writes the rows that wait in memory, in batches of at most 500 rows or 4 MB within max_allowed_packet.
	 *
	 * Rows are held across statements, so that a command of many small
	 * writes sends one journal INSERT per batch instead of one per statement.
	 * Without $write_all only full batches are written; the rest stays held
	 * for a later statement or the closer.
	 *
	 * The memory guard runs before each write, against the copies of the
	 * batch that sending it takes. A write that could not set
	 * LAST_INSERT_ID() back ends the writes: the journal reports it, and
	 * a later batch would hide the report.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $entry_id  The entry.
	 * @param bool $write_all Whether to write every held row, also a batch that is not full.
	 * @throws RuntimeException When a journal write fails.
	 * @return bool False when the memory guard stopped the writes; the rows not written stay held.
	 */
	public function write_held( int $entry_id, bool $write_all = true ): bool {
		$held_count = count( $this->held );
		$next       = 0;
		try {
			while ( $next < $held_count && ( $write_all || $this->fills_a_batch( $held_count - $next, $this->held_bytes, $this->held_tuple_bytes ) ) ) {
				$batch       = array();
				$batch_bytes = 0;
				$tuple_bytes = 0;
				for ( $index = $next; $index < $held_count; ++$index ) {
					$row_bytes       = strlen( (string) $this->held[ $index ]['before_data'] );
					$row_tuple_bytes = Journal::row_tuple_bytes( $this->held[ $index ]['table_name'], $this->held[ $index ]['pk_json'], (string) $this->held[ $index ]['before_data'] );
					if ( array() !== $batch && ( count( $batch ) >= self::JOURNAL_BATCH_ROWS || $batch_bytes + $row_bytes > self::JOURNAL_BATCH_BYTES || $tuple_bytes + $row_tuple_bytes > $this->packet_room ) ) {
						break;
					}
					$batch[]      = $this->held[ $index ];
					$batch_bytes += $row_bytes;
					$tuple_bytes += $row_tuple_bytes;
				}

				if ( $this->limits->memory_would_be_close( self::WRITE_COPIES * $tuple_bytes ) ) {
					return false;
				}
				$this->queries->run(
					function () use ( $entry_id, $batch ) {
						$this->journal->insert_rows( $entry_id, $batch );
					}
				);
				foreach ( $batch as $written_row ) {
					$this->written[ $written_row['seq'] ] = array( $written_row['table_key'], $written_row['pk_json'], $written_row['operation'] );
				}
				$this->written_bytes    += $batch_bytes;
				$this->held_bytes       -= $batch_bytes;
				$this->held_tuple_bytes -= $tuple_bytes;
				$next                   += count( $batch );
				if ( '' !== $this->journal->insert_id_restore_error() ) {
					break;
				}
			}//end while
		} finally {
			// Rows written so far leave the list once, also when a write failed.
			$this->held = array_slice( $this->held, $next );
		}//end try
		return true;
	}

	/**
	 * Drops the rows that wait in memory: their writes were rolled back, or a limit stopped recording.
	 *
	 * @since 1.0.0
	 *
	 * @return int How many rows were dropped.
	 */
	public function drop_held(): int {
		$dropped                = count( $this->held );
		$this->held             = array();
		$this->held_bytes       = 0;
		$this->held_tuple_bytes = 0;
		return $dropped;
	}

	/**
	 * The number of rows in the journal.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function written_row_count(): int {
		return count( $this->written );
	}

	/**
	 * The details of every table that has rows in the journal.
	 *
	 * @since 1.0.0
	 *
	 * @return array[] Table details from Table_Details::of(), keyed by normalised name.
	 */
	public function written_tables(): array {
		$tables = array();
		foreach ( $this->written as $written_row ) {
			$tables[ $written_row[0] ] = $this->tables[ $written_row[0] ];
		}
		return $tables;
	}

	/**
	 * The rows in the journal: sequence number => normalised table name, pk_json and the operation it was written with.
	 *
	 * @since 1.0.0
	 *
	 * @return array[]
	 */
	public function written_rows(): array {
		return $this->written;
	}

	/**
	 * Whether a recorded DELETE of the command found a row, also as already touched.
	 *
	 * @since 1.0.0
	 *
	 * @param string $table_key The normalised table name.
	 * @param string $pk_json   The row's pk_json.
	 * @return bool
	 */
	public function was_found_by_delete( string $table_key, string $pk_json ): bool {
		return isset( $this->found_by_delete[ $table_key . "\0" . $pk_json ] );
	}

	/**
	 * The compressed bytes of the rows in the journal.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function written_byte_count(): int {
		return $this->written_bytes;
	}


	/**
	 * How many of the given rows still exist, by pk_json, one query per 500 rows.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $database_name The entry's database.
	 * @param array    $details       Table details from Table_Details::of().
	 * @param string[] $pk_jsons      The rows.
	 * @throws RuntimeException When a read fails.
	 * @return int How many of them exist.
	 */
	public function count_existing( string $database_name, array $details, array $pk_jsons ): int {
		$existing = 0;
		foreach ( array_chunk( array_values( array_unique( $pk_jsons ) ), self::READ_BATCH_ROWS ) as $batch ) {
			$keys      = array_map( array( Row_Image::class, 'pk_values' ), $batch );
			$existing += count( $this->read_by_key( Key_Queries::qualified_table( $database_name, $details['name'] ), $details, $keys, 'key', $this->results_character_set ) );
		}
		return $existing;
	}

	/**
	 * Reads rows by primary key, in as many queries as max_allowed_packet needs.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $quoted_table    The table, quoted, qualified when needed.
	 * @param array   $details         Table details from Table_Details::of().
	 * @param array[] $keys            Key values per row, keyed by column, at least one.
	 * @param string  $select          See Key_Queries::by_key_query().
	 * @param string  $results_charset The session's character_set_results.
	 * @throws RuntimeException When a read fails, or the query for one key alone does not fit.
	 * @return array[]
	 */
	public function read_by_key( string $quoted_table, array $details, array $keys, string $select, string $results_charset ): array {
		$query = Key_Queries::by_key_query( $this->database, $quoted_table, $details, $keys, $select, $results_charset );
		if ( $this->fits_packet( $query ) ) {
			return $this->queries->read_rows( $query );
		}
		if ( 1 === count( $keys ) ) {
			throw new RuntimeException( 'a row read by key does not fit into max_allowed_packet' );
		}
		$half = intdiv( count( $keys ), 2 );
		return array_merge(
			$this->read_by_key( $quoted_table, $details, array_slice( $keys, 0, $half ), $select, $results_charset ),
			$this->read_by_key( $quoted_table, $details, array_slice( $keys, $half ), $select, $results_charset )
		);
	}

	/**
	 * Whether a package read, with its marker, stays within max_allowed_packet less READ_MARGIN_BYTES.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The query, without the package marker.
	 * @return bool
	 */
	public function fits_packet( string $query ): bool {
		return strlen( $query ) + strlen( Journal::QUERY_MARKER ) <= $this->read_room;
	}

	/**
	 * Fetches one group of rows by key and keeps them.
	 *
	 * The memory guard runs before the fetch, against the group's size and
	 * values, and before each row is encoded, against what encoding it
	 * takes. A row the key page found and the fetch does not return is never
	 * skipped silently: it adds `rows_mismatch`.
	 *
	 * @param string  $quoted_table The statement's table, quoted.
	 * @param array   $details      Table details.
	 * @param array[] $group        Key values by pk_json, in key order.
	 * @param int     $group_bytes  The estimated size of the group.
	 * @param string  $operation    `U` or `D`.
	 * @param array   $result       The result of read(), counted here.
	 * @throws RuntimeException When the read fails or a row cannot be encoded.
	 * @return string '' or the limit that stopped recording.
	 */
	private function fetch_and_keep( string $quoted_table, array $details, array $group, int $group_bytes, string $operation, array &$result ): string {
		if ( $this->limits->memory_would_be_close( self::fetch_memory( $details, count( $group ), $group_bytes ) ) ) {
			return 'memory';
		}
		$fetched = array();
		foreach ( $this->read_by_key( $quoted_table, $details, array_values( $group ), 'row', $this->results_character_set ) as $row ) {
			$fetched[ Row_Image::pk_json( $row, $details['primary_key'] ) ] = $row;
		}
		foreach ( array_keys( $group ) as $pk_json ) {
			if ( ! isset( $fetched[ $pk_json ] ) ) {
				// Gone since the key page, or its key does not read back as it was printed.
				$result['reasons'][] = Recorder::REASON_ROWS_MISMATCH;
				continue;
			}
			if ( self::fetched_bytes( $fetched[ $pk_json ] ) > self::FETCH_BUDGET_BYTES ) {
				// The row grew past the budget since its size was read: never encoded.
				return 'row';
			}
			if ( $this->limits->memory_would_be_close( Row_Image::encoding_bytes( $fetched[ $pk_json ] ) ) ) {
				return 'memory';
			}
			$stopped = $this->keep( $fetched[ $pk_json ], (string) $pk_json, $details, $operation, $result );
			unset( $fetched[ $pk_json ] );
			if ( '' !== $stopped ) {
				return $stopped;
			}
		}
		return '';
	}


	/**
	 * Holds one row for the journal and counts its bytes toward the next batch.
	 *
	 * @param array $row The row: seq, table_name, table_key, pk_json, operation and before_data.
	 */
	private function hold( array $row ) {
		$this->held[]            = $row;
		$this->held_bytes       += strlen( (string) $row['before_data'] );
		$this->held_tuple_bytes += Journal::row_tuple_bytes( $row['table_name'], $row['pk_json'], (string) $row['before_data'] );
	}

	/**
	 * Whether rows of these totals fill at least one journal batch.
	 *
	 * @param int $row_count   Rows.
	 * @param int $bytes       Their before_data bytes.
	 * @param int $tuple_bytes Their bytes as tuples of a journal INSERT.
	 * @return bool
	 */
	private function fills_a_batch( int $row_count, int $bytes, int $tuple_bytes ): bool {
		return $row_count >= self::JOURNAL_BATCH_ROWS || $bytes >= self::JOURNAL_BATCH_BYTES || $tuple_bytes >= $this->packet_room;
	}

	/**
	 * Ends a read that a limit stopped: the rows read before the stop are within it and may be written.
	 *
	 * @param array    $result      The result of read().
	 * @param string   $limit       `size`, `memory`, `row` or `packet`.
	 * @param callable $after_batch Writes the rows read so far.
	 * @return array
	 */
	private function stopped( array $result, string $limit, callable $after_batch ): array {
		$after_batch();
		$result['stopped']  = $limit;
		$result['complete'] = false;
		return $result;
	}

	/**
	 * Keeps one row that the read found and fetched.
	 *
	 * @param array  $row       The row.
	 * @param string $pk_json   Its key.
	 * @param array  $details   Table details.
	 * @param string $operation `U` or `D`.
	 * @param array  $result    The result of read(), counted here.
	 * @return string '' or the limit that stopped recording.
	 */
	private function keep( array $row, string $pk_json, array $details, string $operation, array &$result ): string {
		$before_data = Row_Image::before_data( $row );
		$row_bytes   = strlen( $before_data );
		if ( Journal::row_tuple_bytes( $details['name'], $pk_json, $before_data ) > $this->packet_room ) {
			// The server would drop the connection for a statement longer than max_allowed_packet.
			return 'packet';
		}
		if ( ! $this->limits->row_fits( $this->counted_bytes, $row_bytes ) ) {
			return 'size';
		}
		$this->counted_bytes                               += $row_bytes;
		$this->touched[ $details['key'] . "\0" . $pk_json ] = true;
		$this->hold(
			array(
				'seq'         => ++$this->last_seq,
				'table_name'  => $details['name'],
				'table_key'   => $details['key'],
				'pk_json'     => $pk_json,
				'operation'   => $operation,
				'before_data' => $before_data,
			)
		);
		++$result['recorded'];

		return $this->limits->memory_is_close() ? 'memory' : '';
	}

	/**
	 * Whether a group of rows to fetch is full before this row: 8 MB of estimated size or 50,000 values.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $group       The rows in the group.
	 * @param int     $group_bytes Their estimated size.
	 * @param int     $row_bytes   The estimated size of the next row.
	 * @param array   $details     Table details.
	 * @return bool
	 */
	public static function group_is_full( array $group, int $group_bytes, int $row_bytes, array $details ): bool {
		return array() !== $group
			&& ( $group_bytes + $row_bytes > self::FETCH_BUDGET_BYTES || ( count( $group ) + 1 ) * count( $details['columns'] ) > self::FETCH_BUDGET_VALUES );
	}

	/**
	 * The memory a fetch of rows is predicted to need: the copies of their bytes and the cost of every value.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details   Table details.
	 * @param int   $row_count Rows in the fetch.
	 * @param int   $bytes     Their estimated size.
	 * @return int
	 */
	public static function fetch_memory( array $details, int $row_count, int $bytes ): int {
		return self::FETCH_COPIES * $bytes + self::VALUE_OVERHEAD_BYTES * $row_count * count( $details['columns'] );
	}

	/**
	 * The bytes of a fetched row's values, as PHP holds them.
	 *
	 * @since 1.0.0
	 *
	 * @param array $row The row.
	 * @return int
	 */
	public static function fetched_bytes( array $row ): int {
		$bytes = 0;
		foreach ( $row as $value ) {
			$bytes += strlen( (string) Row_Image::value_text( $value ) );
		}
		return $bytes;
	}
}
