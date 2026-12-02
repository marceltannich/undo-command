<?php

namespace Tannich\Undo_Command\Tests\Unit;

use ReflectionClass;
use ReflectionMethod;
use Tannich\Undo_Command\Undo_Namespace;
use WP_CLI\Dispatcher\CommandNamespace;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class Undo_Namespace_Test extends TestCase {

	public function test_extends_the_wp_cli_command_namespace() {
		$this->assertTrue( is_subclass_of( Undo_Namespace::class, CommandNamespace::class ) );
	}

	public function test_declares_no_subcommands() {
		$class = new ReflectionClass( Undo_Namespace::class );

		$own_public_methods = array_filter(
			$class->getMethods( ReflectionMethod::IS_PUBLIC ),
			static function ( ReflectionMethod $method ) {
				return Undo_Namespace::class === $method->getDeclaringClass()->getName();
			}
		);

		$this->assertSame( array(), array_values( $own_public_methods ), 'A public method would become a subcommand that does nothing.' );
	}
}
