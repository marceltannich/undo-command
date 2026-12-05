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
}
