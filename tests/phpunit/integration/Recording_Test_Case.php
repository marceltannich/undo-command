<?php

namespace Tannich\Undo_Command\Tests\Integration;

use Tannich\Undo_Command\Undo_Command;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Journal_Schema;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Recording_Limits;
use Tannich\Undo_Command\Row_Image;
use Tannich\Undo_Command\Statement;
use WP_UnitTestCase;

/**
 * Shared setup for the tests of row recording against the real wpdb.
 *
 * set_up() commits the WordPress test case's transaction and turns autocommit on, so that a second connection shows
 * what is really committed. Test tables are created per test with the
 * prefix `{prefix}undo_t_` and dropped in tear_down(), with the journal.
 */
abstract class Recording_Test_Case extends WP_UnitTestCase {

	protected $output = array();

	protected $recorders = array();

	protected $added_filters = array();

	protected $test_tables = array();

	protected $other_databases = array();

	private $session_before;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		// WP_CLI::do_hook() describes callbacks through this file's helpers.
		require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
	}

	public function set_up() {
		parent::set_up();
		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		self::forget_passed_bypass_hooks();
		$this->session_before = $wpdb->get_row( 'SELECT @@SESSION.sql_mode AS sql_mode', ARRAY_A );
		( new Journal_Schema( $wpdb ) )->install();
		$this->output = array();
	}

	public function tear_down() {
		global $wpdb;

		foreach ( $this->added_filters as $filter ) {
			remove_filter( 'query', $filter, PHP_INT_MAX );
			remove_filter( 'query', $filter, 10 );
		}
		$this->added_filters = array();
		foreach ( $this->recorders as $recorder ) {
			$recorder->close();
			remove_filter( 'query', array( $recorder, 'filter_query' ), PHP_INT_MAX );
			remove_filter( 'incompatible_sql_modes', array( $recorder, 'mark_session_stale' ), PHP_INT_MAX );
			remove_all_actions( 'add_option_cron' );
			remove_all_actions( 'update_option_cron' );
		}
		$this->recorders = array();

		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		$wpdb->select( DB_NAME );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $this->session_before['sql_mode'] ) );
		$wpdb->set_charset( $wpdb->dbh );
		wp_cache_delete( Undo_Command::ENABLED_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		$journal = new Journal( $wpdb );
		$tables  = array_merge( array_reverse( $this->test_tables ), array( $journal->entries_table(), $journal->rows_table() ) );
		foreach ( $tables as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Statement::quote_identifier( $table_name ) );
		}
		$this->test_tables = array();
		foreach ( $this->other_databases as $database_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
			$wpdb->query( 'DROP DATABASE IF EXISTS ' . Statement::quote_identifier( $database_name ) );
		}
		$this->other_databases = array();
		parent::tear_down();
	}

	/**
	 * WP-CLI calls a hook added after it fired at once. Another test fires
	 * `before_invoke:db query`; without this, every later recorder here would
	 * get `bypass_command` when it attaches.
	 */
	private static function forget_passed_bypass_hooks() {
		$hooks_passed = new \ReflectionProperty( \WP_CLI::class, 'hooks_passed' );
		if ( PHP_VERSION_ID < 80100 ) {
			$hooks_passed->setAccessible( true );
		}
		$passed = $hooks_passed->getValue();
		foreach ( array_keys( $passed ) as $hook_name ) {
			if ( 0 === strpos( $hook_name, 'before_invoke:db ' ) ) {
				unset( $passed[ $hook_name ] );
			}
		}
		$hooks_passed->setValue( null, $passed );
	}

	protected function stop_recorder( $recorder ) {
		$recorder->close();
		remove_filter( 'query', array( $recorder, 'filter_query' ), PHP_INT_MAX );
	}

	protected function collector() {
		return function ( $kind, $message ) {
			$this->output[] = array( $kind, $message );
		};
	}

	protected function output_of_kind( $kind ) {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( $kind === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	protected function started_recorder( $limits = null, $command_line = 'eval ***' ) {
		global $wpdb;

		$recorder = new Recorder( $wpdb, new Journal( $wpdb ), $this->collector(), $limits );
		$recorder->begin( $command_line );
		$recorder->attach();
		$this->recorders[] = $recorder;

		return $recorder;
	}

	protected function small_size_limit( $bytes ) {
		return new Recording_Limits( $bytes );
	}

	/**
	 * Creates a test table `{prefix}undo_t_<suffix>` and returns its name.
	 */
	protected function create_table( $suffix, $definition, $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' ) {
		global $wpdb;

		$table_name          = $wpdb->prefix . 'undo_t_' . $suffix;
		$this->test_tables[] = $table_name;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test fixture.
		$this->assertNotFalse( $wpdb->query( 'CREATE TABLE ' . Statement::quote_identifier( $table_name ) . ' (' . $definition . ') ' . $options ), $wpdb->last_error );

		return $table_name;
	}

	/**
	 * A table `(id int primary key, v varchar(64))` with ids 1 to $count and v = 'value <id>'.
	 */
	protected function create_numbered_table( $suffix, $count ) {
		global $wpdb;

		$table_name = $this->create_table( $suffix, 'id int unsigned NOT NULL, v varchar(64) NULL, PRIMARY KEY (id)' );
		for ( $first = 1; $first <= $count; $first += 500 ) {
			$values = array();
			$last   = min( $count, $first + 499 );
			for ( $id = $first; $id <= $last; ++$id ) {
				$values[] = sprintf( "(%d, 'value %d')", $id, $id );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test fixture of integers.
			$this->assertNotFalse( $wpdb->query( 'INSERT INTO ' . $table_name . ' (id, v) VALUES ' . implode( ', ', $values ) ) );
		}

		return $table_name;
	}

	protected function rows_of( $table_name, $order = 'id' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test helper; identifiers quoted.
		return $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( $table_name ) . ' ORDER BY ' . $order, ARRAY_A );
	}

	protected function entries() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		return $wpdb->get_results( 'SELECT * FROM ' . Statement::quote_identifier( ( new Journal( $wpdb ) )->entries_table() ) . ' ORDER BY id', ARRAY_A );
	}

	protected function only_entry() {
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		return $entries[0];
	}

	/**
	 * The journal rows of an entry in sequence order, decoded.
	 */
	protected function journal_rows( $entry_id ) {
		global $wpdb;

		$journal = new Journal( $wpdb );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		$query = $wpdb->prepare( 'SELECT seq, table_name, pk_json, operation, before_data, after_hash FROM ' . Statement::quote_identifier( $journal->rows_table() ) . ' WHERE entry_id = %d ORDER BY seq', (int) $entry_id );
		$rows  = array();
		// With the marker of the package's own queries, as a journal read carries it.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		foreach ( $wpdb->get_results( $query . Journal::QUERY_MARKER, ARRAY_A ) as $row ) {
			$rows[] = array(
				'seq'         => (int) $row['seq'],
				'table_name'  => (string) $row['table_name'],
				'pk_json'     => (string) $row['pk_json'],
				'operation'   => (string) $row['operation'],
				'before_data' => $row['before_data'],
				'before'      => null === $row['before_data'] ? null : Row_Image::decode_before_data( (string) $row['before_data'] ),
				'after_hash'  => $row['after_hash'],
			);
		}
		$this->assertSame( '', $wpdb->last_error );
		return $rows;
	}

	protected function reasons_of( $entry ) {
		return null === $entry['partial_reasons'] ? array() : json_decode( $entry['partial_reasons'], true );
	}

	/**
	 * Adds a `query` filter that runs after the recorder's, before the statement is sent.
	 */
	protected function add_filter_after_the_recorder( $filter ) {
		add_filter( 'query', $filter, PHP_INT_MAX );
		$this->added_filters[] = $filter;
	}

	/**
	 * Adds a `query` filter that sees every query before the recorder, package queries included.
	 */
	protected function add_probe( $filter ) {
		add_filter( 'query', $filter, 10 );
		$this->added_filters[] = $filter;
	}

	/**
	 * A second connection, which sees only what is committed.
	 */
	protected function second_connection( $database_name = DB_NAME ) {
		$host   = DB_HOST;
		$port   = null;
		$socket = null;
		if ( preg_match( '/^(.*):(\d+)$/', $host, $matches ) ) {
			$host = $matches[1];
			$port = (int) $matches[2];
		} elseif ( preg_match( '/^(.*):(\/.+)$/', $host, $matches ) ) {
			$host   = $matches[1];
			$socket = $matches[2];
		}
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Needs a connection that is not wpdb's.
		$connection = new \mysqli( $host, DB_USER, DB_PASSWORD, $database_name, $port, $socket );
		$this->assertSame( 0, $connection->connect_errno, (string) $connection->connect_error );
		$connection->set_charset( 'utf8mb4' );
		return $connection;
	}

	protected function create_other_database() {
		global $wpdb;

		$database_name           = DB_NAME . '_other';
		$this->other_databases[] = $database_name;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		$wpdb->query( 'DROP DATABASE IF EXISTS ' . Statement::quote_identifier( $database_name ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted by the helper.
		$this->assertNotFalse( $wpdb->query( 'CREATE DATABASE ' . Statement::quote_identifier( $database_name ) ) );
		return $database_name;
	}

	protected static function is_mariadb() {
		global $wpdb;

		return false !== stripos( (string) $wpdb->db_server_info(), 'MariaDB' );
	}
}
