<?php

namespace Tannich\Undo_Command\Tests\Unit;

use ReflectionClass;
use ReflectionMethod;
use Tannich\Undo_Command\Undo_Command;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/database-stubs.php';

final class Undo_Command_Test extends TestCase {

	const NO_DATABASE_CONSTANTS = array(
		'DATABASE_TYPE' => null,
		'DB_ENGINE'     => null,
	);

	const MULTISITE_MESSAGE = 'wp undo does not support multisite yet. Nothing was changed.';
	const SQLITE_MESSAGE    = 'wp undo needs MySQL or MariaDB. This site uses SQLite. Nothing was changed.';
	const NO_MYSQLI_MESSAGE = 'wp undo needs MySQL or MariaDB through a mysqli connection. Nothing was changed.';

	private static function database_with_connection( $connection ) {
		$database      = new \stdClass();
		$database->dbh = $connection;
		return $database;
	}

	private static function mysqli_connection() {
		// A mysqli object that never connects: the check looks at the class only.
		return ( new ReflectionClass( 'mysqli' ) )->newInstanceWithoutConstructor();
	}

	public function test_mysqli_connection_on_a_single_site_is_supported() {
		$database = self::database_with_connection( self::mysqli_connection() );

		$this->assertSame( '', Undo_Command::refusal_reason( $database, false, self::NO_DATABASE_CONSTANTS ) );
	}

	public function test_subclass_of_mysqli_is_supported() {
		$database = self::database_with_connection( new Mysqli_Subclass_Stub() );

		$this->assertSame( '', Undo_Command::refusal_reason( $database, false, self::NO_DATABASE_CONSTANTS ) );
	}

	public function test_multisite_is_refused_even_with_a_mysqli_connection() {
		$database = self::database_with_connection( self::mysqli_connection() );

		$this->assertSame( self::MULTISITE_MESSAGE, Undo_Command::refusal_reason( $database, true, self::NO_DATABASE_CONSTANTS ) );
	}

	public function data_sqlite_signals() {
		return array(
			'DATABASE_TYPE sqlite' => array(
				new \stdClass(),
				array(
					'DATABASE_TYPE' => 'sqlite',
					'DB_ENGINE'     => null,
				),
			),
			'DB_ENGINE sqlite'     => array(
				new \stdClass(),
				array(
					'DATABASE_TYPE' => null,
					'DB_ENGINE'     => 'sqlite',
				),
			),
			'DB_ENGINE SQLite'     => array(
				new \stdClass(),
				array(
					'DATABASE_TYPE' => null,
					'DB_ENGINE'     => 'SQLite',
				),
			),
			'WP_SQLite_DB object'  => array( new \WP_SQLite_DB(), self::NO_DATABASE_CONSTANTS ),
		);
	}

	/**
	 * @dataProvider data_sqlite_signals
	 */
	public function test_sqlite_is_refused_and_named( $database, $database_constants ) {
		$database->dbh = new \stdClass();

		$this->assertSame( self::SQLITE_MESSAGE, Undo_Command::refusal_reason( $database, false, $database_constants ) );
	}

	public function test_sqlite_drop_in_without_a_connection_is_refused_and_named() {
		$this->assertSame( self::SQLITE_MESSAGE, Undo_Command::refusal_reason( new \WP_SQLite_DB(), false, self::NO_DATABASE_CONSTANTS ) );
	}

	public function data_connections_that_are_not_mysqli() {
		return array(
			'PDO-like object'      => array( self::database_with_connection( new \stdClass() ) ),
			'no connection'        => array( self::database_with_connection( null ) ),
			'resource-like string' => array( self::database_with_connection( 'mysql link' ) ),
			'no dbh property'      => array( new \stdClass() ),
		);
	}

	/**
	 * @dataProvider data_connections_that_are_not_mysqli
	 */
	public function test_connection_that_is_not_mysqli_is_refused( $database ) {
		$this->assertSame( self::NO_MYSQLI_MESSAGE, Undo_Command::refusal_reason( $database, false, self::NO_DATABASE_CONSTANTS ) );
	}

	public function test_database_type_other_than_sqlite_does_not_name_sqlite() {
		$database = self::database_with_connection( new \stdClass() );

		$this->assertSame(
			self::NO_MYSQLI_MESSAGE,
			Undo_Command::refusal_reason(
				$database,
				false,
				array(
					'DATABASE_TYPE' => 'mysql',
					'DB_ENGINE'     => 'mysql',
				)
			)
		);
	}

	public function test_the_positive_mysqli_check_wins_over_a_stray_sqlite_constant() {
		$database = self::database_with_connection( self::mysqli_connection() );

		$this->assertSame(
			'',
			Undo_Command::refusal_reason(
				$database,
				false,
				array(
					'DATABASE_TYPE' => null,
					'DB_ENGINE'     => 'sqlite',
				)
			)
		);
	}

	public function test_subcommands_are_enable_disable_list_show_revert_and_last() {
		$subcommands = array();
		foreach ( ( new ReflectionClass( Undo_Command::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			// The rule WP-CLI's CommandFactory uses to turn methods into subcommands.
			if ( ! $method->isStatic() && 0 !== strpos( $method->getName(), '__' ) ) {
				$subcommands[] = $method->getName();
			}
		}
		sort( $subcommands );

		$this->assertSame( array( 'disable', 'enable', 'last', 'list_', 'revert', 'show' ), $subcommands );
	}

	public function test_list_is_registered_under_its_own_name() {
		$doc_comment = ( new ReflectionMethod( Undo_Command::class, 'list_' ) )->getDocComment();

		$this->assertStringContainsString( "\n\t * @subcommand list\n", $doc_comment );
	}

	public function test_class_docblock_says_what_the_command_does_and_no_longer_that_it_cannot_undo() {
		$doc_comment = ( new ReflectionClass( Undo_Command::class ) )->getDocComment();

		$this->assertStringContainsString( "\n * Records what WP-CLI commands change in the database and undoes one command.\n", $doc_comment );
		$this->assertStringNotContainsString( 'cannot undo', $doc_comment );
	}

	public function test_no_help_text_says_that_an_undo_is_recorded_or_can_be_undone() {
		foreach ( ( new ReflectionClass( Undo_Command::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$doc_comment = (string) $method->getDocComment();
			$this->assertStringNotContainsString( 'Recorded as', $doc_comment, $method->getName() );
			$this->assertStringNotContainsString( 'cannot undo anything', $doc_comment, $method->getName() );
		}
	}

	public function data_undo_subcommands() {
		return array(
			'revert' => array( 'revert' ),
			'last'   => array( 'last' ),
		);
	}

	/**
	 * Scripts tell "nothing happened because it was unsafe" from a failure by the exit code.
	 *
	 * @dataProvider data_undo_subcommands
	 */
	public function test_the_help_of_an_undo_lists_exit_codes_0_to_3( $method_name ) {
		$help = $this->doc_comment_text( $method_name );

		foreach ( array( 0, 1, 2, 3 ) as $exit_code ) {
			$this->assertStringContainsString( "\nExit code {$exit_code}: ", $help, 'Exit code ' . $exit_code );
		}
	}

	public function data_subcommands_documented_in_commands_md() {
		return array(
			'enable'  => array( 'enable', 'enable' ),
			'disable' => array( 'disable', 'disable' ),
			'list'    => array( 'list', 'list_' ),
			'show'    => array( 'show', 'show' ),
			'revert'  => array( 'revert', 'revert' ),
			'last'    => array( 'last', 'last' ),
		);
	}

	/**
	 * @dataProvider data_subcommands_documented_in_commands_md
	 */
	public function test_help_text_has_every_paragraph_and_the_synopsis_of_commands_md( $subcommand, $method_name ) {
		$section = $this->commands_md_section( $subcommand );
		$help    = $this->doc_comment_text( $method_name );

		$this->assertNotEmpty( $section['paragraphs'] );

		// WP-CLI shows the first line of the docblock as the summary and the
		// rest as the description, so the first sentence of commands.md is
		// the summary line and the rest of its paragraph starts the description.
		$paragraphs = $section['paragraphs'];
		$this->assertSame( 1, preg_match( '/^(.+?\.)(?:\s+(.*))?$/s', array_shift( $paragraphs ), $first_paragraph ) );
		$this->assertSame( $first_paragraph[1], strtok( ltrim( $help ), "\n" ), 'The summary line differs from commands.md.' );
		if ( isset( $first_paragraph[2] ) && '' !== $first_paragraph[2] ) {
			array_unshift( $paragraphs, $first_paragraph[2] );
		}

		foreach ( $paragraphs as $paragraph ) {
			$this->assertStringContainsString( $paragraph, $help );
		}

		foreach ( $section['exit_codes'] as $exit_code => $meaning ) {
			$this->assertStringContainsString( "\nExit code {$exit_code}: {$meaning}.\n", $help, 'Exit code ' . $exit_code );
		}
		$this->assertArrayHasKey( 0, $section['exit_codes'] );
		$this->assertArrayHasKey( 1, $section['exit_codes'] );

		// The synopsis comes from the docblock's OPTIONS, so compare options.
		$documented_options = array();
		preg_match_all( '/\[--[a-z-]+\]/', $section['synopsis'], $documented_options );
		$declared_options = array();
		preg_match_all( '/^\[--[a-z-]+\]$/m', $help, $declared_options );
		$this->assertSame( $documented_options[0], $declared_options[0] );
	}

	/**
	 * Reads the plain paragraphs, the synopsis and the exit code table of
	 * `## wp undo <subcommand>` from docs/commands.md. Tables and the fenced
	 * synopsis are not paragraphs.
	 */
	private function commands_md_section( $subcommand ) {
		$commands_md = file_get_contents( dirname( __DIR__, 3 ) . '/docs/commands.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Unit tests run without WordPress.
		$this->assertSame( 1, preg_match( '/^## wp undo ' . $subcommand . '\n(.*?)(?=^## )/ms', $commands_md, $matches ) );

		$this->assertSame( 1, preg_match( '/```\n(.*?)\n```/s', $matches[1], $synopsis ) );
		$without_synopsis = str_replace( $synopsis[0], '', $matches[1] );

		$paragraphs = array();
		foreach ( preg_split( '/\n{2,}/', trim( $without_synopsis ) ) as $block ) {
			if ( '' !== $block && '|' !== $block[0] ) {
				$paragraphs[] = trim( $block );
			}
		}

		$exit_codes = array();
		preg_match_all( '/^\| (\d+) \| (.+?) \|$/m', $without_synopsis, $exit_code_rows, PREG_SET_ORDER );
		foreach ( $exit_code_rows as $exit_code_row ) {
			$exit_codes[ (int) $exit_code_row[1] ] = $exit_code_row[2];
		}

		return array(
			'paragraphs' => $paragraphs,
			'synopsis'   => $synopsis[1],
			'exit_codes' => $exit_codes,
		);
	}

	private function doc_comment_text( $method_name ) {
		$doc_comment = ( new ReflectionMethod( Undo_Command::class, $method_name ) )->getDocComment();
		$lines       = array();
		foreach ( explode( "\n", $doc_comment ) as $line ) {
			$lines[] = preg_replace( '/^\s*\/?\*+\/?\s?/', '', rtrim( $line ) );
		}
		$text = implode( "\n", $lines );

		// Join wrapped lines of a paragraph, so the comparison does not depend on line length.
		return preg_replace( '/(?<=\S)\n(?=[^\n\[:#@\s])/', ' ', $text );
	}
}
