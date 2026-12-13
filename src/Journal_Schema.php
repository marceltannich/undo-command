<?php
/**
 * The definition of the journal tables.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;
use RuntimeException;

/**
 * Creates, inspects and checks the journal tables.
 *
 * See docs/design.md "The journal": `wp undo enable` inspects every existing
 * journal table, creates the missing ones and inspects both again; the
 * recorder checks once per command that both exist. Reads and writes of
 * entries and rows are Journal's.
 *
 * @since 1.0.0
 */
final class Journal_Schema {

	/**
	 * The columns of docs/design.md "The journal", per table, in order: type
	 * as MySQL 8 spells it, nullable, default (null for none) and whether the
	 * column is AUTO_INCREMENT.
	 *
	 * @since 1.0.0
	 */
	const COLUMNS = array(
		Journal::ENTRIES_TABLE => array(
			'id'              => array( 'bigint unsigned', false, null, true ),
			'blog_id'         => array( 'bigint unsigned', false, '0', false ),
			'command'         => array( 'text', false, null, false ),
			'wp_user'         => array( 'bigint unsigned', false, '0', false ),
			'system_user'     => array( 'varchar(64)', false, '', false ),
			'started_at'      => array( 'datetime', false, null, false ),
			'finished_at'     => array( 'datetime', true, null, false ),
			'status'          => array( 'varchar(20)', false, null, false ),
			'partial_reasons' => array( 'text', true, null, false ),
			'row_count'       => array( 'int unsigned', false, '0', false ),
			'byte_count'      => array( 'bigint unsigned', false, '0', false ),
			'excluded_count'  => array( 'int unsigned', false, '0', false ),
			'undone_by'       => array( 'bigint unsigned', true, null, false ),
		),
		Journal::ROWS_TABLE    => array(
			'id'          => array( 'bigint unsigned', false, null, true ),
			'entry_id'    => array( 'bigint unsigned', false, null, false ),
			'seq'         => array( 'int unsigned', false, null, false ),
			'table_name'  => array( 'varbinary(255)', false, null, false ),
			'pk_json'     => array( 'varbinary(255)', false, null, false ),
			'operation'   => array( 'char(1)', false, null, false ),
			'before_data' => array( 'longblob', true, null, false ),
			'after_hash'  => array( 'binary(20)', true, null, false ),
		),
	);

	/**
	 * The keys of docs/design.md "The journal", per table: name, whether it is
	 * unique, and its columns in order.
	 *
	 * @since 1.0.0
	 */
	const KEYS = array(
		Journal::ENTRIES_TABLE => array(
			'PRIMARY'     => array( true, array( 'id' ) ),
			'blog_status' => array( false, array( 'blog_id', 'status' ) ),
		),
		Journal::ROWS_TABLE    => array(
			'PRIMARY'   => array( true, array( 'id' ) ),
			'entry_seq' => array( false, array( 'entry_id', 'seq' ) ),
			'pk_table'  => array( false, array( 'pk_json', 'table_name', 'entry_id' ) ),
		),
	);

	/**
	 * The column and key lines of the CREATE TABLE statements, from
	 * docs/design.md without its comments. COLUMNS and KEYS describe the same
	 * tables; the check after CREATE TABLE fails if the two drift apart.
	 *
	 * @since 1.0.0
	 */
	const CREATE_DEFINITIONS = array(
		Journal::ENTRIES_TABLE => "
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint unsigned NOT NULL DEFAULT 0,
  command text NOT NULL,
  wp_user bigint unsigned NOT NULL DEFAULT 0,
  system_user varchar(64) NOT NULL DEFAULT '',
  started_at datetime NOT NULL,
  finished_at datetime NULL,
  status varchar(20) NOT NULL,
  partial_reasons text NULL,
  row_count int unsigned NOT NULL DEFAULT 0,
  byte_count bigint unsigned NOT NULL DEFAULT 0,
  excluded_count int unsigned NOT NULL DEFAULT 0,
  undone_by bigint unsigned NULL,
  PRIMARY KEY (id),
  KEY blog_status (blog_id, status)
",
		Journal::ROWS_TABLE    => '
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint unsigned NOT NULL,
  seq int unsigned NOT NULL,
  table_name varbinary(255) NOT NULL,
  pk_json varbinary(255) NOT NULL,
  operation char(1) NOT NULL,
  before_data longblob NULL,
  after_hash binary(20) NULL,
  PRIMARY KEY (id),
  KEY entry_seq (entry_id, seq),
  KEY pk_table (pk_json, table_name, entry_id)
',
	);

	/**
	 * The database connection.
	 *
	 * @var \wpdb
	 */
	private $database;

	/**
	 * The journal whose tables this describes: their names and database.
	 *
	 * @var Journal
	 */
	private $journal;

	/**
	 * Why the last install() could not create or verify the tables, or ''.
	 *
	 * @var string
	 */
	private $install_error = '';

	/**
	 * The table that made the last install() stop before creating anything,
	 * and its first difference from the definition. Empty when none did.
	 *
	 * @var string[]
	 */
	private $mismatch = array();

	/**
	 * Why an existing journal table could not be checked in step 1, as a sentence, or ''.
	 *
	 * @var string
	 */
	private $check_error = '';

	/**
	 * Creates the schema of a journal.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb        $database The database connection.
	 * @param Journal|null $journal  The journal on the same connection; a new one when null.
	 */
	public function __construct( $database, $journal = null ) {
		$this->database = $database;
		$this->journal  = null === $journal ? new Journal( $database ) : $journal;
	}

	/**
	 * Name of the table that holds one row per recorded command.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function entries_table(): string {
		return $this->journal->entries_table();
	}

	/**
	 * Name of the table that holds the recorded rows of every entry.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function rows_table(): string {
		return $this->journal->rows_table();
	}

	/**
	 * Says why a journal table name cannot be used, before anything is created.
	 *
	 * A long table prefix can make a name longer than the 64 characters
	 * MySQL and MariaDB allow.
	 *
	 * @since 1.0.0
	 *
	 * @return string The reason, as a sentence, or '' when both names can be used.
	 */
	public function table_name_error(): string {
		foreach ( $this->table_names() as $table_name ) {
			try {
				Statement::quote_identifier( $table_name );
			} catch ( InvalidArgumentException $invalid_name ) {
				return sprintf( 'The journal table name %s cannot be used: %s', $table_name, lcfirst( $invalid_name->getMessage() ) );
			}
		}

		return '';
	}

	/**
	 * Creates the journal tables that are missing and checks both.
	 *
	 * Three steps (docs/design.md "The journal"): inspect every existing
	 * journal table and stop before creating anything if one differs from the
	 * definition; create the missing ones; inspect both again. An existing
	 * table is never altered, renamed or dropped, also not one that step 2
	 * created and step 3 rejects.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] The tables this call created.
	 */
	public function install(): array {
		$this->install_error = '';
		$this->mismatch      = array();
		$this->check_error   = '';

		$table_name_error = $this->table_name_error();
		if ( '' !== $table_name_error ) {
			$this->install_error = rtrim( lcfirst( $table_name_error ), '.' );
			return array();
		}

		$missing_tables = array();
		foreach ( $this->table_names() as $journal_table => $table_name ) {
			try {
				$inspection = $this->inspect( $journal_table, $table_name );
			} catch ( RuntimeException $failed_check ) {
				// A failed query must not read as "no such table" or "no
				// trigger": that would create tables or accept a journal
				// that was never checked.
				$this->check_error = sprintf( 'Table %s could not be checked: %s', $table_name, $failed_check->getMessage() );
				return array();
			}
			if ( ! $inspection['exists'] ) {
				$missing_tables[ $journal_table ] = $table_name;
			} elseif ( '' !== $inspection['difference'] ) {
				$this->mismatch = array(
					'table'      => $table_name,
					'difference' => $inspection['difference'],
				);
				return array();
			}
		}

		$created_tables = array();
		foreach ( $missing_tables as $journal_table => $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The identifier is quoted by the helper; the rest is fixed text.
			$created = $this->database->query( 'CREATE TABLE IF NOT EXISTS ' . Statement::quote_identifier( $table_name ) . ' (' . self::CREATE_DEFINITIONS[ $journal_table ] . ') ENGINE=InnoDB ' . $this->database->get_charset_collate() );
			if ( false === $created ) {
				$this->install_error = Journal::database_error( (string) $this->database->last_error );
				return $created_tables;
			}
			$created_tables[] = $table_name;
		}

		foreach ( $this->table_names() as $journal_table => $table_name ) {
			try {
				$inspection = $this->inspect( $journal_table, $table_name );
			} catch ( RuntimeException $failed_check ) {
				$this->install_error = sprintf( 'table %s could not be checked: %s', $table_name, $failed_check->getMessage() );
				return $created_tables;
			}
			if ( ! $inspection['exists'] ) {
				$this->install_error = sprintf( 'table %s does not exist after CREATE TABLE', $table_name );
				return $created_tables;
			}
			if ( '' !== $inspection['difference'] ) {
				$this->install_error = sprintf( 'table %s does not match the journal definition: %s', $table_name, $inspection['difference'] );
				return $created_tables;
			}
		}

		return $created_tables;
	}

	/**
	 * Why the last install() could not check an existing journal table before creating anything.
	 *
	 * @since 1.0.0
	 *
	 * @return string A sentence that names the table and the database error, or '' when every check ran.
	 */
	public function check_error(): string {
		return $this->check_error;
	}

	/**
	 * Why the last install() could not create or verify the tables.
	 *
	 * @since 1.0.0
	 *
	 * @return string The reason, or '' when there was none.
	 */
	public function install_error(): string {
		return $this->install_error;
	}

	/**
	 * The existing table that made the last install() stop before creating anything.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] `table` and `difference`, or an empty array when no table differed.
	 */
	public function mismatch(): array {
		return $this->mismatch;
	}

	/**
	 * The first existing journal table that differs from its definition, without creating anything.
	 *
	 * The same inspection as install() step 1: engine InnoDB, columns, keys,
	 * and no trigger, CHECK or foreign key. A missing table is not a difference.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When a query fails.
	 * @return string[] `table` and `difference`, or an empty array when every existing table matches.
	 */
	public function existing_difference(): array {
		foreach ( $this->table_names() as $journal_table => $table_name ) {
			$inspection = $this->inspect( $journal_table, $table_name );
			if ( $inspection['exists'] && '' !== $inspection['difference'] ) {
				return array(
					'table'      => $table_name,
					'difference' => $inspection['difference'],
				);
			}
		}
		return array();
	}

	/**
	 * Names the journal tables that do not exist.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the lookup query fails.
	 *
	 * @return string[] Table names, entries table first.
	 */
	public function missing_tables(): array {
		$missing_tables = array();
		foreach ( $this->table_names() as $table_name ) {
			if ( array() === $this->existing_tables( $table_name ) ) {
				$missing_tables[] = $table_name;
			}
		}

		return $missing_tables;
	}

	/**
	 * Names the journal tables that do not exist, with one query.
	 *
	 * The recorder runs this once per command, at the first write, so it
	 * takes the server's lower_case_table_names from the session query that
	 * runs at the same moment instead of reading it again. The query is
	 * qualified with the journal's database and announced as a package query.
	 *
	 * @since 1.0.0
	 *
	 * @param int $lower_case_table_names The server's lower_case_table_names.
	 * @throws RuntimeException When the query fails.
	 * @return string[] Table names, entries table first.
	 */
	public function missing_tables_for( int $lower_case_table_names ): array {
		$database_name   = $this->journal->database_name();
		$query           = $this->journal->announce(
			'' === $database_name
				? $this->database->prepare(
					'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) IN (LOWER(%s), LOWER(%s)) LIMIT 10' . Journal::QUERY_MARKER,
					$this->entries_table(),
					$this->rows_table()
				)
				: $this->database->prepare(
					'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND LOWER(TABLE_NAME) IN (LOWER(%s), LOWER(%s)) LIMIT 10' . Journal::QUERY_MARKER,
					$database_name,
					$this->entries_table(),
					$this->rows_table()
				)
		);
		$candidate_names = $this->checked_result(
			function () use ( $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return $this->database->get_col( $query );
			}
		);

		$missing_tables = array();
		foreach ( $this->table_names() as $table_name ) {
			if ( array() === Table_Details::matching_names( $table_name, array_map( 'strval', $candidate_names ), $lower_case_table_names ) ) {
				$missing_tables[] = $table_name;
			}
		}

		return $missing_tables;
	}

	/**
	 * The full table names, keyed by the journal table they hold.
	 *
	 * @return string[]
	 */
	private function table_names(): array {
		return array(
			Journal::ENTRIES_TABLE => $this->entries_table(),
			Journal::ROWS_TABLE    => $this->rows_table(),
		);
	}

	/**
	 * Names of the existing tables that the server treats as $table_name.
	 *
	 * @param string $table_name The table name.
	 * @throws RuntimeException When a query fails.
	 * @return string[]
	 */
	private function existing_tables( string $table_name ): array {
		$candidate_names        = $this->checked_result(
			function () use ( $table_name ) {
				return $this->database->get_col(
					$this->database->prepare(
						'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(%s)',
						$table_name
					)
				);
			}
		);
		$lower_case_table_names = $this->checked_result(
			function () {
				return $this->database->get_var( 'SELECT @@lower_case_table_names' );
			}
		);

		return Table_Details::matching_names( $table_name, array_map( 'strval', $candidate_names ), (int) $lower_case_table_names );
	}

	/**
	 * Runs one inspection query and fails instead of returning a partial answer.
	 *
	 * For a failed query wpdb returns an empty result, which would read as
	 * "no such table" or "no trigger". The error is cleared first, so that
	 * only an error of this query counts.
	 *
	 * @param callable $run_query Sends one query through wpdb and returns its result.
	 * @throws RuntimeException With the database error when the query failed.
	 * @return mixed The result.
	 */
	private function checked_result( callable $run_query ) {
		$this->database->flush();
		$result         = $run_query();
		$database_error = trim( (string) $this->database->last_error );
		if ( '' !== $database_error || null === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught in install() and printed by WP-CLI as plain text, never as HTML.
			throw new RuntimeException( Journal::database_error( $database_error ) );
		}

		return $result;
	}

	/**
	 * Reads one journal table's structure and compares it with the definition.
	 *
	 * @param string $journal_table Journal::ENTRIES_TABLE or Journal::ROWS_TABLE.
	 * @param string $table_name    The full table name.
	 * @throws RuntimeException When a query fails.
	 * @return array `exists` (bool) and `difference` ('' when the table matches).
	 */
	private function inspect( string $journal_table, string $table_name ): array {
		$existing_tables = $this->existing_tables( $table_name );
		if ( array() === $existing_tables ) {
			return array(
				'exists'     => false,
				'difference' => '',
			);
		}
		if ( count( $existing_tables ) > 1 ) {
			return array(
				'exists'     => true,
				'difference' => sprintf( '%d tables match this name', count( $existing_tables ) ),
			);
		}
		$existing_table = $existing_tables[0];

		// information_schema may compare names without regard to case, so
		// every query also returns TABLE_NAME, and only exact rows count.
		$table_rows  = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s'
		);
		$column_rows = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION'
		);
		$index_rows  = $this->exact_rows(
			$existing_table,
			'SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq_in_index, COLUMN_NAME AS column_name, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s'
		);
		if ( array() === $table_rows ) {
			// Dropped between the two reads.
			return array(
				'exists'     => false,
				'difference' => '',
			);
		}
		$table_row               = $table_rows[0];
		$table_row['is_mariadb'] = false !== stripos( (string) $this->database->db_server_info(), 'MariaDB' );

		return array(
			'exists'     => true,
			'difference' => Journal_Structure::difference( $journal_table, $table_row, $column_rows, $index_rows, $this->attachment_rows( $existing_table ) ),
		);
	}

	/**
	 * CHECK constraints and foreign keys of a table, foreign keys of other
	 * tables that point at it, and its triggers, in that order.
	 *
	 * @param string $table_name The exact table name.
	 * @throws RuntimeException When a query fails.
	 * @return array[] Rows as Journal_Structure::difference() takes them.
	 */
	private function attachment_rows( string $table_name ): array {
		$attachment_rows = array();

		$constraint_rows = $this->exact_rows(
			$table_name,
			"SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS name, CONSTRAINT_TYPE AS constraint_type FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_TYPE IN ('CHECK', 'FOREIGN KEY') ORDER BY CONSTRAINT_TYPE, CONSTRAINT_NAME"
		);
		foreach ( $constraint_rows as $constraint_row ) {
			$attachment_rows[] = array(
				'kind' => 'CHECK' === $constraint_row['constraint_type'] ? 'check' : 'foreign key',
				'name' => (string) $constraint_row['name'],
			);
		}

		$referencing_rows = $this->exact_rows(
			$table_name,
			'SELECT REFERENCED_TABLE_NAME AS table_name, CONSTRAINT_NAME AS name, TABLE_NAME AS referencing_table FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = %s ORDER BY CONSTRAINT_NAME'
		);
		foreach ( $referencing_rows as $referencing_row ) {
			$attachment_rows[] = array(
				'kind'  => 'referencing foreign key',
				'name'  => (string) $referencing_row['name'],
				'table' => (string) $referencing_row['referencing_table'],
			);
		}

		$trigger_rows = $this->exact_rows(
			$table_name,
			'SELECT EVENT_OBJECT_TABLE AS table_name, TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = %s ORDER BY TRIGGER_NAME'
		);
		foreach ( $trigger_rows as $trigger_row ) {
			$attachment_rows[] = array(
				'kind' => 'trigger',
				'name' => (string) $trigger_row['name'],
			);
		}

		return $attachment_rows;
	}

	/**
	 * Runs an information_schema query for one table and keeps the rows of exactly that table.
	 *
	 * @param string $table_name The exact table name.
	 * @param string $query      A query with one %s placeholder for the table name that returns `table_name`.
	 *                           Only fixed strings from this class.
	 * @throws RuntimeException When the query fails.
	 * @return array[]
	 */
	private function exact_rows( string $table_name, string $query ): array {
		$rows = $this->checked_result(
			function () use ( $table_name, $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is one of the fixed strings in inspect() and attachment_rows().
				return $this->database->get_results( $this->database->prepare( $query, $table_name ), ARRAY_A );
			}
		);

		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $table_name ) {
					return $table_name === $row['table_name'];
				}
			)
		);
	}
}
