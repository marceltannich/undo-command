<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Sensitive_Arguments;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class Sensitive_Arguments_Test extends TestCase {

	const DOC_COMMENT = '/**
* Creates a thing.
*
* ## OPTIONS
*
* <name>
* : The name.
*
* <code>
* : A one-time code.
* ---
* sensitive: true
* ---
*
* [<more>...]
* : More.
*
* [--license=<license>]
* : A licence.
*
* [--pin=<pin>]
* : The PIN.
* ---
* sensitive: true
* ---
*
* [--label=<label>]
* : A label.
* ---
* default: none
* ---
*/';

	public function test_sensitive_associative_and_positional_arguments_are_found() {
		$this->assertSame(
			array(
				'assoc'           => array( 'pin' ),
				'positional_from' => 3,
				'command_words'   => 2,
			),
			Sensitive_Arguments::from_documentation( '<name> <code> [<more>...] [--license=<license>] [--pin=<pin>] [--label=<label>]', self::DOC_COMMENT, 2 )
		);
	}

	public function test_a_synopsis_without_sensitive_arguments_gives_nothing() {
		$this->assertSame(
			array(
				'assoc'           => array(),
				'positional_from' => null,
				'command_words'   => 1,
			),
			Sensitive_Arguments::from_documentation( '<name> [--label=<label>]', "/**\n* Creates a thing.\n*/", 1 )
		);
	}
}
