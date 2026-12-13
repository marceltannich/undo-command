<?php
/**
 * The checks of every recorded row and table before an undo writes anything.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;

/**
 * Decides whether every row of an entry can be written back exactly, and counts them.
 *
 * See docs/design.md "Restore". A table refuses the undo when it is not
 * InnoDB (only InnoDB rolls back), has no usable primary key, has columns
 * other than the recorded rows, or has a trigger or a cascading foreign key
 * for an event the restore fires: an UPDATE for an updated row, an INSERT
 * for a deleted row, a DELETE for an inserted row. Such writes would have
 * effects the verification does not see. A row refuses it when its
 * operation is unknown, its before-image or after-hash is missing or cannot
 * be decoded, its key does not match the table, or its statement would not
 * fit under max_allowed_packet. The journal tables are never restored, and
 * the row of the option that turns recording on only when the restore
 * writes it back unchanged: only `wp undo enable` and `wp undo disable`
 * change it. Every refusal names
 * the table. The checks run before anything is written. Then seal() ends
 * the check phase: inside the transaction recheck_tables() repeats the
 * table checks once the restore's reads hold the tables, recheck() repeats
 * the row checks on every batch before it is written, and table() refuses
 * any table the checks did not see.
 *
 * @since 1.0.0
 */
final class Restore_Plan {

	/**
	 * The event each restore operation fires: an updated row is updated back, a deleted row inserted, an inserted row deleted.
	 */
	private const EVENTS = array(
		'U' => 'UPDATE',
		'D' => 'INSERT',
		'I' => 'DELETE',
	);

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * Sends the package's queries.
	 *
	 * @var Package_Queries
	 */
	private $queries;

	/**
	 * Reads the tables' details once.
	 *
	 * @var Table_Details
	 */
	private $table_details;

	/**
	 * The entry's database, from the session.
	 *
	 * @var string
	 */
	private $database_name;

	/**
	 * The server's lower_case_table_names.
	 *
	 * @var int
	 */
	private $lower_case_table_names;

	/**
	 * The session's character_set_results.
	 *
	 * @var string
	 */
	private $results_charset;

	/**
	 * The longest restore statement: max_allowed_packet less the margin of journal writes.
	 *
	 * @var int
	 */
	private $statement_room;

	/**
	 * Details of every table the entry touches, by normalised name.
	 *
	 * @var array[]
	 */
	private $tables = array();

	/**
	 * What the table checks saw, by normalised name, to compare inside the transaction.
	 *
	 * @var string[]
	 */
	private $signatures = array();

	/**
	 * Rows per table name and operation.
	 *
	 * @var array[]
	 */
	private $counts = array();

	/**
	 * Rows checked.
	 *
	 * @var int
	 */
	private $row_count = 0;

	/**
	 * Whether a table the entry touches has a TIMESTAMP column.
	 *
	 * @var bool
	 */
	private $has_timestamp_column = false;

	/**
	 * Whether the check phase is over: no table is read for the first time after it.
	 *
	 * @var bool
	 */
	private $sealed = false;

	/**
	 * Rows checked again by recheck().
	 *
	 * @var int
	 */
	private $rechecked_count = 0;

	/**
	 * The journal tables, which are never restored.
	 *
	 * @var string[]
	 */
	private $journal_tables;

	/**
	 * The site's options table, which holds the option that turns recording on.
	 *
	 * @var string
	 */
	private $options_table;

	/**
	 * Creates the checks for one undo.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb           $database The database connection.
	 * @param Package_Queries $queries  Sends the package's queries.
	 * @param array           $session  `database_name`, `lower_case_table_names`, `character_set_results`
	 *                                  and `max_allowed_packet` of the session.
	 */
	public function __construct( $database, Package_Queries $queries, array $session ) {
		$this->database               = $database;
		$this->queries                = $queries;
		$this->table_details          = new Table_Details( $database, $queries );
		$this->database_name          = (string) $session['database_name'];
		$this->lower_case_table_names = (int) $session['lower_case_table_names'];
		$this->results_charset        = (string) $session['character_set_results'];
		$this->statement_room         = (int) $session['max_allowed_packet'] - Journal::ROWS_STATEMENT_OVERHEAD_BYTES;
		$journal                      = new Journal( $database );
		$this->journal_tables         = array( $journal->entries_table(), $journal->rows_table() );
		$this->options_table          = isset( $database->options ) ? (string) $database->options : '';
	}

	/**
	 * Checks a batch of journal rows and counts them.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $rows Journal rows from Journal_Reader::each_batch().
	 * @throws RuntimeException With a message that names the table, when a row or its table refuses the undo.
	 */
	public function check( array $rows ) {
		foreach ( $this->checked_rows( $rows ) as $row ) {
			$table_name = $this->tables[ $row['table_key'] ]['name'];
			if ( ! isset( $this->counts[ $table_name ] ) ) {
				$this->counts[ $table_name ] = array(
					'U' => 0,
					'D' => 0,
					'I' => 0,
				);
			}
			++$this->counts[ $table_name ][ $row['operation'] ];
			++$this->row_count;
		}
	}

	/**
	 * Ends the check phase: from now on table() refuses a table the checks did not see.
	 *
	 * @since 1.0.0
	 */
	public function seal() {
		$this->sealed = true;
	}

	/**
	 * Checks a batch again inside the transaction, right before it is written.
	 *
	 * The batch is read from the journal again, so it is checked again: a
	 * row that differs from the one the checks saw must not be written.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $rows Journal rows from Journal_Reader::each_batch().
	 * @throws RuntimeException With a message that names the table, when a row or its table refuses the undo.
	 */
	public function recheck( array $rows ) {
		$this->rechecked_count += count( $this->checked_rows( $rows ) );
	}

	/**
	 * Refuses when the rows checked again are not as many as the rows checked before.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When they differ.
	 */
	public function check_recheck_count() {
		if ( $this->rechecked_count !== $this->row_count ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( sprintf( 'The entry had %d rows when it was checked and %d when it was written', $this->row_count, $this->rechecked_count ) );
		}
	}

	/**
	 * The row checks of check() and recheck().
	 *
	 * @param array[] $rows Journal rows.
	 * @throws RuntimeException With a message that names the table, when a row or its table refuses the undo.
	 * @return array[] Per row its `operation` and `table_key`.
	 */
	private function checked_rows( array $rows ): array {
		$checked     = array();
		$option_keys = array();
		foreach ( $rows as $row ) {
			$table_name = (string) $row['table_name'];
			$operation  = (string) $row['operation'];
			if ( ! isset( self::EVENTS[ $operation ] ) ) {
				self::refuse( $table_name, sprintf( 'a recorded row has the unknown operation %s', Output::printable( $operation ) ) );
			}
			$details = $this->table( $table_name );
			$this->check_event( $details, self::EVENTS[ $operation ] );
			if ( 'I' !== $operation && null === $row['before_data'] ) {
				self::refuse( $details['name'], 'a recorded row has no before-image' );
			}
			if ( 'D' !== $operation && null === $row['after_hash'] ) {
				self::refuse( $details['name'], 'a recorded row has no after-hash' );
			}
			try {
				$key_values = Row_Image::pk_values( (string) $row['pk_json'] );
			} catch ( RuntimeException $undecodable ) {
				self::refuse( $details['name'], 'the key of a recorded row cannot be decoded' );
			}
			if ( array_map( 'strval', array_keys( $key_values ) ) !== $details['primary_key'] ) {
				self::refuse( $details['name'], 'its primary key changed since the command' );
			}
			if ( ! Key_Queries::key_is_exact( $key_values, $details ) ) {
				self::refuse( $details['name'], 'a recorded key cannot be sent back as a literal that finds it' );
			}
			if ( 'I' !== $operation ) {
				$this->check_before_image( $details, (string) $row['before_data'], $key_values, $operation, $row['after_hash'] );
			} elseif ( $this->is_options_table( $details ) ) {
				$option_keys[] = $key_values;
			}
			$checked[] = array(
				'operation' => $operation,
				'table_key' => $details['key'],
			);
		}//end foreach
		if ( array() !== $option_keys ) {
			$this->check_inserted_options( $option_keys );
		}
		return $checked;
	}

	/**
	 * The details of a table the entry touches, read and checked once.
	 *
	 * @since 1.0.0
	 *
	 * @param string $table_name The table name as the journal holds it.
	 * @throws RuntimeException With a message that names the table, when it refuses the undo.
	 * @return array Table details from Table_Details::of().
	 */
	public function table( string $table_name ): array {
		$key = Table_Details::normalised_name( $table_name, $this->lower_case_table_names );
		if ( isset( $this->tables[ $key ] ) ) {
			return $this->tables[ $key ];
		}
		if ( $this->sealed ) {
			self::refuse( $table_name, 'the checks before the restore did not see it' );
		}
		if ( array() !== Table_Details::matching_names( $table_name, $this->journal_tables, $this->lower_case_table_names ) ) {
			self::refuse( $table_name, 'it is a journal table of wp undo, which an undo never writes' );
		}

		list( $details, $engine ) = $this->read_table( $this->table_details, $table_name );
		if ( array() === $details['primary_key'] ) {
			self::refuse( $details['name'], 'it has no primary key' );
		}
		$unsupported = Table_Details::unsupported_because( $details );
		if ( '' !== $unsupported ) {
			self::refuse( $details['name'], $unsupported );
		}
		if ( 'innodb' !== strtolower( $engine ) ) {
			self::refuse( $details['name'], sprintf( 'it uses the storage engine %s; only InnoDB tables are restored, because only they can roll back', '' === $engine ? 'none' : $engine ) );
		}

		$this->tables[ $key ]     = $details;
		$this->signatures[ $key ] = self::signature( $details, $engine );
		if ( Table_Details::has_timestamp_column( $details ) ) {
			$this->has_timestamp_column = true;
		}
		return $details;
	}

	/**
	 * Reads every table again and refuses when one changed since the checks.
	 *
	 * Runs inside the transaction after the locking reads, which hold the
	 * tables against schema changes until the transaction ends.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException With a message that names the table that changed.
	 */
	public function recheck_tables() {
		$fresh_details = new Table_Details( $this->database, $this->queries );
		foreach ( $this->tables as $key => $details ) {
			list( $current, $engine ) = $this->read_table( $fresh_details, $details['name'] );
			if ( self::signature( $current, $engine ) !== $this->signatures[ $key ] ) {
				self::refuse( $details['name'], 'its structure, triggers or foreign keys changed while the undo waited' );
			}
		}
	}

	/**
	 * The table, quoted and qualified with the entry's database.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details Table details.
	 * @return string
	 */
	public function quoted_table( array $details ): string {
		return Key_Queries::qualified_table( $this->database_name, $details['name'] );
	}

	/**
	 * Rows to restore per table name: `U`, `D` and `I` counts.
	 *
	 * @since 1.0.0
	 *
	 * @return array[]
	 */
	public function counts(): array {
		return $this->counts;
	}

	/**
	 * How many rows were checked.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function row_count(): int {
		return $this->row_count;
	}

	/**
	 * Whether a table the entry touches has a TIMESTAMP column, which is read and written in UTC.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_timestamp_column(): bool {
		return $this->has_timestamp_column;
	}

	/**
	 * Refuses a table with a trigger or a cascading foreign key for the event the restore fires.
	 *
	 * @param array  $details Table details.
	 * @param string $event   `UPDATE`, `INSERT` or `DELETE`.
	 * @throws RuntimeException When one would fire.
	 */
	private function check_event( array $details, string $event ) {
		if ( isset( $details['triggers'][ $event ] ) ) {
			self::refuse( $details['name'], sprintf( 'it has an %s trigger, which the restore would fire', $event ) );
		}
		if ( isset( $details['cascades'][ $event ] ) ) {
			self::refuse( $details['name'], sprintf( 'a foreign key of another table cascades on %s of its rows, which the restore would fire', $event ) );
		}
	}

	/**
	 * Checks a stored before-image: it decodes, has the table's columns and key, and fits one statement.
	 *
	 * @param array       $details     Table details.
	 * @param string      $before_data The compressed before-image.
	 * @param array       $key_values  The row's key values from its pk_json.
	 * @param string      $operation   `U` or `D`.
	 * @param string|null $after_hash  The row's after-hash, null for a deleted row.
	 * @throws RuntimeException When it refuses the undo.
	 */
	private function check_before_image( array $details, string $before_data, array $key_values, string $operation, $after_hash ) {
		try {
			$before_row = Row_Image::decode_before_data( $before_data );
		} catch ( RuntimeException $undecodable ) {
			self::refuse( $details['name'], 'a recorded row cannot be decoded' );
		}
		$recorded_columns = array_map( 'strval', array_keys( $before_row ) );
		$current_columns  = array_map( 'strval', array_keys( $details['columns'] ) );
		sort( $recorded_columns, SORT_STRING );
		sort( $current_columns, SORT_STRING );
		if ( $recorded_columns !== $current_columns ) {
			self::refuse( $details['name'], 'its columns changed since the command' );
		}
		foreach ( $key_values as $column_name => $key_value ) {
			if ( null === $before_row[ $column_name ] || (string) $before_row[ $column_name ] !== (string) $key_value ) {
				self::refuse( $details['name'], 'a recorded row does not match its key' );
			}
		}
		// The options table's collation compares option names without regard to case. A
		// statement that renames options, such as a search-replace, records this row
		// unchanged; writing it back as it was changes nothing, so only that is allowed.
		if ( $this->is_options_table( $details ) && isset( $before_row['option_name'] ) && strtolower( (string) $before_row['option_name'] ) === Command::ENABLED_OPTION
			&& ( 'U' !== $operation || null === $after_hash || ! hash_equals( (string) $after_hash, Row_Image::after_hash( $before_row ) ) )
		) {
			self::refuse_enabled_option( $details['name'] );
		}
		$quoted_table = $this->quoted_table( $details );
		try {
			$statement_bytes = 'U' === $operation
				? Restore_Statements::update_bytes( $this->database, $quoted_table, $details, $before_row, $this->results_charset )
				: Restore_Statements::insert_bytes( $quoted_table, $details, $before_row );
		} catch ( RuntimeException $unexpected_key ) {
			self::refuse( $details['name'], rtrim( $unexpected_key->getMessage(), '.' ) );
		} catch ( InvalidArgumentException $unusable_name ) {
			self::refuse( $details['name'], 'a column name cannot be used: ' . rtrim( lcfirst( $unusable_name->getMessage() ), '.' ) );
		}
		if ( $statement_bytes + strlen( Journal::QUERY_MARKER ) > $this->statement_room ) {
			self::refuse( $details['name'], "a recorded row does not fit into one statement under the server's max_allowed_packet" );
		}
	}

	/**
	 * Whether a table is the site's options table.
	 *
	 * @param array $details Table details.
	 * @return bool
	 */
	private function is_options_table( array $details ): bool {
		return '' !== $this->options_table && array() !== Table_Details::matching_names( $details['name'], array( $this->options_table ), $this->lower_case_table_names );
	}

	/**
	 * Refuses when a row the command inserted into the options table is now the option that turns recording on.
	 *
	 * An inserted row is deleted by its key, so its name is read from the table.
	 *
	 * @param array[] $option_keys Key values of inserted rows of the options table.
	 * @throws RuntimeException When one of them is that option, or the read fails.
	 */
	private function check_inserted_options( array $option_keys ) {
		$details = $this->table( $this->options_table );
		if ( ! isset( $details['columns']['option_name'] ) ) {
			return;
		}
		foreach ( array_chunk( $option_keys, Before_Image::READ_BATCH_ROWS ) as $batch ) {
			try {
				$rows = $this->queries->read_rows(
					'SELECT COUNT(*) AS enabled_rows FROM ' . $this->quoted_table( $details )
					. ' WHERE ' . Key_Queries::key_condition( $this->database, $details, $batch, $this->results_charset )
					. $this->database->prepare( ' AND option_name = %s', Command::ENABLED_OPTION )
				);
			} catch ( RuntimeException $read_failed ) {
				self::refuse( $details['name'], 'it cannot be read: ' . rtrim( $read_failed->getMessage(), '.' ) );
			}
			if ( isset( $rows[0]['enabled_rows'] ) && (int) $rows[0]['enabled_rows'] > 0 ) {
				self::refuse_enabled_option( $details['name'] );
			}
		}
	}

	/**
	 * Refuses a row of the option that turns recording on.
	 *
	 * @param string $table_name The options table.
	 * @throws RuntimeException Always.
	 */
	private static function refuse_enabled_option( string $table_name ) {
		self::refuse( $table_name, sprintf( 'a recorded row is the option %s, which only wp undo enable and wp undo disable change', Command::ENABLED_OPTION ) );
	}

	/**
	 * Reads a table's details and storage engine.
	 *
	 * @param Table_Details $table_details The reader.
	 * @param string        $table_name    The table name.
	 * @throws RuntimeException With a message that names the table, when it cannot be read.
	 * @return array The details and the engine ('' when the server names none).
	 */
	private function read_table( Table_Details $table_details, string $table_name ): array {
		try {
			$details = $table_details->of( $table_name, $this->database_name, $this->lower_case_table_names );
			$engines = $this->queries->read_rows( $this->database->prepare( 'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s LIMIT 2', $this->database_name, $details['name'] ) );
		} catch ( RuntimeException $lookup_failed ) {
			self::refuse( $table_name, 'it cannot be read: ' . rtrim( $lookup_failed->getMessage(), '.' ) );
		} catch ( InvalidArgumentException $unusable_name ) {
			self::refuse( $table_name, 'its name cannot be used: ' . rtrim( lcfirst( $unusable_name->getMessage() ), '.' ) );
		}
		$engine = 1 === count( $engines ) && null !== $engines[0]['engine'] ? (string) $engines[0]['engine'] : '';
		return array( $details, $engine );
	}

	/**
	 * What the table checks depend on, as one comparable text.
	 *
	 * @param array  $details Table details.
	 * @param string $engine  The storage engine.
	 * @return string
	 */
	private static function signature( array $details, string $engine ): string {
		return serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared in memory, never stored.
			array(
				$details['name'],
				$details['temporary'],
				$details['primary_key'],
				$details['columns'],
				$details['triggers'],
				$details['cascades'],
				strtolower( $engine ),
			)
		);
	}

	/**
	 * Refuses the undo with a message that names the table.
	 *
	 * @param string $table_name The table.
	 * @param string $reason     Why, without a full stop.
	 * @throws RuntimeException Always.
	 */
	private static function refuse( string $table_name, string $reason ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed by WP-CLI as plain text, never as HTML.
		throw new RuntimeException( sprintf( 'Table %s cannot be restored: %s.', Output::printable( $table_name ), $reason ) );
	}
}
