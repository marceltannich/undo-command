<?php

namespace Tannich\Undo_Command\Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AGENTS.md: only Journal touches the journal tables. A class that needs the
 * journal asks Journal, so the table names appear nowhere else in src/.
 */
final class Journal_Boundary_Test extends TestCase {

	public function test_only_journal_names_the_journal_tables() {
		$source_directory = dirname( __DIR__, 3 ) . '/src';
		$offending_files  = array();
		$checked_files    = 0;

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source_directory, RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$checked_files;
			if ( $source_directory . '/Journal.php' === $file->getPathname() ) {
				continue;
			}

			$source = file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Unit tests run without WordPress.
			if ( false !== stripos( $source, 'undo_entries' ) || false !== stripos( $source, 'undo_rows' ) ) {
				$offending_files[] = $file->getPathname();
			}
		}

		$this->assertGreaterThan( 1, $checked_files, 'The check found no source files to look at.' );
		$this->assertSame( array(), $offending_files, 'Only src/Journal.php may name the journal tables.' );
	}

	public function test_journal_names_both_tables() {
		$journal_source = file_get_contents( dirname( __DIR__, 3 ) . '/src/Journal.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Unit tests run without WordPress.

		$this->assertStringContainsString( "'undo_entries'", $journal_source );
		$this->assertStringContainsString( "'undo_rows'", $journal_source );
	}
}
