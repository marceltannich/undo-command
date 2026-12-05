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
	);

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
		return null;
	}

	public function get_var( $query ) {
		if ( ! $this->run( $query ) ) {
			return null;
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
		return 0;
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
