<?php
/**
 * Reads of the journal for wp undo list, show and revert.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;

/**
 * Reads entries and their rows, for listing, showing and undoing them.
 *
 * Journal writes the journal while a command is recorded; this class reads
 * it afterwards. Together with Journal and Journal_Schema it is the only
 * code that touches the journal tables. Rows are read in pages and groups
 * bounded by bytes, never the whole entry at once. Every query is prepared,
 * names its own LIMIT and is qualified with the journal's database when one
 * is set. A failed read throws; it never reads as "no entry" or "no row".
 *
 * @since 1.0.0
 */
final class Journal_Reader {

	/**
	 * Journal rows per page.
	 *
	 * @since 1.0.0
	 */
	const PAGE_ROWS = 500;

	/**
	 * Compressed before-image bytes fetched at once; a larger row is fetched alone.
	 *
	 * @since 1.0.0
	 */
	const BATCH_BYTES = 4194304;

	/**
	 * A LIMIT that no journal reaches, so that `sql_select_limit` cannot cut a read.
	 */
	private const NO_LIMIT = '18446744073709551615';

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * The journal, for its table names and database.
	 *
	 * @var Journal
	 */
	private $journal;

	/**
	 * Creates the reader for a journal.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb   $database The database connection.
	 * @param Journal $journal  The journal on the same connection.
	 */
	public function __construct( $database, Journal $journal ) {
		$this->database = $database;
		$this->journal  = $journal;
	}

	/**
	 * The entries of a site, newest first, without their rows.
	 *
	 * @since 1.0.0
	 *
	 * @param int $blog_id The site.
	 * @throws RuntimeException When the read fails.
	 * @return array[] Each with `id`, `started_at`, `command`, `row_count`, `status`, `wp_user` and `system_user`.
	 */
	public function entries( int $blog_id ): array {
		return $this->results( $this->database->prepare( 'SELECT id, started_at, command, row_count, status, wp_user, system_user FROM ' . $this->entries_table() . ' WHERE blog_id = %d ORDER BY id DESC LIMIT ' . self::NO_LIMIT, $blog_id ) );
	}

	/**
	 * One entry of a site, or null when the site has no entry with that id.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @param int $blog_id  The site.
	 * @throws RuntimeException When the read fails.
	 * @return array|null Every column of the entry.
	 */
	public function entry( int $entry_id, int $blog_id ) {
		$rows = $this->results( $this->database->prepare( 'SELECT * FROM ' . $this->entries_table() . ' WHERE id = %d AND blog_id = %d LIMIT 1', $entry_id, $blog_id ) );
		return array() === $rows ? null : $rows[0];
	}

	/**
	 * The most recent entry of a site, whatever its status, or null when there is none.
	 *
	 * @since 1.0.0
	 *
	 * @param int $blog_id The site.
	 * @throws RuntimeException When the read fails.
	 * @return array|null Every column of the entry.
	 */
	public function newest_entry( int $blog_id ) {
		$rows = $this->results( $this->database->prepare( 'SELECT * FROM ' . $this->entries_table() . ' WHERE blog_id = %d ORDER BY id DESC LIMIT 1', $blog_id ) );
		return array() === $rows ? null : $rows[0];
	}

	/**
	 * How many rows of an entry each table has, per operation.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @throws RuntimeException When the read fails.
	 * @return array Table name => operation (`U`, `D`, `I` or another letter as stored) => count, by table name.
	 */
	public function table_counts( int $entry_id ): array {
		$counts = array();
		foreach ( $this->results( $this->database->prepare( 'SELECT table_name, operation, COUNT(*) AS row_count FROM ' . $this->rows_table() . ' WHERE entry_id = %d GROUP BY table_name, operation ORDER BY table_name, operation LIMIT ' . self::NO_LIMIT, $entry_id ) ) as $row ) {
			$counts[ (string) $row['table_name'] ][ (string) $row['operation'] ] = (int) $row['row_count'];
		}
		return $counts;
	}

	/**
	 * The status of an entry, read with a lock that holds until the transaction ends.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @throws RuntimeException When the read fails.
	 * @return string|null Null when the entry no longer exists.
	 */
	public function locked_status( int $entry_id ) {
		$rows = $this->results( $this->database->prepare( 'SELECT status FROM ' . $this->entries_table() . ' WHERE id = %d LIMIT 1 FOR UPDATE', $entry_id ) );
		return array() === $rows ? null : (string) $rows[0]['status'];
	}

	/**
	 * The newest later entry that is not undone and touched a row of this entry, or null.
	 *
	 * Order of checks step 2: that entry has to be undone first. Any status
	 * but `undone` counts. Table names compare as the server compares them,
	 * keys byte for byte. When no later entry is left to undo, the rows are
	 * not compared at all.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id               The entry to undo.
	 * @param int $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When the read fails.
	 * @return array|null `id` (int) and `status` of the later entry.
	 */
	public function newest_later_entry_touching( int $entry_id, int $lower_case_table_names ) {
		if ( array() === $this->results( $this->database->prepare( 'SELECT id FROM ' . $this->entries_table() . ' WHERE id > %d AND status <> %s LIMIT 1', $entry_id, Journal::STATUS_UNDONE ) ) ) {
			return null;
		}
		$rows = $this->results( $this->later_entry_query( $entry_id, $lower_case_table_names ) );
		return array() === $rows
			? null
			: array(
				'id'     => (int) $rows[0]['entry_id'],
				'status' => (string) $rows[0]['status'],
			);
	}

	/**
	 * The query of newest_later_entry_touching() that joins the entry's rows with later rows, prepared.
	 *
	 * The join goes through the key `pk_table (pk_json, table_name, entry_id)`:
	 * `pk_json` leads, so the key serves the binary table name comparison and
	 * the LOWER() one alike.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id               The entry to undo.
	 * @param int $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When a journal table name cannot be quoted.
	 * @return string
	 */
	public function later_entry_query( int $entry_id, int $lower_case_table_names ): string {
		return $this->database->prepare(
			'SELECT later.entry_id, entry.status FROM ' . $this->rows_table() . ' AS recorded JOIN ' . $this->rows_table() . ' AS later ON later.pk_json = recorded.pk_json AND ' . self::same_table( 'later.table_name', 'recorded.table_name', $lower_case_table_names ) . ' JOIN ' . $this->entries_table() . ' AS entry ON entry.id = later.entry_id WHERE recorded.entry_id = %d AND later.entry_id > %d AND entry.status <> %s ORDER BY later.entry_id DESC LIMIT 1',
			$entry_id,
			$entry_id,
			Journal::STATUS_UNDONE
		);
	}

	/**
	 * Which of these keys the entry recorded as updated or inserted rows of a table.
	 *
	 * The restore puts such rows back to their state before the command
	 * before it is committed, so a newer row the conflict check finds under
	 * one of these keys is the entry's own row, not newer data. Deleted rows
	 * do not count: a row that exists under the key of a deleted row is newer.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $entry_id               The entry.
	 * @param string   $table_name             The table name as the journal holds it.
	 * @param string[] $pk_jsons               The keys, as Row_Image::pk_json() writes them.
	 * @param int      $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When the read fails.
	 * @return string[] The keys among $pk_jsons that the entry recorded, compared byte for byte.
	 */
	public function recorded_keys( int $entry_id, string $table_name, array $pk_jsons, int $lower_case_table_names ): array {
		$recorded = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $pk_jsons ) ) ), self::PAGE_ROWS ) as $batch ) {
			$query = $this->database->prepare(
				'SELECT pk_json FROM ' . $this->rows_table() . ' WHERE pk_json IN (' . implode( ', ', array_fill( 0, count( $batch ), 'UNHEX(%s)' ) ) . ') AND ' . self::same_table( 'table_name', 'UNHEX(%s)', $lower_case_table_names ) . " AND entry_id = %d AND operation IN ('U', 'I') LIMIT %d",
				...array_merge( array_map( 'bin2hex', $batch ), array( bin2hex( $table_name ), $entry_id, count( $batch ) ) )
			);
			foreach ( $this->results( $query ) as $row ) {
				$recorded[] = (string) $row['pk_json'];
			}
		}
		return array_values( array_intersect( array_map( 'strval', $pk_jsons ), $recorded ) );
	}

	/**
	 * A condition that two table names are the same table, as the server compares names.
	 *
	 * @param string $left                   An expression of fixed text.
	 * @param string $right                  An expression of fixed text.
	 * @param int    $lower_case_table_names The server's lower_case_table_names.
	 * @return string
	 */
	private static function same_table( string $left, string $right, int $lower_case_table_names ): string {
		return 0 === $lower_case_table_names
			? $left . ' = ' . $right
			: 'LOWER(CONVERT(' . $left . ' USING utf8mb4)) = LOWER(CONVERT(' . $right . ' USING utf8mb4))';
	}

	/**
	 * Passes the rows of an entry to $handle_batch, newest first (reverse `seq`), in bounded batches.
	 *
	 * Pages of 500 rows hold the key, operation, after-hash and the size of
	 * the before-image; the before-images are then fetched in groups of at
	 * most 4 MB compressed, a larger one alone. Pages continue by `seq` and
	 * `id`, so that no row is skipped or read twice.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $entry_id     The entry.
	 * @param callable $handle_batch Receives a list of rows, each with `id`, `seq` (int), `table_name`,
	 *                               `pk_json`, `operation`, `after_hash` (or null) and `before_data`
	 *                               (compressed, or null).
	 * @throws RuntimeException When a read fails.
	 */
	public function each_batch( int $entry_id, callable $handle_batch ) {
		$last = null;
		do {
			$page      = $this->row_page( $entry_id, $last );
			$page_rows = count( $page );
			if ( 0 === $page_rows ) {
				return;
			}
			$last  = end( $page );
			$group = array();
			$bytes = 0;
			foreach ( $page as $row ) {
				$row_bytes = null === $row['before_bytes'] ? 0 : (int) $row['before_bytes'];
				if ( array() !== $group && $bytes + $row_bytes > self::BATCH_BYTES ) {
					$handle_batch( $this->with_before_data( $entry_id, $group ) );
					$group = array();
					$bytes = 0;
				}
				$group[] = $row;
				$bytes  += $row_bytes;
			}
			$handle_batch( $this->with_before_data( $entry_id, $group ) );
		} while ( self::PAGE_ROWS === $page_rows );
	}

	/**
	 * The rows of an entry in sequence order, decoded.
	 *
	 * For tests and checks of small entries: it holds every row in memory.
	 *
	 * @since 1.0.0
	 *
	 * @param int $entry_id The entry.
	 * @throws RuntimeException When the query fails or a row cannot be decoded.
	 * @return array[] Each with `seq` (int), `table_name`, `pk_json`, `operation`, `before_data` (as stored),
	 *                 `before` (the decoded row, or null) and `after_hash` (20 bytes, or null).
	 */
	public function rows_of_entry( int $entry_id ): array {
		$decoded = array();
		foreach ( $this->results( $this->database->prepare( 'SELECT seq, table_name, pk_json, operation, before_data, after_hash FROM ' . $this->rows_table() . ' WHERE entry_id = %d ORDER BY seq LIMIT ' . self::NO_LIMIT, $entry_id ) ) as $row ) {
			$decoded[] = array(
				'seq'         => (int) $row['seq'],
				'table_name'  => (string) $row['table_name'],
				'pk_json'     => (string) $row['pk_json'],
				'operation'   => (string) $row['operation'],
				'before_data' => null === $row['before_data'] ? null : (string) $row['before_data'],
				'before'      => null === $row['before_data'] ? null : Row_Image::decode_before_data( (string) $row['before_data'] ),
				'after_hash'  => null === $row['after_hash'] ? null : (string) $row['after_hash'],
			);
		}
		return $decoded;
	}

	/**
	 * One page of an entry's rows without their before-images, newest first.
	 *
	 * @param int        $entry_id The entry.
	 * @param array|null $last     The last row of the previous page, or null.
	 * @throws RuntimeException When the read fails.
	 * @return array[]
	 */
	private function row_page( int $entry_id, $last ): array {
		$columns = 'SELECT id, seq, table_name, pk_json, operation, after_hash, LENGTH(before_data) AS before_bytes FROM ' . $this->rows_table();
		$query   = null === $last
			? $this->database->prepare( $columns . ' WHERE entry_id = %d ORDER BY seq DESC, id DESC LIMIT %d', $entry_id, self::PAGE_ROWS )
			: $this->database->prepare( $columns . ' WHERE entry_id = %d AND (seq < %d OR (seq = %d AND id < %d)) ORDER BY seq DESC, id DESC LIMIT %d', $entry_id, (int) $last['seq'], (int) $last['seq'], (int) $last['id'], self::PAGE_ROWS );

		$rows = array();
		foreach ( $this->results( $query ) as $row ) {
			$rows[] = array(
				'id'           => (int) $row['id'],
				'seq'          => (int) $row['seq'],
				'table_name'   => (string) $row['table_name'],
				'pk_json'      => (string) $row['pk_json'],
				'operation'    => (string) $row['operation'],
				'after_hash'   => null === $row['after_hash'] ? null : (string) $row['after_hash'],
				'before_bytes' => null === $row['before_bytes'] ? null : (int) $row['before_bytes'],
			);
		}
		return $rows;
	}

	/**
	 * The rows of a group with their compressed before-images.
	 *
	 * @param int     $entry_id The entry.
	 * @param array[] $group    Rows of one page.
	 * @throws RuntimeException When the read fails or a before-image is missing from it.
	 * @return array[]
	 */
	private function with_before_data( int $entry_id, array $group ): array {
		$row_ids = array();
		foreach ( $group as $row ) {
			if ( null !== $row['before_bytes'] ) {
				$row_ids[] = $row['id'];
			}
		}
		$before_data = array();
		if ( array() !== $row_ids ) {
			foreach ( $this->results( $this->database->prepare( 'SELECT id, before_data FROM ' . $this->rows_table() . ' WHERE entry_id = %d AND id IN (' . implode( ', ', array_fill( 0, count( $row_ids ), '%d' ) ) . ') LIMIT %d', ...array_merge( array( $entry_id ), $row_ids, array( count( $row_ids ) ) ) ) ) as $row ) {
				$before_data[ (int) $row['id'] ] = null === $row['before_data'] ? null : (string) $row['before_data'];
			}
		}
		foreach ( $group as $index => $row ) {
			if ( null !== $row['before_bytes'] && ! isset( $before_data[ $row['id'] ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
				throw new RuntimeException( sprintf( 'the before-image of journal row %d could not be read again', $row['id'] ) );
			}
			$group[ $index ]['before_data'] = null === $row['before_bytes'] ? null : $before_data[ $row['id'] ];
			unset( $group[ $index ]['before_bytes'] );
		}
		return $group;
	}

	/**
	 * Runs one read and fails instead of returning a partial answer.
	 *
	 * Errors are suppressed, so that wpdb prints nothing, and named by number
	 * only: the server's message can quote a value.
	 *
	 * @param string $query The prepared query, without the package marker.
	 * @throws RuntimeException When the read fails.
	 * @return array[]
	 */
	private function results( string $query ): array {
		$were_suppressed = $this->database->suppress_errors( true );
		try {
			$this->database->flush();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller; identifiers quoted by the helper.
			$rows = $this->database->get_results( $this->journal->announce( $query . Journal::QUERY_MARKER ), 'ARRAY_A' );
			if ( '' !== trim( (string) $this->database->last_error ) || ! is_array( $rows ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
				throw new RuntimeException( sprintf( 'the journal could not be read (MySQL error %d)', Database_State::last_error_number( $this->database ) ) );
			}
			return $rows;
		} finally {
			$this->database->suppress_errors( $were_suppressed );
		}
	}

	/**
	 * The entries table, quoted and qualified, for a prepare() template.
	 *
	 * @throws RuntimeException When the name cannot be quoted.
	 * @return string
	 */
	private function entries_table(): string {
		return $this->template_table( $this->journal->entries_table() );
	}

	/**
	 * The rows table, quoted and qualified, for a prepare() template.
	 *
	 * @throws RuntimeException When the name cannot be quoted.
	 * @return string
	 */
	private function rows_table(): string {
		return $this->template_table( $this->journal->rows_table() );
	}

	/**
	 * A journal table, quoted, qualified with the journal's database when one is set, and with `%` doubled.
	 *
	 * @param string $table_name The journal table.
	 * @throws RuntimeException When the name cannot be quoted.
	 * @return string
	 */
	private function template_table( string $table_name ): string {
		try {
			return str_replace( '%', '%%', Key_Queries::qualified_table( $this->journal->database_name(), $table_name ) );
		} catch ( InvalidArgumentException $invalid_name ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( sprintf( 'the journal table name %s cannot be used: %s', $table_name, rtrim( lcfirst( $invalid_name->getMessage() ), '.' ) ) );
		}
	}
}
