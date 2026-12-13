<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Restore_Session;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The session check before a restore: the recorder's refused modes and character sets, results in utf8mb4,
 * EMPTY_STRING_IS_NULL, and an isolation level that locks a missing key.
 */
final class Restorer_Session_Test extends TestCase {

	private static function session( array $values = array() ) {
		return array_merge(
			array(
				'sql_mode'                 => 'NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO',
				'character_set_client'     => 'utf8mb4',
				'character_set_connection' => 'utf8mb4',
				'character_set_results'    => 'utf8mb4',
				'database_name'            => 'wordpress',
				'transaction_isolation'    => 'REPEATABLE-READ',
			),
			$values
		);
	}

	public function test_wordpress_default_session_is_accepted() {
		$this->assertSame( '', Restore_Session::refusal( self::session() ) );
	}

	public function data_refused_sessions() {
		return array(
			'NO_BACKSLASH_ESCAPES'          => array( array( 'sql_mode' => 'NO_BACKSLASH_ESCAPES' ), 'SQL mode' ),
			'ANSI_QUOTES'                   => array( array( 'sql_mode' => 'ANSI_QUOTES,STRICT_ALL_TABLES' ), 'SQL mode' ),
			'ORACLE'                        => array( array( 'sql_mode' => 'oracle' ), 'SQL mode' ),
			'client character set cp932'    => array( array( 'character_set_client' => 'cp932' ), 'character set' ),
			'connection character set big5' => array( array( 'character_set_connection' => 'big5' ), 'character set' ),
			'results in latin1'             => array( array( 'character_set_results' => 'latin1' ), 'utf8mb4' ),
			'results not converted'         => array( array( 'character_set_results' => '' ), 'utf8mb4' ),
			'no database selected'          => array( array( 'database_name' => '' ), 'no database' ),
			'EMPTY_STRING_IS_NULL'          => array( array( 'sql_mode' => 'STRICT_TRANS_TABLES,EMPTY_STRING_IS_NULL' ), 'EMPTY_STRING_IS_NULL' ),
			'empty_string_is_null in lower' => array( array( 'sql_mode' => 'empty_string_is_null' ), 'EMPTY_STRING_IS_NULL' ),
			'READ-COMMITTED'                => array( array( 'transaction_isolation' => 'READ-COMMITTED' ), 'READ-COMMITTED' ),
			'READ-UNCOMMITTED'              => array( array( 'transaction_isolation' => 'READ-UNCOMMITTED' ), 'READ-UNCOMMITTED' ),
			'isolation level unknown'       => array( array( 'transaction_isolation' => '' ), 'isolation level' ),
		);
	}

	/**
	 * @dataProvider data_refused_sessions
	 */
	public function test_a_session_the_recorder_refuses_is_refused( $values, $named ) {
		$this->assertStringContainsString( $named, Restore_Session::refusal( self::session( $values ) ) );
	}

	public function test_serializable_is_accepted() {
		$this->assertSame( '', Restore_Session::refusal( self::session( array( 'transaction_isolation' => 'SERIALIZABLE' ) ) ) );
	}
}
