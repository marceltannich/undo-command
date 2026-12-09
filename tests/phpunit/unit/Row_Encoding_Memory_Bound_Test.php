<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Row_Image::encoding_bytes() is what the memory guard checks before a row
 * is encoded, so it must never be below the memory that before_data()
 * really takes at its peak. Each case runs in its own PHP process, because
 * PHP before 8.2 cannot reset the peak that earlier tests left.
 */
final class Row_Encoding_Memory_Bound_Test extends TestCase {

	public function data_rows() {
		return array(
			'one short text column'                       => array( 'text', 1 ),
			'1,017 columns of one byte that is not UTF-8' => array( 'binary', 1017 ),
			'1,017 float columns from a driver option'    => array( 'float', 1017 ),
			'1,017 NULL columns'                          => array( 'null', 1017 ),
			'one 4 MB text column'                        => array( 'large', 1 ),
		);
	}

	/**
	 * @dataProvider data_rows
	 */
	public function test_encoding_bytes_is_not_below_the_peak_memory_of_before_data( $kind, $column_count ) {
		$script = <<<'PHP'
require $argv[1];
$row = array();
for ( $index = 1; $index <= (int) $argv[3]; ++$index ) {
	switch ( $argv[2] ) {
		case 'binary':
			$row[ 'c' . $index ] = "\xFF";
			break;
		case 'float':
			$row[ 'c' . $index ] = -1.2345678901234567e-300;
			break;
		case 'null':
			$row[ 'c' . $index ] = null;
			break;
		case 'large':
			$row[ 'c' . $index ] = str_repeat( 'a', 4194304 );
			break;
		default:
			$row[ 'c' . $index ] = 'x';
	}
}
$estimate = \Tannich\Undo_Command\Row_Image::encoding_bytes( $row );
gc_collect_cycles();
$before = memory_get_usage();
$data   = \Tannich\Undo_Command\Row_Image::before_data( $row );
echo $estimate, ' ', memory_get_peak_usage() - $before;
PHP;

		$autoload = dirname( __DIR__, 3 ) . '/vendor/autoload.php';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Measures in a fresh process.
		exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=1G -r ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $autoload ) . ' ' . escapeshellarg( $kind ) . ' ' . (int) $column_count, $output_lines, $exit_code );
		$this->assertSame( 0, $exit_code, implode( "\n", $output_lines ) );
		list( $estimate, $peak ) = array_map( 'intval', explode( ' ', implode( '', $output_lines ) ) );

		$this->assertGreaterThanOrEqual( $peak, $estimate, sprintf( 'before_data() took %d bytes at its peak, encoding_bytes() predicted %d.', $peak, $estimate ) );
	}
}
