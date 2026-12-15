<?php
/**
 * A stand-in for $wpdb, so that the recorder can be tested without WordPress
 * or a database server. Every query is logged. A query passes the `query`
 * filter first, as in wpdb::query(), when $query_filter is set.
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

namespace Tannich\Undo_Command\Tests\Unit;

final class Fake_Database {

	public $base_prefix = 'wp_';

	public $prefix = 'wp_';

	public $options = 'wp_options';

	public $last_error = '';

	public $insert_id = 0;

	public $rows_affected = 0;

	public $last_query = '';

	public $num_rows = 0;

	public $dbh = null;

	/**
	 * Every query sent, in order.
	 *
	 * @var string[]
	 */
	public $queries = array();

	/**
	 * How many queries were sent, as wpdb counts them.
	 *
	 * @var int
	 */
	public $num_queries = 0;

	/**
	 * The session variables the session query returns.
	 *
	 * @var array
	 */
	public $session = array(
		'sql_mode'                 => 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',
		'character_set_client'     => 'utf8mb4',
		'character_set_connection' => 'utf8mb4',
		'lower_case_table_names'   => '0',
		'autocommit'               => '1',
		'character_set_results'    => 'utf8mb4',
		'database_name'            => '',
	);

	/**
	 * What SELECT DATABASE() returns. Empty, so that journal queries stay unqualified.
	 *
	 * @var string
	 */
	public $database_name = '';

	/**
	 * Tables the fake knows rows and details of, see add_table(). Lookups of
	 * any other table find nothing.
	 *
	 * @var array[]
	 */
	public $tables = array();

	/**
	 * What SELECT LAST_INSERT_ID() returns.
	 *
	 * @var int
	 */
	public $last_insert_id = 0;

	/**
	 * Tables that information_schema lists.
	 *
	 * @var string[]
	 */
	public $existing_tables = array( 'wp_undo_entries', 'wp_undo_rows' );

	/**
	 * Called with each query. Returns null to let it pass, a Throwable to
	 * throw, or a string to fail the query with that database error.
	 *
	 * @var callable|null
	 */
	public $failure = null;

	/**
	 * Applied to every query before it runs, as the `query` filter.
	 *
	 * @var callable|null
	 */
	public $query_filter = null;

	public $errors_suppressed = false;

	/**
	 * Called with each get_col() query that the fake does not answer itself; returns the column, or null for none.
	 *
	 * @var callable|null
	 */
	public $column_results = null;

	private $next_insert_id = 1;

	public function prepare( $query, ...$args ) {
		$position = 0;
		return preg_replace_callback(
			'/%[sd]/',
			static function ( $placeholder ) use ( $args, &$position ) {
				$value = $args[ $position++ ];
				return '%d' === $placeholder[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function flush() {
		$this->last_error = '';
	}

	public function suppress_errors( $suppress = true ) {
		$was_suppressed          = $this->errors_suppressed;
		$this->errors_suppressed = (bool) $suppress;
		return $was_suppressed;
	}

	public function get_row( $query, $output = 'OBJECT' ) {
		if ( 'ARRAY_A' !== $output ) {
			throw new \LogicException( 'The fake database only returns rows as ARRAY_A.' );
		}
		if ( ! $this->run( $query ) ) {
			return null;
		}
		if ( false !== strpos( $query, '@@SESSION.sql_mode' ) ) {
			return $this->session;
		}
		if ( false !== strpos( $query, '@@SESSION.character_set_results' ) ) {
			// The session read again at close.
			return array_merge( $this->session, array( 'database_name' => $this->database_name ) );
		}
		if ( false !== strpos( $query, 'AS row_total' ) ) {
			// The fake keeps no journal rows.
			return array(
				'row_total'  => '0',
				'byte_total' => '0',
			);
		}
		return null;
	}

	public function get_var( $query ) {
		if ( ! $this->run( $query ) ) {
			return null;
		}
		if ( false !== strpos( $query, 'SELECT DATABASE()' ) ) {
			return $this->database_name;
		}
		if ( false !== strpos( $query, 'SELECT LAST_INSERT_ID()' ) ) {
			return (string) $this->last_insert_id;
		}
		if ( false !== strpos( $query, '@@SESSION.autocommit' ) ) {
			return $this->session['autocommit'];
		}
		return null;
	}

	public function get_col( $query ) {
		if ( ! $this->run( $query ) ) {
			return array();
		}
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			return array_values(
				array_filter(
					$this->existing_tables,
					static function ( $table_name ) use ( $query ) {
						return false !== stripos( $query, "'" . $table_name . "'" );
					}
				)
			);
		}
		if ( null !== $this->column_results ) {
			$column = call_user_func( $this->column_results, $query );
			return null === $column ? array() : $column;
		}
		return array();
	}

	public function query( $query ) {
		if ( ! $this->run( $query ) ) {
			return false;
		}
		if ( 0 === stripos( $query, 'INSERT' ) ) {
			$this->insert_id = $this->next_insert_id++;
			return 1;
		}
		if ( 0 === stripos( $query, 'UPDATE' ) ) {
			$this->rows_affected = 1;
			return 1;
		}
		if ( preg_match( '/^DELETE FROM `wp_undo_rows` WHERE entry_id = \d+ AND seq IN \(([0-9, ]+)\)/', $query, $seqs ) ) {
			// The rows the closer drops were written, so the journal holds each of them once.
			$this->rows_affected = count( explode( ',', $seqs[1] ) );
			return $this->rows_affected;
		}
		return 0;
	}

	public function __construct() {
		$this->add_table(
			'wp_options',
			array(
				'option_id'    => 'int',
				'option_name'  => 'utf8mb4',
				'option_value' => 'utf8mb4',
				'autoload'     => 'utf8mb4',
			),
			array( 'option_id' ),
			array(
				array(
					'option_id'    => '1',
					'option_name'  => 'blogname',
					'option_value' => 'Before',
					'autoload'     => 'on',
				),
			)
		);
		$this->add_table(
			'wp_posts',
			array(
				'ID'          => 'int',
				'post_title'  => 'utf8mb4',
				'post_status' => 'utf8mb4',
			),
			array( 'ID' ),
			array(
				array(
					'ID'          => '1',
					'post_title'  => 'Example',
					'post_status' => 'publish',
				),
			)
		);
		$this->add_table(
			'wp_postmeta',
			array(
				'meta_id' => 'int',
				'post_id' => 'int',
				'note'    => 'utf8mb4',
			),
			array( 'meta_id' ),
			array(
				array(
					'meta_id' => '1',
					'post_id' => '1',
					'note'    => 'x',
				),
			)
		);
	}

	/**
	 * Adds a table. $columns maps names to `int` for an integer column, `auto`
	 * for an AUTO_INCREMENT integer column, or a character set; $rows are rows as wpdb returns them, in key order.
	 */
	public function add_table( $table_name, array $columns, array $primary_key, array $rows = array(), array $triggers = array(), array $cascades = array() ) {
		$this->tables[ $table_name ] = array(
			'columns'     => $columns,
			'primary_key' => $primary_key,
			'rows'        => $rows,
			'triggers'    => $triggers,
			'cascades'    => $cascades,
		);
	}

	public function get_results( $query, $output = 'OBJECT' ) {
		if ( 'ARRAY_A' !== $output ) {
			throw new \LogicException( 'The fake database only returns rows as ARRAY_A.' );
		}
		if ( ! $this->run( $query ) ) {
			return null;
		}

		if ( false !== strpos( $query, 'information_schema.COLUMNS' ) ) {
			$rows = array();
			foreach ( $this->tables as $table_name => $table ) {
				if ( false === stripos( $query, "'" . $table_name . "'" ) ) {
					continue;
				}
				foreach ( $table['columns'] as $column_name => $kind ) {
					$is_integer = 'int' === $kind || 'auto' === $kind;
					$rows[]     = array(
						'table_name'     => $table_name,
						'column_name'    => $column_name,
						'character_set'  => $is_integer ? null : $kind,
						'collation_name' => $is_integer ? null : $kind . '_general_ci',
						'data_type'      => $is_integer ? 'bigint' : 'varchar',
						'column_type'    => $is_integer ? 'bigint unsigned' : 'varchar(191)',
						'max_length'     => $is_integer ? null : '191',
						'extra'          => 'auto' === $kind ? 'auto_increment' : '',
					);
				}
			}
			return $rows;
		}
		if ( 0 === strpos( $query, 'SHOW KEYS FROM ' ) ) {
			$table = $this->table_in( $query );
			$rows  = array();
			foreach ( null === $table ? array() : $table['primary_key'] as $position => $column_name ) {
				$rows[] = array(
					'Key_name'     => 'PRIMARY',
					'Non_unique'   => '0',
					'Seq_in_index' => (string) ( $position + 1 ),
					'Column_name'  => $column_name,
					'Sub_part'     => null,
				);
			}
			return $rows;
		}
		if ( 0 === strpos( $query, 'SHOW CREATE TABLE ' ) ) {
			return array( array( 'Create Table' => 'CREATE TABLE `fake` (`id` int)' ) );
		}
		if ( false !== strpos( $query, 'information_schema.TRIGGERS' ) || false !== strpos( $query, 'information_schema.REFERENTIAL_CONSTRAINTS' ) ) {
			$rows = array();
			foreach ( $this->tables as $table_name => $table ) {
				if ( false === strpos( $query, "'" . $table_name . "'" ) ) {
					continue;
				}
				if ( false !== strpos( $query, 'TRIGGERS' ) ) {
					foreach ( $table['triggers'] as $event ) {
						$rows[] = array(
							'table_name' => $table_name,
							'event'      => $event,
						);
					}
				} else {
					foreach ( $table['cascades'] as $event ) {
						$rows[] = array(
							'table_name'  => $table_name,
							'update_rule' => 'UPDATE' === $event ? 'CASCADE' : 'RESTRICT',
							'delete_rule' => 'DELETE' === $event ? 'CASCADE' : 'RESTRICT',
						);
					}
				}
			}
			return $rows;
		}
		if ( 0 === strpos( $query, 'SELECT ' ) ) {
			return $this->rows_by_key( $query );
		}
		return array();
	}

	/**
	 * Rows of a table with a single-column integer key: a key page after
	 * `key > n`, or the rows whose keys are listed in `key IN (...)`, at most
	 * 500. The statement's WHERE is not evaluated, so a key page holds every
	 * row of the table.
	 */
	private function rows_by_key( $query ) {
		$table = $this->table_in( $query );
		if ( null === $table ) {
			return array();
		}
		$key_column = $table['primary_key'][0];
		$quoted_key = '`' . $key_column . '`';
		$listed     = null;
		if ( preg_match( '/' . preg_quote( $quoted_key, '/' ) . ' IN \(([-0-9, ]*)\)/', $query, $in_list ) ) {
			$listed = array_map( 'trim', explode( ',', $in_list[1] ) );
		}
		$after = preg_match( '/' . preg_quote( $quoted_key, '/' ) . ' > (-?[0-9]+)/', $query, $after_key ) ? (int) $after_key[1] : null;

		$rows = array();
		foreach ( $table['rows'] as $row ) {
			$key = (int) $row[ $key_column ];
			if ( null !== $listed && ! in_array( (string) $key, $listed, true ) ) {
				continue;
			}
			if ( null === $listed && null !== $after && $key <= $after ) {
				continue;
			}
			if ( false !== strpos( $query, 'undo_command_row_bytes' ) ) {
				$row['undo_command_row_bytes'] = (string) strlen( implode( '', $row ) );
				if ( isset( $row['option_name'] ) ) {
					$row['undo_command_option_name'] = $row['option_name'];
				}
			}
			$rows[] = $row;
			if ( 500 === count( $rows ) ) {
				break;
			}
		}
		return $rows;
	}

	private function table_in( $query ) {
		foreach ( $this->tables as $table_name => $table ) {
			if ( false !== strpos( $query, '`' . $table_name . '`' ) ) {
				return $table;
			}
		}
		return null;
	}

	/**
	 * Applies an `incompatible_sql_modes` callback from inside this object, as wpdb::set_sql_mode() does.
	 */
	public function apply_incompatible_sql_modes( callable $callback, array $modes ) {
		return call_user_func( $callback, $modes );
	}

	public function queries_starting_with( $prefix ) {
		return array_values(
			array_filter(
				$this->queries,
				static function ( $query ) use ( $prefix ) {
					return 0 === stripos( $query, $prefix );
				}
			)
		);
	}

	private function run( $query ) {
		if ( null !== $this->query_filter ) {
			$query = call_user_func( $this->query_filter, $query );
		}
		$this->flush();
		$this->last_query = $query;
		$this->queries[]  = $query;
		// The server side of SET autocommit, which the session query reads back.
		if ( preg_match( '/^\s*SET\s+(?:SESSION\s+)?autocommit\s*=\s*(\w+)/i', $query, $autocommit ) ) {
			$this->session['autocommit'] = in_array( strtoupper( $autocommit[1] ), array( '1', 'ON' ), true ) ? '1' : '0';
		}
		if ( null === $this->failure ) {
			return true;
		}
		$failure = call_user_func( $this->failure, $query );
		if ( $failure instanceof \Throwable ) {
			throw $failure;
		}
		if ( is_string( $failure ) ) {
			$this->last_error = $failure;
			return false;
		}
		return true;
	}
}
