<?php

namespace Tannich\Undo_Command\Tests\Unit;

use ReflectionClass;
use ReflectionMethod;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Every class of the package and every public method carries `@since`, which phpcs does not check.
 */
final class Since_Tags_Test extends TestCase {

	public function data_classes() {
		$classes = array();
		foreach ( glob( dirname( __DIR__, 3 ) . '/src/*.php' ) as $class_file ) {
			$class_name             = basename( $class_file, '.php' );
			$classes[ $class_name ] = array( 'Tannich\\Undo_Command\\' . $class_name );
		}
		return $classes;
	}

	/**
	 * @dataProvider data_classes
	 */
	public function test_the_class_and_its_public_methods_have_a_since_tag( $class_name ) {
		$class = new ReflectionClass( $class_name );
		$this->assertStringContainsString( '@since', (string) $class->getDocComment(), $class_name );

		foreach ( $class->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( $method->getDeclaringClass()->getName() === $class_name ) {
				$this->assertStringContainsString( '@since', (string) $method->getDocComment(), $class_name . '::' . $method->getName() );
			}
		}
	}
}
