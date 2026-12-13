<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Conflicts;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The conflict table of docs/design.md "Conflicts", one case per row of it.
 */
final class Conflicts_Test extends TestCase {

	const AFTER = 'aaaaaaaaaaaaaaaaaaaa';

	const OTHER = 'bbbbbbbbbbbbbbbbbbbb';

	public function data_conflict_table() {
		return array(
			'updated, unchanged since'        => array( 'U', self::AFTER, self::AFTER, '' ),
			'updated, changed since'          => array( 'U', self::AFTER, self::OTHER, Conflicts::CHANGED ),
			'updated, deleted since'          => array( 'U', self::AFTER, null, Conflicts::DELETED ),
			'inserted, deleted since'         => array( 'I', self::AFTER, null, Conflicts::DELETED ),
			'inserted, unchanged since'       => array( 'I', self::AFTER, self::AFTER, '' ),
			'inserted, changed since'         => array( 'I', self::AFTER, self::OTHER, Conflicts::CHANGED ),
			'deleted, still absent'           => array( 'D', null, null, '' ),
			'deleted, key reused'             => array( 'D', null, self::OTHER, Conflicts::KEY_REUSED ),
			'deleted, key reused by the same' => array( 'D', null, self::AFTER, Conflicts::KEY_REUSED ),
		);
	}

	/**
	 * @dataProvider data_conflict_table
	 */
	public function test_each_row_of_the_conflict_table( $operation, $after_hash, $current_hash, $expected ) {
		$this->assertSame( $expected, Conflicts::classify( $operation, $after_hash, $current_hash ) );
	}

	public function test_an_updated_row_without_an_after_hash_always_conflicts() {
		$this->assertSame( Conflicts::CHANGED, Conflicts::classify( 'U', null, self::AFTER ) );
	}

	public function test_every_kind_has_a_description() {
		foreach ( array( Conflicts::CHANGED, Conflicts::DELETED, Conflicts::KEY_REUSED, Conflicts::LOGICAL_KEY_REUSED ) as $kind ) {
			$this->assertNotSame( '', Conflicts::describe( $kind ) );
		}
	}

	public function test_a_reused_primary_key_keeps_the_short_description() {
		$this->assertSame(
			'a row with this key was added after the command',
			Conflicts::describe_conflict(
				array(
					'kind'      => Conflicts::KEY_REUSED,
					'columns'   => array( 'option_id' ),
					'primary'   => true,
					'newer_key' => '{"option_id":"9"}',
				)
			)
		);
	}

	public function test_a_reused_unique_index_or_logical_key_names_the_columns_and_the_newer_row() {
		$this->assertSame(
			'key reused: row {"option_id":"9"}, added after the command, has the same option_name',
			Conflicts::describe_conflict(
				array(
					'kind'      => Conflicts::KEY_REUSED,
					'columns'   => array( 'option_name' ),
					'primary'   => false,
					'newer_key' => '{"option_id":"9"}',
				)
			)
		);
		$this->assertSame(
			'logical key reused: row {"meta_id":"12"}, added after the command, has the same post_id, meta_key',
			Conflicts::describe_conflict(
				array(
					'kind'      => Conflicts::LOGICAL_KEY_REUSED,
					'columns'   => array( 'post_id', 'meta_key' ),
					'primary'   => false,
					'newer_key' => '{"meta_id":"12"}',
				)
			)
		);
	}
}
