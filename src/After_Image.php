<?php
/**
 * Reading rows after the command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use RuntimeException;

/**
 * Reads the after-image of every row in the journal at close and writes its hash and operation.
 *
 * See docs/design.md "After-images". The rows come from Before_Image, the
 * reads are bounded as the before-image reads are.
 *
 * @since 1.0.0
 */
final class After_Image {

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
	 * The before-images of the command, which say which rows to read.
	 *
	 * @var Before_Image
	 */
	private $before_images;

	/**
	 * Creates the after-image reader of one command.
	 *
	 * @since 1.0.0
	 *
	 * @param Journal          $journal       The journal.
	 * @param Package_Queries  $queries       Sends the package's queries.
	 * @param Recording_Limits $limits        The size limit and the memory guard.
	 * @param Before_Image     $before_images The before-images of the command.
	 */
	public function __construct( Journal $journal, Package_Queries $queries, Recording_Limits $limits, Before_Image $before_images ) {
		$this->journal       = $journal;
		$this->queries       = $queries;
		$this->limits        = $limits;
		$this->before_images = $before_images;
	}

	/**
	 * Reads the after-image of every row in the journal and writes each row's hash and operation.
	 *
	 * Per table and 500 rows: one query for the keys that still exist and
	 * their size, then the rows in groups of at most 8 MB and 50,000 values,
	 * under the memory guard. A row larger than 8 MB is read alone: it is
	 * only hashed, column by column, so only the memory guard stops the
	 * reads. The operation follows docs/design.md "The operation of a row":
	 * a row with a before-image is `U` with its hash when it exists at the
	 * end and `D` without when it is gone; an inserted row is `I` with its
	 * hash, or, when it is gone, deleted from the journal. When the guard
	 * stops the reads, the rows not read keep the operation they were
	 * written with and no hash.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $entry_id              The entry.
	 * @param string $database_name         The entry's database.
	 * @param string $results_character_set The session's character_set_results now, in which keys go back.
	 * @throws RuntimeException When a read or a journal write fails.
	 * @return array `stopped` ('' when every row was read, `memory` when the memory guard stopped
	 *               the reads), `not_fetched` (rows the size read found and the row read did not
	 *               return) and `gone_unseen` (rows no recorded DELETE found that are gone).
	 */
	public function write( int $entry_id, string $database_name, string $results_character_set ): array {
		$seqs_by_table = array();
		$operations    = array();
		foreach ( $this->before_images->written_rows() as $seq => $written_row ) {
			$seqs_by_table[ $written_row[0] ][ $written_row[1] ] = $seq;
			$operations[ $seq ]                                  = $written_row[2];
		}

		$tables  = $this->before_images->written_tables();
		$results = array();
		$outcome = array(
			'stopped'     => '',
			'not_fetched' => 0,
			'gone_unseen' => 0,
		);
		foreach ( $seqs_by_table as $table_key => $seq_by_pk ) {
			$details      = $tables[ $table_key ];
			$quoted_table = Key_Queries::qualified_table( $database_name, $details['name'] );
			$size_alias   = Key_Queries::row_bytes_alias( $details );
			foreach ( array_chunk( $seq_by_pk, Before_Image::READ_BATCH_ROWS, true ) as $batch ) {
				$keys = array();
				foreach ( array_keys( $batch ) as $pk_json ) {
					$keys[ $pk_json ] = Row_Image::pk_values( (string) $pk_json );
				}
				$existing = array();
				foreach ( $this->before_images->read_by_key( $quoted_table, $details, array_values( $keys ), 'bytes', $results_character_set ) as $key_row ) {
					$existing[ Row_Image::pk_json( Key_Queries::key_values( $key_row, $details ), $details['primary_key'] ) ] = (int) $key_row[ $size_alias ];
				}
				foreach ( $batch as $pk_json => $seq ) {
					if ( ! isset( $existing[ $pk_json ] ) ) {
						$results[ $seq ] = self::gone( $operations[ $seq ] );
						if ( ! $this->before_images->was_found_by_delete( $table_key, (string) $pk_json ) ) {
							++$outcome['gone_unseen'];
						}
					}
				}

				$group       = array();
				$group_bytes = 0;
				foreach ( $existing as $pk_json => $row_bytes ) {
					if ( ! isset( $batch[ $pk_json ] ) ) {
						continue;
					}
					// A row above the fetch budget is read alone: it is only hashed, never encoded or kept.
					if ( Before_Image::group_is_full( $group, $group_bytes, $row_bytes, $details ) ) {
						$outcome['stopped'] = $this->hash_group( $quoted_table, $details, $group, $group_bytes, $batch, $operations, $results, $outcome['not_fetched'], $results_character_set );
						if ( '' !== $outcome['stopped'] ) {
							break 3;
						}
						$group       = array();
						$group_bytes = 0;
					}
					$group[ $pk_json ] = $keys[ $pk_json ];
					$group_bytes      += $row_bytes;
				}
				if ( array() !== $group ) {
					$outcome['stopped'] = $this->hash_group( $quoted_table, $details, $group, $group_bytes, $batch, $operations, $results, $outcome['not_fetched'], $results_character_set );
					if ( '' !== $outcome['stopped'] ) {
						break 2;
					}
				}
			}//end foreach
		}//end foreach

		ksort( $results );
		$dropped = array_keys(
			array_filter(
				$results,
				static function ( $result ) {
					return null === $result;
				}
			)
		);
		foreach ( array_chunk( array_filter( $results ), Before_Image::JOURNAL_BATCH_ROWS, true ) as $batch ) {
			$this->queries->run(
				function () use ( $entry_id, $batch ) {
					$this->journal->update_row_results( $entry_id, $batch );
				}
			);
		}
		// A row the command inserted that is gone at close is no longer part of the entry.
		foreach ( array_chunk( $dropped, Before_Image::JOURNAL_BATCH_ROWS ) as $seqs ) {
			$this->queries->run(
				function () use ( $entry_id, $seqs ) {
					$this->journal->delete_entry_rows( $entry_id, $seqs );
				}
			);
			$this->before_images->forget_written( $seqs );
		}
		return $outcome;
	}

	/**
	 * The result of a row that is gone at close: `D` for a row with a before-image, null (dropped) for an inserted row.
	 *
	 * @param string $operation The operation the row was written with.
	 * @return array|null
	 */
	private static function gone( string $operation ) {
		return 'I' === $operation ? null : array( 'D', null );
	}

	/**
	 * Reads one group of after-images and notes each row's operation and hash.
	 *
	 * @param string  $quoted_table The table, qualified.
	 * @param array   $details      Table details.
	 * @param array[] $group        Key values by pk_json.
	 * @param int     $group_bytes  The estimated size of the group.
	 * @param int[]   $seq_by_pk    Sequence numbers by pk_json.
	 * @param array   $operations   The operation each row was written with, by sequence number.
	 * @param array   $results      Operations and hashes by sequence number, filled here; null for a dropped row.
	 * @param int     $not_fetched  Rows the size read found and the row read did not return, counted here.
	 * @param string  $results_character_set The session's character_set_results.
	 * @throws RuntimeException When the read fails.
	 * @return string '' or `memory` when the memory guard stopped the reads.
	 */
	private function hash_group( string $quoted_table, array $details, array $group, int $group_bytes, array $seq_by_pk, array $operations, array &$results, int &$not_fetched, string $results_character_set ): string {
		if ( $this->limits->memory_would_be_close( Before_Image::fetch_memory( $details, count( $group ), $group_bytes ) ) ) {
			return 'memory';
		}
		foreach ( $this->before_images->read_by_key( $quoted_table, $details, array_values( $group ), 'row', $results_character_set ) as $row ) {
			$pk_json = Row_Image::pk_json( $row, $details['primary_key'] );
			if ( isset( $seq_by_pk[ $pk_json ] ) ) {
				$seq             = $seq_by_pk[ $pk_json ];
				$results[ $seq ] = array( 'I' === $operations[ $seq ] ? 'I' : 'U', Row_Image::after_hash( $row ) );
			}
		}
		foreach ( array_keys( $group ) as $pk_json ) {
			$seq = $seq_by_pk[ $pk_json ];
			if ( ! array_key_exists( $seq, $results ) ) {
				// Gone between the size read and the row read, or its key does not read back.
				$results[ $seq ] = self::gone( $operations[ $seq ] );
				++$not_fetched;
			}
		}
		return '';
	}
}
