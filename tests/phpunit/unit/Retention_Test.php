<?php

namespace Tannich\Undo_Command\Tests\Unit;

use RuntimeException;
use Tannich\Undo_Command\Journal;
use Tannich\Undo_Command\Retention;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The prune's queries and caps, with a fake database that holds old entries
 * and their rows in memory (docs/design.md "Retention and limits").
 */
final class Retention_Test extends TestCase {

	const NOW = 1797000000;

	private $database;

	private $old_entries = array();

	private $rows = array();

	public function tear_down() {
		$this->database    = null;
		$this->old_entries = null;
		$this->rows        = null;
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		$this->database                 = new Fake_Database();
		$this->database->column_results = function ( $query ) {
			return $this->answer( $query );
		};
	}

	/**
	 * $entries old entries with $rows_each rows each, entry ids from 1, row ids from 1.
	 */
	private function backlog( $entries, $rows_each ) {
		$row_id = 0;
		for ( $entry_id = 1; $entry_id <= $entries; ++$entry_id ) {
			$this->old_entries[ $entry_id ] = true;
			for ( $count = 0; $count < $rows_each; ++$count ) {
				$this->rows[ ++$row_id ] = $entry_id;
			}
		}
	}

	private function answer( $query ) {
		if ( preg_match( '/^SELECT id FROM `wp_undo_entries` WHERE started_at < \'[0-9: -]+\' ORDER BY id LIMIT (\d+)/', $query, $match ) ) {
			return array_slice( array_map( 'strval', array_keys( $this->old_entries ) ), 0, (int) $match[1] );
		}
		if ( preg_match( '/^SELECT id FROM `wp_undo_rows` WHERE entry_id IN \(([0-9, ]+)\) ORDER BY id LIMIT (\d+)/', $query, $match ) ) {
			$entry_ids = array_map( 'intval', explode( ',', $match[1] ) );
			$ids       = array();
			foreach ( $this->rows as $row_id => $entry_id ) {
				if ( in_array( $entry_id, $entry_ids, true ) ) {
					$ids[] = (string) $row_id;
				}
			}
			return array_slice( $ids, 0, (int) $match[2] );
		}
		if ( preg_match( '/^SELECT r\.id FROM `wp_undo_rows` AS r WHERE NOT EXISTS \(SELECT 1 FROM `wp_undo_entries` AS e WHERE e\.id = r\.entry_id\) ORDER BY r\.id LIMIT (\d+)/', $query, $match ) ) {
			// The fake's only entries are the old ones.
			$ids = array();
			foreach ( $this->rows as $row_id => $entry_id ) {
				if ( ! isset( $this->old_entries[ $entry_id ] ) ) {
					$ids[] = (string) $row_id;
				}
			}
			return array_slice( $ids, 0, (int) $match[1] );
		}
		return null;
	}

	private function apply_deletes() {
		$this->database->failure = function ( $query ) {
			if ( preg_match( '/^DELETE FROM `wp_undo_entries` WHERE id IN \(([0-9, ]+)\)/', $query, $match ) ) {
				foreach ( explode( ',', $match[1] ) as $entry_id ) {
					unset( $this->old_entries[ (int) $entry_id ] );
				}
			}
			if ( preg_match( '/^DELETE FROM `wp_undo_rows` WHERE id IN \(([0-9, ]+)\)/', $query, $match ) ) {
				foreach ( explode( ',', $match[1] ) as $row_id ) {
					unset( $this->rows[ (int) $row_id ] );
				}
			}
			return null;
		};
	}

	private function statements_of( $verb ) {
		return array_values(
			array_filter(
				$this->database->queries,
				static function ( $query ) use ( $verb ) {
					return 0 === stripos( ltrim( $query ), $verb );
				}
			)
		);
	}

	public function test_the_cutoff_is_thirty_days_of_86400_seconds_before_the_clock_in_utc() {
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW - 2592000 ), Retention::cutoff( self::NOW ) );
	}

	public function test_old_entries_go_first_then_their_rows_then_rows_without_an_entry() {
		$this->backlog( 2, 3 );
		$this->apply_deletes();

		$deleted = ( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame(
			array(
				'entries' => 2,
				'rows'    => 6,
			),
			$deleted
		);
		$cutoff = Retention::cutoff( self::NOW );
		$this->assertSame(
			array(
				"SELECT id FROM `wp_undo_entries` WHERE started_at < '{$cutoff}' ORDER BY id LIMIT 100 /* undo-command */",
				"DELETE FROM `wp_undo_entries` WHERE id IN (1, 2) AND started_at < '{$cutoff}' /* undo-command */",
				'SELECT id FROM `wp_undo_rows` WHERE entry_id IN (1, 2) ORDER BY id LIMIT 1000 /* undo-command */',
				'DELETE FROM `wp_undo_rows` WHERE id IN (1, 2, 3, 4, 5, 6) /* undo-command */',
				'SELECT r.id FROM `wp_undo_rows` AS r WHERE NOT EXISTS (SELECT 1 FROM `wp_undo_entries` AS e WHERE e.id = r.entry_id) ORDER BY r.id LIMIT 1000 /* undo-command */',
			),
			$this->database->queries
		);
	}

	public function test_by_default_one_close_deletes_at_most_1000_entries() {
		$this->backlog( 1100, 0 );
		$this->apply_deletes();

		$deleted = ( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame( 1000, $deleted['entries'] );
		$this->assertCount( 100, $this->old_entries );
	}

	public function test_by_default_one_close_deletes_at_most_50000_rows() {
		$this->backlog( 10, 6000 );
		$this->apply_deletes();

		$deleted = ( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame( 50000, $deleted['rows'] );
		$this->assertCount( 10000, $this->rows );
	}

	public function test_the_cutoff_is_30_days_before_the_closing_time_in_utc() {
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW - 30 * 86400 ), Retention::cutoff( self::NOW ) );
		$this->assertSame( '2026-11-12 10:00:00', Retention::cutoff( gmmktime( 10, 0, 0, 12, 12, 2026 ) ) );
	}

	public function test_nothing_expired_costs_one_select_and_sends_no_sweep() {
		( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertCount( 1, $this->database->queries );
		$this->assertCount( 1, $this->statements_of( 'SELECT' ) );
		$this->assertStringNotContainsString( 'NOT EXISTS', implode( "\n", $this->database->queries ) );
	}

	public function test_every_delete_goes_by_id_and_every_select_names_a_limit() {
		$this->backlog( 250, 30 );
		$this->apply_deletes();

		( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertNotEmpty( $this->statements_of( 'DELETE' ) );
		foreach ( $this->statements_of( 'DELETE' ) as $delete ) {
			$this->assertMatchesRegularExpression( '/^DELETE FROM `wp_undo_(entries|rows)` WHERE id IN \([0-9, ]+\)( AND started_at < \'[0-9: -]+\')? \/\* undo-command \*\/$/', $delete );
		}
		foreach ( $this->statements_of( 'SELECT' ) as $select ) {
			$this->assertMatchesRegularExpression( '/ LIMIT [0-9]+ \/\* undo-command \*\/$/', $select );
		}
		$this->assertSame( array(), $this->old_entries );
		$this->assertSame( array(), $this->rows );
	}

	public function test_one_close_deletes_at_most_its_caps_and_the_next_close_goes_on() {
		$this->backlog( 30, 10 );
		$this->apply_deletes();
		$retention = new Retention( 20, 150 );

		$first = $retention->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame(
			array(
				'entries' => 20,
				'rows'    => 150,
			),
			$first
		);
		$this->assertCount( 10, $this->old_entries );
		$this->assertCount( 150, $this->rows, 'The rows over the cap are left for the next close.' );

		$second = $retention->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame( 10, $second['entries'] );
		$this->assertSame( array(), $this->old_entries );
		$this->assertSame( array(), $this->rows );
	}

	public function test_rows_an_interrupted_prune_left_without_an_entry_are_deleted_by_the_next_prune_that_finds_expired_entries() {
		$this->rows = array(
			1 => 3,
			2 => 3,
			3 => 9,
		);
		// Entry 7 has expired and holds no rows; entry 3 is gone.
		$this->old_entries = array( 7 => true );
		$this->apply_deletes();
		$this->database->column_results = function ( $query ) {
			if ( false !== strpos( $query, 'NOT EXISTS' ) ) {
				// Entry 9 exists and is newer than the cutoff; entry 3 is gone.
				return array_map(
					'strval',
					array_keys(
						array_filter(
							$this->rows,
							static function ( $entry_id ) {
								return 9 !== $entry_id;
							}
						)
					)
				);
			}
			return $this->answer( $query );
		};

		$deleted = ( new Retention() )->prune( new Journal( $this->database ), self::NOW );

		$this->assertSame( 1, $deleted['entries'] );
		$this->assertSame( 2, $deleted['rows'] );
		$this->assertSame( array( 3 => 9 ), $this->rows );
	}

	public function test_a_failed_query_stops_the_prune_with_an_exception() {
		$this->backlog( 3, 2 );
		$this->database->failure = static function ( $query ) {
			return 0 === strpos( $query, 'DELETE FROM `wp_undo_entries`' ) ? 'DELETE command denied' : null;
		};

		$this->expectException( RuntimeException::class );
		( new Retention() )->prune( new Journal( $this->database ), self::NOW );
	}

	public function test_the_failure_warning_names_only_the_error_number() {
		$this->assertSame( 'wp undo could not delete entries older than 30 days (MySQL error 1142).', sprintf( Retention::FAILURE_WARNING, 1142 ) );
	}
}
