<?php
/**
 * Recording the rows of single-row inserts and upserts.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Takes the key of an insert, reads the row an upsert may collide with, and
 * records the new row once the statement has run.
 *
 * See docs/design.md "Inserts" and "Upserts".
 *
 * @since 1.0.0
 */
final class Insert_Recorder {

	/** @var \wpdb */
	private $database;

	/** @var Session */
	private $session;

	/** @var Entry */
	private $entry;

	/** @var Before_Image */
	private $rows;

	/**
	 * Creates the insert recorder of one command.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb        $database The database connection.
	 * @param Session      $session  The session tracking.
	 * @param Entry        $entry    The entry.
	 * @param Before_Image $rows     The rows of the command.
	 */
	public function __construct( $database, Session $session, Entry $entry, Before_Image $rows ) {
		$this->database = $database;
		$this->session  = $session;
		$this->entry    = $entry;
		$this->rows     = $rows;
	}

	/**
	 * Prepares the record of an insert or upsert without reasons, in its own filter.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement An insert or upsert that passed the checks of every row write.
	 * @param array     $details   Table details from Table_Details::of().
	 * @param string    $label     Class and table, for debug output.
	 * @throws RuntimeException When the read of an upsert or a journal write fails, which stops recording.
	 * @return array|null `insert_key` (see Insert_Keys::insert_key()) and `found` (rows the upsert's read
	 *                    found), for the result check; null when the statement is not recorded row by row.
	 */
	public function record( Statement $statement, array $details, string $label ) {
		$insert_key = Insert_Keys::insert_key( $details, $statement->get_columns(), $statement->get_values(), $this->session->sql_mode() );
		if ( null === $insert_key ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'the key of the new row cannot be known exactly' );
			return null;
		}
		$prepared = array(
			'insert_key' => $insert_key,
			'found'      => 0,
		);
		if ( Statement::INSERT === $statement->get_class() ) {
			$this->entry->debug( sprintf( '%s: the row is recorded once the statement has run.', $label ) );
			return $prepared;
		}

		$read = Insert_Keys::upsert_where( $this->database, $details, $statement->get_columns(), $statement->get_values(), $this->session->character_set_client(), $this->session->sql_mode() );
		if ( $read['refused'] ) {
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'a unique key it may hit cannot be read exactly' );
			return null;
		}
		if ( null === $read['where'] ) {
			$this->entry->debug( sprintf( '%s: no unique key can collide, nothing is read.', $label ) );
			return $prepared;
		}

		$result = $this->rows->read(
			$read['where'],
			Statement::quote_identifier( (string) $statement->get_table() ),
			$details,
			'U',
			false,
			function () {
				$this->entry->write_open();
			},
			1
		);
		$this->entry->debug( sprintf( '%s: %d %s found, %d recorded, %d recorded before.', $label, $result['found'], 1 === $result['found'] ? 'row' : 'rows', $result['recorded'], $result['already_touched'] ) );
		if ( array() !== $result['reasons'] ) {
			$this->entry->give( $label, array_values( array_unique( $result['reasons'] ) ), 'more than one row may collide, or the row found cannot be read exactly' );
		}
		if ( '' !== $result['stopped'] ) {
			$this->entry->stop_at_limit( Recording_Limits::WARNINGS[ $result['stopped'] ] );
			return null;
		}
		if ( ! $result['complete'] ) {
			return null;
		}
		$prepared['found'] = $result['found'];
		return $prepared;
	}

	/**
	 * Checks the result of an insert or upsert that ran without error, and keeps the row it inserted.
	 *
	 * An upsert that found a row must report 0 or 2 affected rows: its row is
	 * recorded already. Otherwise exactly 1 row must be affected, and the new
	 * row's key is taken from the values or from the insert id the
	 * connection reported.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $check  What record() returned, with `details`, `class` and the statement's `counts`.
	 * @param string $label  Class and table, for debug output.
	 */
	public function settle( array $check, string $label ) {
		$affected = $check['counts']['affected'];
		if ( Statement::UPSERT === $check['class'] && $check['found'] > 0 ) {
			if ( 0 !== $affected && 2 !== $affected ) {
				$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows affected after a row was found', $affected ) );
			}
			return;
		}
		if ( 1 !== $affected ) {
			$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), sprintf( '%d rows affected where one row was to be inserted', $affected ) );
			return;
		}

		$key_values = Insert_Keys::inserted_key_values( $check['details'], $check['insert_key'], (string) $check['counts']['insert_id'] );
		if ( null === $key_values ) {
			$this->entry->give( $label, array( Recorder::REASON_ROWS_MISMATCH ), 'the connection reported no generated id' );
			return;
		}
		$pk_json = Row_Image::pk_json( $key_values, $check['details']['primary_key'] );
		if ( strlen( $pk_json ) > Row_Image::PK_JSON_BYTES ) {
			// Never cut: a cut key would find no row, or another one.
			$this->entry->give( $label, array( Statement::REASON_UNSUPPORTED_STATEMENT ), 'the key is longer than the journal holds' );
			return;
		}

		$stopped = $this->rows->keep_inserted( $check['details'], $pk_json );
		$this->entry->debug( sprintf( '%s: the inserted row is recorded.', $label ) );
		if ( '' !== $stopped ) {
			$this->entry->stop_at_limit( Recording_Limits::WARNINGS[ $stopped ] );
		}
	}
}
