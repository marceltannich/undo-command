<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Output;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class Output_Test extends TestCase {

	public function data_terminal_decisions() {
		return array(
			'SHELL_PIPE=0 decides yes'           => array( '0', false, false, true ),
			'SHELL_PIPE=1 decides no'            => array( '1', true, true, false ),
			'posix_isatty says yes'              => array( false, true, null, true ),
			'posix_isatty says no'               => array( false, false, true, false ),
			'only stream_isatty, yes'            => array( false, null, true, true ),
			'only stream_isatty, no'             => array( false, null, false, false ),
			'no way to ask means not a terminal' => array( false, null, null, false ),
		);
	}

	/**
	 * @dataProvider data_terminal_decisions
	 */
	public function test_the_recorded_line_needs_a_positive_answer( $shell_pipe, $posix_isatty, $stream_isatty, $expected ) {
		$this->assertSame( $expected, Output::is_terminal( $shell_pipe, $posix_isatty, $stream_isatty ) );
	}

	public function data_characters_that_change_how_a_line_reads() {
		return array(
			'C0 escape'                 => array( "\x1B[2J" ),
			'delete'                    => array( "\x7F" ),
			'C1 control sequence intro' => array( "\u{9B}" ),
			'C1 next line'              => array( "\u{85}" ),
			'zero-width space'          => array( "\u{200B}" ),
			'right-to-left mark'        => array( "\u{200F}" ),
			'left-to-right embedding'   => array( "\u{202A}" ),
			'right-to-left override'    => array( "\u{202E}" ),
			'left-to-right isolate'     => array( "\u{2066}" ),
			'pop directional isolate'   => array( "\u{2069}" ),
			'byte order mark'           => array( "\u{FEFF}" ),
		);
	}

	/**
	 * @dataProvider data_characters_that_change_how_a_line_reads
	 */
	public function test_printable_replaces_characters_that_change_how_a_line_reads( $character ) {
		$printed = Output::printable( 'wp_' . $character . 'options' );

		$this->assertStringStartsWith( 'wp_?', $printed );
		$this->assertStringEndsWith( 'options', $printed );
		$this->assertStringNotContainsString( $character, $printed );
	}

	public function test_printable_keeps_letters_outside_ascii() {
		$this->assertSame( 'wp_ölçü_日本', Output::printable( 'wp_ölçü_日本' ) );
	}

	public function test_shortened_keeps_text_up_to_the_limit_and_cuts_longer_text_with_dots() {
		$this->assertSame( 'abcdef', Output::shortened( 'abcdef', 6 ) );
		$this->assertSame( 'abc...', Output::shortened( 'abcdefg', 6 ) );
	}

	public function test_shortened_counts_characters_not_bytes() {
		$this->assertSame( 'Zürich 😀', Output::shortened( 'Zürich 😀', 8 ) );
		$this->assertSame( 'Zürich...', Output::shortened( 'Zürich 😀 und mehr', 9 ) );
	}
}
