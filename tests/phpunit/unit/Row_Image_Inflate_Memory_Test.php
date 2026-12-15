<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A before_data that inflates just above the limit, decoded in a process
 * with PHP's default memory_limit of 128M. WP-CLI sets memory_limit to -1
 * once WordPress is loaded, so this pins the inflate limit itself, for any
 * process that decodes with a limit in place.
 */
final class Row_Image_Inflate_Memory_Test extends TestCase {

	public function test_a_before_data_just_above_the_inflate_limit_fails_with_the_package_error_under_the_default_memory_limit() {
		$autoload = dirname( __DIR__, 3 ) . '/vendor/autoload.php';
		$code     = 'require $argv[1];'
			. '$deflate = deflate_init( ZLIB_ENCODING_RAW ); $chunk = str_repeat( "a", 1048576 ); $data = "";'
			. 'for ( $i = 0; $i < 65; $i++ ) { $data .= deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH ); }'
			. '$data .= deflate_add( $deflate, "", ZLIB_FINISH ); unset( $chunk );'
			. 'try { Tannich\Undo_Command\Row_Image::decode_before_data( $data ); echo "decoded"; }'
			. 'catch ( RuntimeException $e ) { echo "RuntimeException: ", $e->getMessage(); }';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- A process of its own, so that a fatal error does not end the suite.
		exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=128M -d display_errors=stderr -r ' . escapeshellarg( $code ) . ' ' . escapeshellarg( $autoload ) . ' 2>&1', $output_lines, $exit_code );

		$output = implode( "\n", $output_lines );
		$this->assertSame( 0, $exit_code, $output );
		$this->assertSame( 'RuntimeException: a before-image is larger than any recorded row can be', $output );
	}
}
