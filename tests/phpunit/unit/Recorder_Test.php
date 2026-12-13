<?php

namespace Tannich\Undo_Command\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use Tannich\Undo_Command\Excluded_Writes;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Recorder;
use Tannich\Undo_Command\Run_Checks;
use Tannich\Undo_Command\Session;
use Tannich\Undo_Command\Statement;
use Tannich\Undo_Command\Statement_Router;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The recorder's decisions without WordPress: the checks on every run, the
 * session check, exclusions, reasons, journal writes and their timing, and
 * the output. The fake database logs every query and sends it through the
 * recorder's filter first, as wpdb does.
 */
final class Recorder_Test extends TestCase {

	const UPDATE_BLOGNAME = "UPDATE `wp_options` SET `option_value` = 'Example' WHERE `option_name` = 'blogname'";
	// A write this version never records row by row, so it always gives unsupported_statement.
	const WRITE_WITH_REASON = "REPLACE INTO `wp_options` (`option_name`, `option_value`) VALUES ('blogname', 'Example')";
	const UPDATE_TRANSIENT  = "UPDATE `wp_options` SET `option_value` = '1', `autoload` = 'off' WHERE `option_name` = '_transient_doing_cron'";
	const SELECT_OPTION     = "SELECT option_value FROM wp_options WHERE option_name = 'siteurl' LIMIT 1";
	const DEFAULT_SQL_MODE  = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
	const MULTISITE_REFUSAL = 'wp undo does not support multisite yet. Nothing was changed.';

	private $database;

	private $output;

	private $recorder;

	public function set_up() {
		parent::set_up();
		$this->database = new Fake_Database();
		$this->output   = array();
		$this->recorder = new Recorder(
			$this->database,
			new Journal( $this->database ),
			function ( $kind, $message ) {
				$this->output[] = array( $kind, $message );
			}
		);
		$this->recorder->begin( 'option update blogname Example' );
		$this->database->query_filter = array( $this->recorder, 'filter_query' );
	}

	private function run_statements( array $statements ) {
		foreach ( $statements as $statement ) {
			$this->database->query( $statement );
		}
	}

	private function output_of_kind( $kind ) {
		$messages = array();
		foreach ( $this->output as $line ) {
			if ( $kind === $line[0] ) {
				$messages[] = $line[1];
			}
		}
		return $messages;
	}

	private function journal_writes() {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return false !== strpos( $query, 'undo_entries' ) && 0 !== stripos( $query, 'SELECT' );
				}
			)
		);
	}

	private function session_query_count() {
		return count(
			array_filter(
				$this->database->queries,
				static function ( $query ) {
					return false !== strpos( $query, '@@SESSION.sql_mode' );
				}
			)
		);
	}

	// Checks on every run.

	private static function refusal_never_asked() {
		return static function () {
			throw new \LogicException( 'The refusal check must not run when an earlier check already decided.' );
		};
	}

	private static function no_refusal() {
		return static function () {
			return '';
		};
	}

	public function data_option_values_that_are_not_exactly_one() {
		return array(
			'missing'        => array( false ),
			'empty'          => array( '' ),
			'zero'           => array( '0' ),
			'yes'            => array( 'yes' ),
			'integer'        => array( 1 ),
			'one with space' => array( '1 ' ),
		);
	}

	/**
	 * @dataProvider data_option_values_that_are_not_exactly_one
	 */
	public function test_recording_starts_only_when_the_option_holds_exactly_one( $option_value ) {
		$decision = Run_Checks::decide( $option_value, false, null, array( 'option', 'update', 'blogname', 'x' ), self::refusal_never_asked() );

		$this->assertFalse( $decision['record'] );
		$this->assertSame( '', $decision['warning'] );
	}

	public function test_recording_starts_when_every_check_passes() {
		$decision = Run_Checks::decide( '1', false, null, array( 'option', 'update', 'blogname', 'x' ), self::no_refusal() );

		$this->assertTrue( $decision['record'] );
		$this->assertSame( '', $decision['warning'] );
	}

	public function test_wp_cli_undo_zero_in_the_environment_skips_recording() {
		$decision = Run_Checks::decide( '1', '0', null, array( 'post', 'delete', '1' ), self::refusal_never_asked() );

		$this->assertFalse( $decision['record'] );
		$this->assertSame( '', $decision['warning'] );
	}

	public function data_config_values_that_skip_recording() {
		return array(
			'integer zero from YAML' => array( 0 ),
			'string zero'            => array( '0' ),
		);
	}

	/**
	 * @dataProvider data_config_values_that_skip_recording
	 */
	public function test_wp_cli_undo_zero_in_the_wp_cli_yml_env_section_skips_recording( $config_value ) {
		$decision = Run_Checks::decide( '1', false, $config_value, array( 'post', 'delete', '1' ), self::refusal_never_asked() );

		$this->assertFalse( $decision['record'] );
	}

	public function test_the_environment_wins_over_the_config_file_as_for_wp_cli_autocorrect() {
		$decision = Run_Checks::decide( '1', '1', 0, array( 'post', 'delete', '1' ), self::no_refusal() );

		$this->assertTrue( $decision['record'] );
	}

	public function test_other_values_of_wp_cli_undo_do_not_skip_recording() {
		$this->assertTrue( Run_Checks::decide( '1', '1', null, array( 'post', 'delete', '1' ), self::no_refusal() )['record'] );
		$this->assertTrue( Run_Checks::decide( '1', '', null, array( 'post', 'delete', '1' ), self::no_refusal() )['record'] );
		$this->assertTrue( Run_Checks::decide( '1', false, 'yes', array( 'post', 'delete', '1' ), self::no_refusal() )['record'] );
	}

	public function data_commands_that_are_not_recorded() {
		return array(
			'enable'      => array( array( 'undo', 'enable' ) ),
			'disable'     => array( array( 'undo', 'disable' ) ),
			'list'        => array( array( 'undo', 'list' ) ),
			'show'        => array( array( 'undo', 'show', 'last' ) ),
			'revert'      => array( array( 'undo', 'revert', '17' ) ),
			'last'        => array( array( 'undo', 'last' ) ),
			'unknown sub' => array( array( 'undo', 'redo' ) ),
		);
	}

	/**
	 * @dataProvider data_commands_that_are_not_recorded
	 */
	public function test_wp_undo_subcommands_are_not_recorded( $arguments ) {
		$decision = Run_Checks::decide( '1', false, null, $arguments, self::refusal_never_asked() );

		$this->assertFalse( $decision['record'] );
		$this->assertSame( '', $decision['warning'] );
	}

	public function test_undo_without_a_subcommand_and_undo_as_an_argument_are_recorded() {
		$this->assertTrue( Run_Checks::decide( '1', false, null, array( 'undo' ), self::no_refusal() )['record'] );
		$this->assertTrue( Run_Checks::decide( '1', false, null, array( 'option', 'update', 'undo', 'enable' ), self::no_refusal() )['record'] );
	}

	public function test_a_refusal_prints_the_enable_refusal_text_and_records_nothing() {
		$decision = Run_Checks::decide(
			'1',
			false,
			null,
			array( 'post', 'list' ),
			static function () {
				return self::MULTISITE_REFUSAL;
			}
		);

		$this->assertFalse( $decision['record'] );
		$this->assertSame( 'wp undo does not support multisite yet. This command is not recorded.', $decision['warning'] );
	}

	public function test_the_refusal_check_runs_after_wp_cli_undo_so_a_skipped_command_prints_nothing() {
		$decision = Run_Checks::decide( '1', '0', null, array( 'post', 'list' ), self::refusal_never_asked() );

		$this->assertSame( '', $decision['warning'] );
	}

	// Session check.

	public function data_refused_sessions() {
		return array(
			'NO_BACKSLASH_ESCAPES'   => array( 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'utf8mb4', 'utf8mb4', array( Recorder::REASON_SQL_MODE ) ),
			'ANSI_QUOTES'            => array( 'ANSI_QUOTES', 'utf8mb4', 'utf8mb4', array( Recorder::REASON_SQL_MODE ) ),
			'ANSI includes quotes'   => array( 'REAL_AS_FLOAT,PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ONLY_FULL_GROUP_BY,ANSI', 'utf8mb4', 'utf8mb4', array( Recorder::REASON_SQL_MODE ) ),
			'MariaDB ORACLE'         => array( 'PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ORACLE,NO_KEY_OPTIONS,NO_TABLE_OPTIONS,NO_FIELD_OPTIONS,NO_AUTO_CREATE_USER,SIMULTANEOUS_ASSIGNMENT', 'utf8mb4', 'utf8mb4', array( Recorder::REASON_SQL_MODE ) ),
			'lower case mode'        => array( 'ansi_quotes', 'utf8mb4', 'utf8mb4', array( Recorder::REASON_SQL_MODE ) ),
			'gbk client'             => array( self::DEFAULT_SQL_MODE, 'gbk', 'utf8mb4', array( Recorder::REASON_CHARSET ) ),
			'sjis connection'        => array( self::DEFAULT_SQL_MODE, 'utf8mb4', 'sjis', array( Recorder::REASON_CHARSET ) ),
			'big5 both'              => array( self::DEFAULT_SQL_MODE, 'big5', 'big5', array( Recorder::REASON_CHARSET ) ),
			'mode and character set' => array( 'ANSI_QUOTES', 'gbk', 'gbk', array( Recorder::REASON_SQL_MODE, Recorder::REASON_CHARSET ) ),
		);
	}

	/**
	 * @dataProvider data_refused_sessions
	 */
	public function test_refused_sql_modes_and_character_sets_give_their_reason( $sql_mode, $client_charset, $connection_charset, $expected_reasons ) {
		$this->assertSame( $expected_reasons, Session::reasons_of( $sql_mode, $client_charset, $connection_charset ) );
	}

	public function data_accepted_sessions() {
		return array(
			'default MySQL 8 mode' => array( self::DEFAULT_SQL_MODE, 'utf8mb4', 'utf8mb4' ),
			'empty mode'           => array( '', 'utf8mb4', 'utf8mb4' ),
			'utf8mb3'              => array( '', 'utf8mb3', 'utf8mb3' ),
			'utf8'                 => array( '', 'utf8', 'utf8' ),
			'latin1'               => array( '', 'latin1', 'latin1' ),
			'ascii'                => array( '', 'ascii', 'ascii' ),
			'mixed accepted sets'  => array( 'TRADITIONAL', 'utf8mb4', 'latin1' ),
			'mode name containing a refused name as a part' => array( 'NO_ANSI_QUOTES_X', 'utf8mb4', 'utf8mb4' ),
		);
	}

	/**
	 * @dataProvider data_accepted_sessions
	 */
	public function test_accepted_sessions_give_no_reason( $sql_mode, $client_charset, $connection_charset ) {
		$this->assertSame( array(), Session::reasons_of( $sql_mode, $client_charset, $connection_charset ) );
	}

	// Exclusions by statement.

	private static function exclusion_of( $sql, $lower_case_table_names = 0, $options_table = 'wp_options' ) {
		return Excluded_Writes::of_statement( Statement::parse( $sql ), $options_table, array( 'wp_undo_entries', 'wp_undo_rows' ), $lower_case_table_names );
	}

	public function data_excluded_statements() {
		return array(
			'update of the journal'            => array( "UPDATE wp_undo_entries SET status = 'partial' WHERE id = 1", 'journal table' ),
			'delete from the journal rows'     => array( 'DELETE FROM `wp_undo_rows` WHERE entry_id = 3', 'journal table' ),
			'insert into the journal'          => array( "INSERT INTO wp_undo_entries (command, started_at, status) VALUES ('x', '2026-01-01 00:00:00', 'recording')", 'journal table' ),
			'wpdb update of a transient'       => array( self::UPDATE_TRANSIENT, 'transient' ),
			'wpdb delete of a transient'       => array( "DELETE FROM `wp_options` WHERE `option_name` = '_transient_timeout_feed_1'", 'transient' ),
			'delete of a site transient'       => array( "DELETE FROM wp_options WHERE option_name = '_site_transient_update_core'", 'transient' ),
			'double quoted name'               => array( 'DELETE FROM wp_options WHERE option_name="_transient_x"', 'transient' ),
			'upper case column name'           => array( "DELETE FROM wp_options WHERE OPTION_NAME = '_transient_x'", 'transient' ),
			'add_option upsert of a transient' => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_doing_cron', '1764000000.1234', 'on') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", 'transient' ),
			'plain insert of a transient'      => array( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_x', 'y', 'no')", 'transient' ),
			'update of the package option'     => array( "UPDATE `wp_options` SET `option_value` = '1' WHERE `option_name` = 'undo_command_enabled'", 'option undo_command_enabled' ),
			'delete of the package option'     => array( "DELETE FROM `wp_options` WHERE `option_name` = 'undo_command_enabled'", 'option undo_command_enabled' ),
			'insert of the package option'     => array( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('undo_command_enabled', '1', 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", 'option undo_command_enabled' ),
			'update with limit of a transient' => array( "UPDATE wp_options SET option_value = '2' WHERE option_name = '_transient_x' LIMIT 1", 'transient' ),
		);
	}

	/**
	 * @dataProvider data_excluded_statements
	 */
	public function test_statement_is_excluded( $sql, $expected_exclusion ) {
		$this->assertSame( $expected_exclusion, self::exclusion_of( $sql ) );
	}

	public function data_near_misses_that_are_not_excluded() {
		return array(
			'LIKE'                             => array( "DELETE FROM wp_options WHERE option_name LIKE '_transient_%'" ),
			'OR'                               => array( "DELETE FROM wp_options WHERE option_name = '_transient_a' OR option_name = 'blogname'" ),
			'AND'                              => array( "DELETE FROM wp_options WHERE option_name = '_transient_a' AND autoload = 'on'" ),
			'parentheses'                      => array( "DELETE FROM wp_options WHERE (option_name = '_transient_a')" ),
			'comparison other than equality'   => array( "DELETE FROM wp_options WHERE option_name >= '_transient_a'" ),
			'IN list'                          => array( "DELETE FROM wp_options WHERE option_name IN ('_transient_a', 'blogname')" ),
			'literal first'                    => array( "DELETE FROM wp_options WHERE '_transient_a' = option_name" ),
			'qualified column'                 => array( "DELETE FROM wp_options WHERE wp_options.option_name = '_transient_a'" ),
			'comment inside the condition'     => array( "DELETE FROM wp_options WHERE option_name /* x */ = '_transient_a'" ),
			'escaped quote in the name'        => array( "DELETE FROM wp_options WHERE option_name = '_transient_a\\' OR \\'1'" ),
			'backslash in the name'            => array( "DELETE FROM wp_options WHERE option_name = '_transient_a\\\\'" ),
			'doubled quote in the name'        => array( "DELETE FROM wp_options WHERE option_name = '_transient_a'' OR ''1'" ),
			'adjacent strings'                 => array( "DELETE FROM wp_options WHERE option_name = '_transient_' 'a'" ),
			'COLLATE'                          => array( "DELETE FROM wp_options WHERE option_name = '_transient_a' COLLATE utf8mb4_bin" ),
			'prefix in the middle of the name' => array( "DELETE FROM wp_options WHERE option_name = 'x_transient_a'" ),
			'upper case prefix'                => array( "DELETE FROM wp_options WHERE option_name = '_TRANSIENT_a'" ),
			'other option'                     => array( "DELETE FROM wp_options WHERE option_name = 'blogname'" ),
			'option_id in the condition'       => array( 'DELETE FROM wp_options WHERE option_id = 5' ),
			'update renames the option'        => array( "UPDATE wp_options SET option_name = 'blogname' WHERE option_name = '_transient_a'" ),
			'update changes the option_id'     => array( "UPDATE wp_options SET option_id = 1 WHERE option_name = '_transient_a'" ),
			'no WHERE'                         => array( "UPDATE wp_options SET option_value = 'x'" ),
			'different table'                  => array( "DELETE FROM wp_postmeta WHERE option_name = '_transient_a'" ),
			'options table of another prefix'  => array( "DELETE FROM wp2_options WHERE option_name = '_transient_a'" ),
			'insert naming option_id'          => array( "INSERT INTO wp_options (option_id, option_name, option_value) VALUES (1, '_transient_a', 'x')" ),
			'insert without option_name'       => array( "INSERT INTO wp_options (option_value, autoload) VALUES ('_transient_a', 'no')" ),
			'insert of another option'         => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('blogname', '_transient_a')" ),
			'upsert that changes option_id'    => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('_transient_a', 'x') ON DUPLICATE KEY UPDATE option_id = 7" ),
			'package option in upper case'     => array( "DELETE FROM wp_options WHERE option_name = 'UNDO_COMMAND_ENABLED'" ),
			'schema change of the journal'     => array( 'DROP TABLE wp_undo_rows' ),
			'journal name in another case'     => array( 'DELETE FROM WP_UNDO_ROWS WHERE entry_id = 1' ),
			'journal name with a suffix'       => array( 'DELETE FROM wp_undo_rows2 WHERE entry_id = 1' ),
			'multi-table delete'               => array( "DELETE wp_options FROM wp_options JOIN wp_posts WHERE option_name = '_transient_a'" ),
		);
	}

	/**
	 * @dataProvider data_near_misses_that_are_not_excluded
	 */
	public function test_near_miss_is_not_excluded( $sql ) {
		$this->assertSame( '', self::exclusion_of( $sql ) );
	}

	public function test_table_names_are_compared_without_case_when_lower_case_table_names_is_set() {
		$this->assertSame( 'journal table', self::exclusion_of( 'DELETE FROM WP_UNDO_ROWS WHERE entry_id = 1', 1 ) );
		$this->assertSame( 'transient', self::exclusion_of( "DELETE FROM WP_Options WHERE option_name = '_transient_a'", 2 ) );
		$this->assertSame( '', self::exclusion_of( "DELETE FROM WP_Options WHERE option_name = '_transient_a'", 0 ) );
	}

	// Reasons per statement.

	public function data_statements_and_their_reasons() {
		return array(
			'insert with a call in its values'       => array( 'INSERT INTO wp_posts (post_title) VALUES (NOW())', array( Statement::REASON_UNSUPPORTED_STATEMENT ) ),
			'multi-row upsert'                       => array( "INSERT INTO wp_options (option_name, option_value) VALUES ('a', 'b'), ('c', 'd') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", array( Statement::REASON_UNSUPPORTED_STATEMENT ) ),
			'update with LIMIT keeps its own reason' => array( "UPDATE wp_posts SET post_status = 'draft' WHERE post_type = 'post' LIMIT 10", array( Statement::REASON_LIMIT ) ),
			'schema'                                 => array( 'ALTER TABLE wp_posts ADD x int', array( Statement::REASON_SCHEMA ) ),
			'transaction'                            => array( 'START TRANSACTION', array( Statement::REASON_TRANSACTION ) ),
			'other'                                  => array( 'SET NAMES gbk', array( Statement::REASON_UNSUPPORTED_STATEMENT ) ),
		);
	}

	/**
	 * @dataProvider data_statements_and_their_reasons
	 */
	public function test_every_statement_that_is_not_a_read_gives_at_least_one_reason( $sql, $expected_reasons ) {
		$this->assertSame( $expected_reasons, Statement_Router::statement_reasons( Statement::parse( $sql ) ) );
	}

	// The recorder against the fake database.

	public function test_a_read_only_command_sends_no_query_of_its_own_and_creates_no_entry() {
		$this->run_statements( array( self::SELECT_OPTION, 'SHOW TABLES' ) );
		$this->recorder->close();

		$this->assertSame( array( self::SELECT_OPTION, 'SHOW TABLES' ), $this->database->queries );
		$this->assertSame( array(), $this->output );
	}

	public function test_the_first_write_runs_one_session_query_and_one_table_query() {
		$this->run_statements( array( self::UPDATE_TRANSIENT, self::UPDATE_TRANSIENT ) );

		$this->assertSame( 1, $this->session_query_count() );
		$this->assertCount( 1, $this->database->queries_starting_with( 'SELECT TABLE_NAME FROM information_schema.TABLES' ) );
	}

	public function test_a_command_whose_only_writes_are_excluded_creates_no_entry_and_prints_nothing() {
		$this->run_statements( array( self::UPDATE_TRANSIENT, "DELETE FROM wp_options WHERE option_name = '_transient_timeout_x'" ) );
		$this->recorder->close();

		$this->assertSame( 2, $this->recorder->excluded_count() );
		$this->assertSame( array(), $this->journal_writes() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_the_entry_is_created_at_the_first_reason_and_closes_partial_when_a_write_gives_a_reason() {
		$this->run_statements( array( self::UPDATE_TRANSIENT, self::SELECT_OPTION ) );
		$this->assertSame( array(), $this->journal_writes() );

		$this->run_statements( array( self::WRITE_WITH_REASON ) );
		$writes = $this->journal_writes();
		$this->assertCount( 1, $writes );
		$this->assertStringStartsWith( 'INSERT INTO `wp_undo_entries`', $writes[0] );
		$this->assertStringContainsString( "'recording'", $writes[0] );
		$this->assertStringContainsString( "CONVERT(UNHEX('" . bin2hex( 'option update blogname Example' ) . "') USING utf8mb4)", $writes[0] );

		$this->recorder->close();

		$writes = $this->journal_writes();
		$this->assertCount( 2, $writes );
		$this->assertStringStartsWith( 'UPDATE `wp_undo_entries`', $writes[1] );
		$this->assertStringContainsString( "status = 'partial'", $writes[1] );
		$this->assertStringNotContainsString( "'ready'", implode( "\n", $writes ) );
		$this->assertStringContainsString( 'excluded_count = 1', $writes[1] );
		$this->assertSame( array( 'Recorded as undo entry 1 (partial: unsupported_statement).' ), $this->output_of_kind( 'log' ) );
	}

	public function test_reasons_are_stored_as_a_json_list_once_each_in_first_seen_order() {
		$this->run_statements(
			array(
				'ALTER TABLE wp_posts ADD x int',
				self::WRITE_WITH_REASON,
				'DROP TABLE wp_foo',
				"UPDATE wp_posts SET post_status = 'draft' WHERE ID = 1 LIMIT 1",
				self::WRITE_WITH_REASON,
			)
		);
		$this->recorder->close();

		$this->assertSame( array( 'schema', 'unsupported_statement', 'limit' ), $this->recorder->reasons() );
		$writes = $this->journal_writes();
		$this->assertStringContainsString( "partial_reasons = '[\\\"schema\\\",\\\"unsupported_statement\\\",\\\"limit\\\"]'", end( $writes ) );
		$this->assertSame( array( 'Recorded as undo entry 1 (partial: schema, unsupported_statement, limit).' ), $this->output_of_kind( 'log' ) );
	}

	public function test_a_reason_already_stored_writes_nothing_more_until_close() {
		$this->run_statements( array( self::WRITE_WITH_REASON, self::WRITE_WITH_REASON, 'DELETE FROM wp_posts WHERE ID = 2' ) );

		$this->assertCount( 1, $this->journal_writes() );
	}

	public function test_a_new_reason_is_written_while_the_command_runs() {
		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int' ) );

		$writes = $this->journal_writes();
		$this->assertCount( 2, $writes );
		$this->assertStringContainsString( 'partial_reasons = ', $writes[1] );
		$this->assertStringContainsString( 'schema', $writes[1] );
	}

	public function test_the_filter_returns_the_query_unchanged_and_marks_the_entry_when_the_recorder_throws() {
		$this->database->failure = static function ( $query ) {
			return false !== strpos( $query, '@@SESSION' ) ? new RuntimeException( 'Lost connection to server during query' ) : null;
		};

		$this->assertSame( self::WRITE_WITH_REASON, $this->recorder->filter_query( self::WRITE_WITH_REASON ) );
		$this->assertSame( 'DELETE FROM wp_posts WHERE ID = 1', $this->recorder->filter_query( 'DELETE FROM wp_posts WHERE ID = 1' ) );

		$this->assertSame( array( Recorder::REASON_RECORDING_ERROR ), $this->recorder->reasons() );
		$this->assertSame(
			array( 'wp undo stopped recording this command: Lost connection to server during query. The entry is marked partial.' ),
			$this->output_of_kind( 'warning' )
		);

		$this->recorder->close();
		$this->assertSame( array( 'Recorded as undo entry 1 (partial: recording_error).' ), $this->output_of_kind( 'log' ) );
	}

	public function test_the_filter_returns_the_query_unchanged_when_parsing_throws_an_error() {
		$this->database->failure = static function ( $query ) {
			return false !== strpos( $query, '@@SESSION' ) ? new \TypeError( 'Something unexpected' ) : null;
		};

		$this->assertSame( self::WRITE_WITH_REASON, $this->recorder->filter_query( self::WRITE_WITH_REASON ) );
		$this->assertContains( Recorder::REASON_RECORDING_ERROR, $this->recorder->reasons() );
	}

	public function test_an_identifier_the_helper_refuses_marks_the_entry_unsupported_and_stops_nothing() {
		$this->database->failure = static function ( $query ) {
			return false !== strpos( $query, '@@SESSION' ) ? new InvalidArgumentException( 'An identifier cannot be longer than 64 characters.' ) : null;
		};
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );
		$this->database->failure = null;
		$this->run_statements( array( 'ALTER TABLE wp_posts ADD x int' ) );

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Statement::REASON_SCHEMA ), $this->recorder->reasons() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	public function test_a_failed_entry_insert_prints_could_not_record_and_records_nothing_more() {
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT INTO `wp_undo_entries`' ) ? 'Table is full' : null;
		};

		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int' ) );
		$this->recorder->close();

		$this->assertSame( array( 'wp undo could not record this command: Table is full.' ), $this->output_of_kind( 'warning' ) );
		$this->assertCount( 1, $this->journal_writes() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
	}

	public function test_a_failed_reasons_update_marks_the_entry_with_recording_error_once() {
		$failed_once             = false;
		$this->database->failure = static function ( $query ) use ( &$failed_once ) {
			if ( ! $failed_once && 0 === strpos( $query, 'UPDATE `wp_undo_entries`' ) ) {
				$failed_once = true;
				return 'Lock wait timeout exceeded; try restarting transaction';
			}
			return null;
		};

		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int', 'DROP TABLE wp_foo' ) );
		$this->recorder->close();

		$this->assertSame(
			array( 'wp undo stopped recording this command: Lock wait timeout exceeded; try restarting transaction. The entry is marked partial.' ),
			$this->output_of_kind( 'warning' )
		);
		$this->assertSame( array( 'unsupported_statement', 'schema', 'recording_error' ), $this->recorder->reasons() );
		$writes = $this->journal_writes();
		$this->assertStringContainsString( 'recording_error', end( $writes ) );
	}

	public function test_a_missing_journal_table_warns_once_records_nothing_and_creates_nothing() {
		$this->database->existing_tables = array( 'wp_undo_entries' );

		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int', self::WRITE_WITH_REASON ) );
		$this->recorder->close();

		$this->assertSame(
			array( "Recording is on, but the journal table wp_undo_rows is missing. This command is not recorded. Run 'wp undo enable' to recreate it." ),
			$this->output_of_kind( 'warning' )
		);
		$this->assertSame( array(), $this->journal_writes() );
		$this->assertSame( array(), $this->database->queries_starting_with( 'CREATE' ) );
		$this->assertSame( 1, $this->session_query_count() );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
	}

	public function test_a_refused_sql_mode_makes_every_write_partial_and_excludes_nothing() {
		$this->database->session['sql_mode'] = 'ANSI_QUOTES';

		$this->run_statements( array( self::UPDATE_TRANSIENT, 'DELETE FROM wp_undo_rows WHERE entry_id = 1' ) );

		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $this->recorder->reasons() );
		$this->assertSame( 0, $this->recorder->excluded_count() );
	}

	public function test_a_refused_character_set_makes_every_write_partial() {
		$this->database->session['character_set_client'] = 'gbk';

		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( array( Recorder::REASON_CHARSET ), $this->recorder->reasons() );
	}

	public function test_the_session_is_read_again_after_a_statement_of_class_other_before_the_next_exclusion() {
		$this->run_statements( array( 'SET NAMES gbk' ) );
		$this->assertSame( 1, $this->session_query_count() );

		$this->database->session['character_set_client']     = 'gbk';
		$this->database->session['character_set_connection'] = 'gbk';
		$this->run_statements( array( self::SELECT_OPTION ) );
		$this->assertSame( 1, $this->session_query_count(), 'A read builds no query from statement text and needs no session check.' );

		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( 2, $this->session_query_count() );
		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Recorder::REASON_CHARSET ), $this->recorder->reasons() );
		$this->assertSame( 0, $this->recorder->excluded_count() );
	}

	public function test_the_session_is_not_read_again_after_writes_and_schema_changes() {
		$this->run_statements( array( self::UPDATE_BLOGNAME, 'ALTER TABLE wp_posts ADD x int', 'DELETE FROM wp_posts WHERE ID = 1', self::UPDATE_TRANSIENT ) );

		$this->assertSame( 1, $this->session_query_count() );
	}

	public function test_the_session_is_read_again_after_transaction_control_which_can_set_session_variables() {
		$this->run_statements( array( "SET autocommit = 1, sql_mode = 'NO_BACKSLASH_ESCAPES'" ) );
		$this->database->session['sql_mode'] = 'NO_BACKSLASH_ESCAPES';
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( 2, $this->session_query_count() );
		$this->assertSame( array( Statement::REASON_TRANSACTION, Recorder::REASON_SQL_MODE ), $this->recorder->reasons() );
		$this->assertSame( 0, $this->recorder->excluded_count() );
	}

	public function test_the_session_is_read_again_after_wpdb_set_sql_mode_which_passes_no_query_filter() {
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );
		// wpdb::set_sql_mode() applies the filter from inside the connection object.
		$this->assertSame( array( 'x' ), $this->database->apply_incompatible_sql_modes( array( $this->recorder, 'mark_session_stale' ), array( 'x' ) ) );
		$this->database->session['sql_mode'] = 'NO_BACKSLASH_ESCAPES';
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( 2, $this->session_query_count() );
		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $this->recorder->reasons() );
	}

	public function test_a_session_that_is_accepted_again_allows_exclusions_again() {
		$this->database->session['sql_mode'] = 'ANSI_QUOTES';
		$this->run_statements( array( "SET SESSION sql_mode = 'TRADITIONAL'" ) );
		$this->database->session['sql_mode'] = 'TRADITIONAL';
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( 1, $this->recorder->excluded_count() );
		$this->assertSame( array( Recorder::REASON_SQL_MODE ), $this->recorder->reasons() );
	}

	public function test_journal_writes_wait_while_a_transaction_is_open_and_follow_the_closing_statement() {
		$this->run_statements( array( 'START TRANSACTION' ) );
		$this->assertCount( 1, $this->journal_writes(), 'The entry is created before START TRANSACTION runs.' );

		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int', 'COMMIT' ) );
		$this->assertCount( 1, $this->journal_writes(), 'Nothing is written while the transaction is open, also not before COMMIT ran.' );

		$this->run_statements( array( self::SELECT_OPTION ) );
		$writes = $this->journal_writes();
		$this->assertCount( 2, $writes );
		$this->assertStringContainsString( '[\\"transaction\\",\\"unsupported_statement\\",\\"schema\\"]', $writes[1] );
	}

	public function test_set_autocommit_zero_holds_journal_writes_like_start_transaction() {
		$this->run_statements( array( 'SET autocommit = 0', self::WRITE_WITH_REASON, self::SELECT_OPTION ) );

		$this->assertCount( 1, $this->journal_writes() );
	}

	public function test_the_closer_rolls_back_an_open_transaction_then_writes_the_entry_and_commits() {
		$this->run_statements( array( 'START TRANSACTION', self::WRITE_WITH_REASON ) );
		$queries_before_close = count( $this->database->queries );

		$this->recorder->close();

		$after_close = array_slice( $this->database->queries, $queries_before_close );
		$this->assertStringStartsWith( 'ROLLBACK', $after_close[0] );
		$this->assertStringStartsWith( 'UPDATE `wp_undo_entries`', $after_close[1] );
		$this->assertStringContainsString( '[\\"transaction\\",\\"unsupported_statement\\"]', $after_close[1] );
		$this->assertStringStartsWith( 'COMMIT', $after_close[2] );
		$this->assertCount( 3, $after_close );
	}

	public function test_the_closer_sends_no_rollback_when_the_transaction_was_closed() {
		$this->run_statements( array( 'START TRANSACTION', self::WRITE_WITH_REASON, 'COMMIT' ) );
		$this->recorder->close();

		$this->assertSame( array(), $this->database->queries_starting_with( 'ROLLBACK' ) );
	}

	public function test_a_package_query_that_passes_the_filter_again_is_not_looked_at() {
		$this->run_statements( array( self::WRITE_WITH_REASON, 'ALTER TABLE wp_posts ADD x int' ) );
		$this->recorder->close();

		$this->assertCount( 2, $this->output_of_kind( 'debug' ) );
		$this->assertSame( 0, $this->recorder->excluded_count(), 'The journal writes would count as excluded if the filter looked at them.' );
	}

	public function test_debug_lines_name_class_table_and_decision_but_never_statement_text_or_values() {
		$secret = 'sk-live-0123456789';
		$this->run_statements(
			array(
				"UPDATE `wp_options` SET `option_value` = '{$secret}' WHERE `option_name` = 'my_api_key'",
				"UPDATE `wp_options` SET `option_value` = '{$secret}' WHERE `option_name` = '_transient_{$secret}'",
				"DELETE FROM wp_postmeta WHERE meta_value = '{$secret}' LIMIT 1",
			)
		);

		$debug = $this->output_of_kind( 'debug' );
		$this->assertSame(
			array(
				'update on wp_options: 1 row read, 1 recorded, 0 excluded, 0 recorded before.',
				'update on wp_options: excluded (transient).',
				'delete on wp_postmeta: partial (limit).',
			),
			$debug
		);
		$this->assertStringNotContainsString( $secret, implode( "\n", $debug ) );
		$this->assertStringNotContainsString( 'my_api_key', implode( "\n", $debug ) );
	}

	public function test_bypass_command_marks_the_entry_partial_and_prints_nothing() {
		$this->recorder->mark_bypass_command();

		$this->assertSame( array( Recorder::REASON_BYPASS_COMMAND ), $this->recorder->reasons() );
		$this->assertCount( 1, $this->journal_writes() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
	}

	public function test_bypass_command_after_close_changes_nothing() {
		$this->recorder->close();
		$this->recorder->mark_bypass_command();

		$this->assertSame( array(), $this->recorder->reasons() );
		$this->assertSame( array(), $this->database->queries );
	}

	public function test_a_write_after_close_marks_the_entry_partial_with_recording_error() {
		$this->recorder->close();
		$this->assertSame( array(), $this->journal_writes() );

		$this->run_statements( array( self::UPDATE_BLOGNAME ) );

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Recorder::REASON_RECORDING_ERROR ), $this->recorder->reasons() );
		$writes = $this->journal_writes();
		$this->assertCount( 2, $writes );
		$this->assertStringContainsString( "status = 'partial'", $writes[1] );
		$this->assertStringContainsString( 'recording_error', $writes[1] );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
		$this->assertContains( 'update on wp_options: ran after the entry was closed: partial (recording_error).', $this->output_of_kind( 'debug' ) );
	}

	public function test_a_read_or_an_excluded_write_after_close_changes_nothing() {
		$this->recorder->close();
		$this->run_statements( array( self::SELECT_OPTION, self::UPDATE_TRANSIENT ) );

		$this->assertSame( array(), $this->recorder->reasons() );
		$this->assertSame( array(), $this->journal_writes() );
		$this->assertSame( array(), $this->output_of_kind( 'warning' ) );
	}

	// Transactions the recorder cannot follow by class, and autocommit.

	public function test_commit_does_not_end_the_wait_while_autocommit_is_off() {
		$this->run_statements( array( 'SET autocommit = 0', self::WRITE_WITH_REASON, 'COMMIT', 'ALTER TABLE wp_posts ADD x int', self::SELECT_OPTION ) );

		$this->assertCount( 1, $this->journal_writes(), 'Autocommit is still off after COMMIT: the next statement starts a new transaction.' );
	}

	public function test_set_autocommit_one_ends_the_wait() {
		$this->run_statements( array( 'SET autocommit = 0', self::WRITE_WITH_REASON, 'SET autocommit = 1', self::SELECT_OPTION ) );

		$this->assertCount( 2, $this->journal_writes() );
	}

	public function data_statements_whose_effect_on_transactions_is_unknown() {
		return array(
			'CALL'              => array( 'CALL open_a_transaction()' ),
			'PREPARE'           => array( "PREPARE s FROM 'SET autocommit = 0'" ),
			'EXECUTE'           => array( 'EXECUTE s' ),
			'EXECUTE IMMEDIATE' => array( "EXECUTE IMMEDIATE 'SET autocommit = 0'" ),
			'BEGIN NOT ATOMIC'  => array( 'BEGIN NOT ATOMIC START TRANSACTION; END' ),
			'LOCK TABLES'       => array( 'LOCK TABLES wp_options WRITE' ),
		);
	}

	public function data_set_statements_that_cannot_open_a_transaction() {
		return array(
			'user variable' => array( 'SET @undo_test = 1' ),
			'SET NAMES'     => array( 'SET NAMES utf8mb4' ),
			'sql_mode'      => array( "SET SESSION sql_mode = 'TRADITIONAL'" ),
		);
	}

	/**
	 * @dataProvider data_set_statements_that_cannot_open_a_transaction
	 */
	public function test_a_set_statement_of_class_other_does_not_hold_journal_writes( $sql ) {
		$this->run_statements( array( $sql, 'ALTER TABLE wp_posts ADD x int', self::SELECT_OPTION ) );

		$this->assertCount( 2, $this->journal_writes(), 'Every SET that names autocommit is transaction control; any other SET cannot open a transaction.' );
	}

	/**
	 * @dataProvider data_statements_whose_effect_on_transactions_is_unknown
	 */
	public function test_a_statement_of_class_other_counts_as_opening_a_transaction_for_the_rest_of_the_command( $sql ) {
		$this->run_statements( array( $sql, self::WRITE_WITH_REASON, 'COMMIT', self::SELECT_OPTION ) );
		$this->assertCount( 1, $this->journal_writes(), 'Only the entry row, written before the statement ran.' );

		$queries_before_close = count( $this->database->queries );
		$this->recorder->close();
		$after_close = array_slice( $this->database->queries, $queries_before_close );

		$this->assertStringStartsWith( 'ROLLBACK', $after_close[0] );
		$this->assertStringStartsWith( 'COMMIT', end( $after_close ) );
	}

	public function test_the_closer_asks_the_server_about_autocommit_when_it_saw_no_transaction() {
		$this->run_statements( array( self::WRITE_WITH_REASON ) );
		$this->database->session['autocommit'] = '0';
		$queries_before_close                  = count( $this->database->queries );

		$this->recorder->close();
		$after_close = array_slice( $this->database->queries, $queries_before_close );

		$this->assertStringStartsWith( 'SELECT @@SESSION.autocommit', $after_close[0] );
		$this->assertStringStartsWith( 'ROLLBACK', $after_close[1] );
		$this->assertStringStartsWith( 'COMMIT', end( $after_close ) );
	}

	public function test_a_failed_rollback_leaves_the_entry_recording_and_prints_no_recorded_line() {
		$this->run_statements( array( 'START TRANSACTION', self::WRITE_WITH_REASON ) );
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'ROLLBACK' ) ? 'Lost connection to MySQL server during query' : null;
		};
		$writes_before_close     = count( $this->journal_writes() );

		$this->recorder->close();

		$this->assertCount( $writes_before_close, $this->journal_writes() );
		$this->assertSame( array(), $this->database->queries_starting_with( 'COMMIT' ) );
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertSame( array( 'wp undo could not record this command: ROLLBACK failed: Lost connection to MySQL server during query.' ), $this->output_of_kind( 'warning' ) );
	}

	public function test_a_failed_commit_after_the_closing_write_prints_no_recorded_line() {
		$this->run_statements( array( 'START TRANSACTION', self::WRITE_WITH_REASON ) );
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'COMMIT' ) ? 'Deadlock found' : null;
		};

		$this->recorder->close();

		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
		$this->assertCount( 1, $this->output_of_kind( 'warning' ) );
	}

	// Statements the recorder would otherwise miss.

	public function test_a_statement_another_filter_sends_during_a_package_query_marks_the_entry_partial() {
		$recorder                     = $this->recorder;
		$database                     = $this->database;
		$sent                         = false;
		$this->database->query_filter = static function ( $query ) use ( $recorder, $database, &$sent ) {
			if ( ! $sent && false !== strpos( $query, '/* undo-command */' ) ) {
				$sent = true;
				$database->query( "DELETE FROM wp_posts WHERE post_status = 'trash' LIMIT 5" );
			}
			return $recorder->filter_query( $query );
		};

		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( array( Statement::REASON_LIMIT ), $this->recorder->reasons() );
		$this->assertSame( 1, $this->recorder->excluded_count() );
	}

	public function test_a_statement_changed_by_a_later_filter_is_classified_when_the_next_statement_arrives() {
		$this->database->query( self::SELECT_OPTION );
		// What a filter after the recorder made of it; wpdb keeps that in last_query.
		$this->database->last_query = 'DELETE FROM wp_posts WHERE ID = 7';

		$this->recorder->close();

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons() );
		$this->assertCount( 2, $this->journal_writes() );
	}

	// Journal writes.

	public function test_the_entry_insert_puts_back_last_insert_id() {
		$this->database->last_insert_id = 41;
		$this->run_statements( array( self::WRITE_WITH_REASON ) );

		$this->assertCount( 1, $this->database->queries_starting_with( "SELECT LAST_INSERT_ID(CAST('41' AS UNSIGNED))" ) );
	}

	public function test_no_reasons_are_written_as_sql_null() {
		$this->database->query_filter = null;
		$journal                      = new Journal( $this->database );
		$journal->create_entry(
			array(
				'blog_id'        => 1,
				'wp_user'        => 0,
				'system_user'    => 'www-data',
				'command'        => 'x',
				'started_at'     => '2026-01-01 00:00:00',
				'reasons'        => array(),
				'excluded_count' => 0,
			)
		);
		$journal->close_entry( 1, '2026-01-01 00:00:01', Journal::STATUS_PARTIAL, array(), 0 );

		$writes = $this->journal_writes();
		$this->assertStringContainsString( "'recording', NULL, 0)", $writes[0] );
		$this->assertStringContainsString( 'partial_reasons = NULL,', $writes[1] );
	}

	public function test_journal_tables_dropped_during_the_command_give_the_missing_table_warning() {
		$this->run_statements( array( self::WRITE_WITH_REASON ) );
		$this->database->existing_tables = array();
		$this->database->failure         = static function ( $query ) {
			return false !== strpos( $query, '`wp_undo_entries`' ) ? "Table 'wp.wp_undo_entries' doesn't exist" : null;
		};

		$this->recorder->close();

		$this->assertSame(
			array( "Recording is on, but the journal table wp_undo_entries is missing. This command is not recorded. Run 'wp undo enable' to recreate it." ),
			$this->output_of_kind( 'warning' )
		);
		$this->assertSame( array(), $this->output_of_kind( 'log' ) );
	}

	public function test_close_twice_writes_once() {
		$this->run_statements( array( self::WRITE_WITH_REASON ) );
		$this->recorder->close();
		$this->recorder->close();

		$this->assertCount( 2, $this->journal_writes() );
		$this->assertCount( 1, $this->output_of_kind( 'log' ) );
	}

	public function test_the_package_suppresses_wpdb_errors_only_around_its_own_queries() {
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT INTO `wp_undo_entries`' ) ? 'Table is full' : null;
		};
		$this->run_statements( array( self::WRITE_WITH_REASON ) );

		$this->assertFalse( $this->database->errors_suppressed );
	}

	public function test_the_package_leaves_wpdb_results_as_the_command_left_them() {
		$this->database->insert_id     = 41;
		$this->database->rows_affected = 7;
		$this->database->last_error    = 'Earlier error of the command';
		$this->recorder->mark_bypass_command();

		$this->assertSame( 41, $this->database->insert_id );
		$this->assertSame( 7, $this->database->rows_affected );
		$this->assertSame( 'Earlier error of the command', $this->database->last_error );
	}


	public function data_statements_that_read_results_of_the_previous_statement() {
		return array(
			'FOUND_ROWS'     => array( "UPDATE wp_options SET option_value = FOUND_ROWS() WHERE option_name = 'blogname'" ),
			'ROW_COUNT'      => array( "UPDATE wp_options SET option_value = row_count() WHERE option_name = 'blogname'" ),
			'LAST_INSERT_ID' => array( "UPDATE wp_options SET option_value = LAST_INSERT_ID() WHERE option_name = 'blogname'" ),
		);
	}

	/**
	 * @dataProvider data_statements_that_read_results_of_the_previous_statement
	 */
	public function test_no_package_query_runs_in_the_filter_of_a_statement_that_reads_a_result_of_the_previous_one( $sql ) {
		$this->run_statements( array( $sql ) );

		$this->assertSame( array( $sql ), $this->database->queries, 'The session check and the entry INSERT wait for the next statement.' );
		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons() );

		$this->run_statements( array( self::SELECT_OPTION ) );
		$this->assertCount( 1, $this->journal_writes() );
	}

	public function test_a_transient_write_that_reads_a_result_is_not_excluded_without_a_session_check() {
		$this->run_statements( array( "UPDATE `wp_options` SET `option_value` = ROW_COUNT() WHERE `option_name` = '_transient_a'" ) );

		$this->assertSame( 0, $this->recorder->excluded_count() );
		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons() );
	}

	public function test_after_the_session_check_a_statement_that_reads_a_result_is_excluded_by_text_without_queries() {
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );
		$queries_before = count( $this->database->queries );

		// The name inside a literal also postpones package queries; the statement stays an update.
		$this->run_statements( array( "UPDATE `wp_options` SET `option_value` = 'FOUND_ROWS' WHERE `option_name` = '_transient_a'" ) );

		$this->assertSame( 2, $this->recorder->excluded_count() );
		$this->assertCount( $queries_before + 1, $this->database->queries );
	}

	public function test_a_package_query_that_another_filter_tagged_is_still_recognised() {
		$recorder                     = $this->recorder;
		$this->database->query_filter = static function ( $query ) use ( $recorder ) {
			return $recorder->filter_query( str_replace( ' /* undo-command */', '', $query ) . ' /* trace */' );
		};

		$this->run_statements( array( self::WRITE_WITH_REASON ) );

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons() );
	}

	public function test_a_statement_a_later_filter_only_appended_a_comment_to_is_not_looked_at_again() {
		$this->run_statements( array( self::UPDATE_TRANSIENT ) );
		$this->database->last_query = self::UPDATE_TRANSIENT . ' /* request tag */';
		$this->run_statements( array( self::SELECT_OPTION ) );

		$this->assertSame( 1, $this->recorder->excluded_count() );
	}

	public function test_a_failed_last_insert_id_restore_keeps_the_entry_and_marks_it_with_recording_error() {
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'SELECT LAST_INSERT_ID(CAST(' ) ? 'Lost connection to MySQL server during query' : null;
		};

		$this->run_statements( array( self::WRITE_WITH_REASON ) );

		$this->assertSame( 1, $this->recorder->entry_id() );
		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT, Recorder::REASON_RECORDING_ERROR ), $this->recorder->reasons() );
		$this->assertSame(
			array( 'wp undo stopped recording this command: LAST_INSERT_ID() was changed and could not be set back (MySQL error 0). The entry is marked partial.' ),
			$this->output_of_kind( 'warning' )
		);
	}

	public function test_a_query_logger_that_inserts_the_text_of_a_package_query_is_recorded() {
		$recorder                     = $this->recorder;
		$database                     = $this->database;
		$logging                      = false;
		$this->database->query_filter = static function ( $query ) use ( $recorder, $database, &$logging ) {
			if ( ! $logging && false !== strpos( $query, '/* undo-command */' ) ) {
				$logging = true;
				$database->query( "INSERT INTO wp_undo_test_query_log (query_text) VALUES ('" . addslashes( $query ) . "')" );
				$logging = false;
			}
			return $recorder->filter_query( $query );
		};

		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons(), 'The logger\'s INSERT only contains the package query; it is a write of its own.' );
	}

	public function test_a_package_query_with_a_comment_appended_by_another_filter_is_still_the_packages() {
		$recorder                     = $this->recorder;
		$this->database->query_filter = static function ( $query ) use ( $recorder ) {
			return $recorder->filter_query( $query . ' /* trace id 7 */' );
		};

		$this->run_statements( array( self::UPDATE_TRANSIENT ) );

		$this->assertSame( array(), $this->recorder->reasons() );
	}

	public function test_a_later_filter_that_changes_only_the_odku_part_of_an_excluded_upsert_takes_the_exclusion_back() {
		$upsert = "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_a', 'x', 'off') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`)";
		$this->run_statements( array( $upsert ) );
		$this->assertSame( 1, $this->recorder->excluded_count() );

		// What a filter after the recorder made of it: the existing transient is renamed to siteurl.
		$this->database->last_query = str_replace( '`option_name` = VALUES(`option_name`)', "`option_name` = 'siteurl'", $upsert );
		$this->run_statements( array( self::SELECT_OPTION ) );

		$this->assertSame( 0, $this->recorder->excluded_count() );
		$this->assertSame( array( Statement::REASON_UNSUPPORTED_STATEMENT ), $this->recorder->reasons() );
	}

	/**
	 * The session check runs inside the package's own query wrapper, which
	 * puts wpdb's `last_error` back to the command's value. The warning must
	 * name the session query's own error, not the command's previous one,
	 * which can hold values.
	 */
	public function test_a_failed_session_check_names_its_own_error_and_not_the_commands_previous_error() {
		$this->database->failure = static function ( $query ) {
			if ( 0 === strpos( $query, 'SELECT ID FROM wp_users' ) ) {
				return "Unknown column 'alice-private@example.com' in 'where clause'";
			}
			if ( false !== strpos( $query, '@@SESSION.sql_mode' ) ) {
				return 'Lost connection to MySQL server during query';
			}
			return null;
		};

		// A read that fails, with a value in its error (a double-quoted value under ANSI_QUOTES, for example).
		$this->database->query( 'SELECT ID FROM wp_users WHERE user_email = "alice-private@example.com"' );
		$this->database->query( "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'blogname'" );
		$this->recorder->close();

		$warnings = implode( "\n", $this->output_of_kind( 'warning' ) );
		$this->assertStringContainsString( 'Lost connection', $warnings );
		$this->assertStringNotContainsString( 'alice-private@example.com', $warnings );
	}
}
