<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Session;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Which session time zones print a TIMESTAMP as one exact instant.
 *
 * `@@system_time_zone` holds the abbreviation the operating system used
 * when the server started, not the zone. A server in Europe/London or
 * Europe/Dublin started in winter reports `GMT`, and its SYSTEM time zone
 * still moves to BST in summer.
 */
final class Fixed_Time_Zone_Test extends TestCase {

	public function data_system_zones_that_change_with_daylight_saving_time() {
		return array(
			'London started in winter'             => array( 'GMT' ),
			'London started in winter, lower case' => array( 'gmt' ),
		);
	}

	/**
	 * @dataProvider data_system_zones_that_change_with_daylight_saving_time
	 */
	public function test_system_time_zone_whose_abbreviation_is_gmt_is_not_taken_as_a_fixed_offset( $system_time_zone ) {
		$this->assertFalse(
			Session::is_fixed_time_zone( 'SYSTEM', $system_time_zone ),
			'A server whose system time zone reports ' . $system_time_zone . ' can be in a zone with daylight saving time.'
		);
	}

	public function test_a_session_time_zone_named_gmt_is_a_fixed_offset() {
		// A named zone `GMT` comes from the time zone tables, where it is Etc/GMT.
		$this->assertTrue( Session::is_fixed_time_zone( 'GMT', 'CET' ) );
	}

	public function test_an_offset_with_seconds_or_text_around_it_is_not_taken_as_fixed() {
		$this->assertFalse( Session::is_fixed_time_zone( ' +02:00', 'UTC' ) );
		$this->assertFalse( Session::is_fixed_time_zone( "+02:00\n", 'UTC' ) );
		$this->assertFalse( Session::is_fixed_time_zone( 'SYSTEM', '' ) );
	}
}
