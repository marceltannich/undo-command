<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Recording_Limits;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The size limit and the memory guard arithmetic, with an injected memory reader and limit.
 */
final class Recording_Limits_Test extends TestCase {

	const MB = 1048576;

	private static function limits( $usage, $memory_limit ) {
		return new Recording_Limits(
			Recording_Limits::SIZE_LIMIT,
			static function () use ( $usage ) {
				return $usage;
			},
			static function () use ( $memory_limit ) {
				return $memory_limit;
			}
		);
	}

	public function data_memory_limits_and_thresholds() {
		return array(
			'128M: 32 MB is more than a quarter' => array( '128M', 96 * self::MB ),
			'1G: a quarter is more than 32 MB'   => array( '1G', 768 * self::MB ),
			'64M: 32 MB is half of it'           => array( '64M', 32 * self::MB ),
			'96M'                                => array( '96M', 64 * self::MB ),
		);
	}

	/**
	 * @dataProvider data_memory_limits_and_thresholds
	 */
	public function test_the_guard_fires_only_above_the_limit_minus_the_larger_margin( $memory_limit, $threshold ) {
		$this->assertFalse( self::limits( $threshold, $memory_limit )->memory_is_close() );
		$this->assertTrue( self::limits( $threshold + 1, $memory_limit )->memory_is_close() );
	}

	public function test_the_guard_never_fires_without_a_memory_limit() {
		$this->assertFalse( self::limits( PHP_INT_MAX, '-1' )->memory_is_close() );
	}

	public function test_the_size_limit_is_256_megabytes_by_default() {
		$limits = new Recording_Limits();

		$this->assertTrue( $limits->row_fits( 256 * self::MB - 10, 10 ) );
		$this->assertFalse( $limits->row_fits( 256 * self::MB - 10, 11 ) );
	}

	public function test_a_lower_size_limit_comes_only_from_the_constructor() {
		$limits = new Recording_Limits( 100 );

		$this->assertTrue( $limits->row_fits( 60, 40 ) );
		$this->assertFalse( $limits->row_fits( 60, 41 ) );
	}

	public function test_the_warnings_are_the_decided_texts() {
		$this->assertSame( 'The undo entry reached the size limit of 256 MB. Recording stopped; the entry is marked partial.', Recording_Limits::SIZE_WARNING );
		$this->assertSame( "PHP's memory limit is close. Recording stopped; the entry is marked partial.", Recording_Limits::MEMORY_WARNING );
	}

	public function test_the_guard_also_fires_before_a_read_that_would_take_the_process_past_the_threshold() {
		$limits = self::limits( 60 * self::MB, '128M' );

		$this->assertFalse( $limits->memory_would_be_close( 36 * self::MB ) );
		$this->assertTrue( $limits->memory_would_be_close( 36 * self::MB + 1 ) );
		$this->assertFalse( self::limits( 60 * self::MB, '-1' )->memory_would_be_close( PHP_INT_MAX - 60 * self::MB ) );
	}

	public function test_a_row_above_the_fetch_budget_and_a_row_too_large_for_one_journal_write_have_their_own_warnings() {
		$this->assertSame( 'A row larger than 8 MB cannot be recorded. Recording stopped; the entry is marked partial.', Recording_Limits::ROW_SIZE_WARNING );
		$this->assertSame( "A row does not fit into one journal write under the server's max_allowed_packet. Recording stopped; the entry is marked partial.", Recording_Limits::PACKET_WARNING );
		$this->assertSame( array( 'size', 'memory', 'row', 'packet' ), array_keys( Recording_Limits::WARNINGS ) );
		$this->assertCount( 4, array_unique( Recording_Limits::WARNINGS ) );
	}

	public function data_memory_limit_values() {
		return array(
			'megabytes' => array( '128M', 134217728 ),
			'gigabytes' => array( '1G', 1073741824 ),
			'kilobytes' => array( '512k', 524288 ),
			'bytes'     => array( '1048576', 1048576 ),
			'unlimited' => array( '-1', 0 ),
			'empty'     => array( '', 0 ),
		);
	}

	/**
	 * @dataProvider data_memory_limit_values
	 */
	public function test_memory_limit_values_are_read_in_bytes( $memory_limit, $expected_bytes ) {
		$this->assertSame( $expected_bytes, Recording_Limits::memory_limit_bytes( $memory_limit ) );
	}
}
