<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Key_Queries;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/stubs/fake-database.php';

/**
 * The text of the before-image and after-image reads: the statement's WHERE
 * is appended after prepare(), in parentheses, and never part of a template;
 * keys are exact literals; every column is named.
 */
final class Before_Image_Test extends TestCase {

	private static function column( $kind, $character_set = null, $collation = null ) {
		return array(
			'kind'          => $kind,
			'character_set' => $character_set,
			'collation'     => $collation,
			'invisible'     => false,
			'generated'     => false,
			'on_update'     => false,
		);
	}

	private static function details( array $columns, array $primary_key ) {
		return array(
			'name'        => 'wp_posts',
			'key'         => 'wp_posts',
			'temporary'   => false,
			'primary_key' => $primary_key,
			'unique_keys' => array(),
			'columns'     => $columns,
			'triggers'    => array(),
			'cascades'    => array(),
		);
	}

	private static function posts() {
		return self::details(
			array(
				'ID'           => self::column( 'integer' ),
				'post_content' => self::column( 'text', 'utf8mb4', 'utf8mb4_unicode_520_ci' ),
			),
			array( 'ID' )
		);
	}

	public function test_a_where_with_placeholder_characters_is_appended_unchanged_in_parentheses() {
		$where = "post_content LIKE '%a%' OR post_title = '%s' OR post_excerpt = '100%%'";

		$first_page = Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', $where, self::posts(), null, 'utf8mb4' );
		$next_page  = Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', $where, self::posts(), array( 'ID' => '500' ), 'utf8mb4' );

		$size = '(IFNULL(LENGTH(`ID`), 0) + IFNULL(LENGTH(`post_content`), 0)) AS undo_command_row_bytes';
		$this->assertSame( "SELECT `ID`, {$size} FROM `wp_posts` WHERE (post_content LIKE '%a%' OR post_title = '%s' OR post_excerpt = '100%%') ORDER BY `ID` LIMIT 500", $first_page );
		$this->assertSame( "SELECT `ID`, {$size} FROM `wp_posts` WHERE (post_content LIKE '%a%' OR post_title = '%s' OR post_excerpt = '100%%') AND (`ID` > 500) ORDER BY `ID` LIMIT 500", $next_page );
	}

	public function test_the_size_of_text_that_the_connection_returns_as_utf8mb4_is_counted_as_it_arrives() {
		$details = self::details(
			array(
				'id'    => self::column( 'integer' ),
				'title' => self::column( 'text', 'latin1', 'latin1_swedish_ci' ),
				'name'  => self::column( 'text', 'ascii', 'ascii_general_ci' ),
				'body'  => self::column( 'text', 'utf8mb3', 'utf8mb3_general_ci' ),
				'data'  => self::column( 'binary' ),
			),
			array( 'id' )
		);

		$this->assertSame(
			'SELECT `id`, (IFNULL(LENGTH(`id`), 0) + IFNULL(LENGTH(CONVERT(`title` USING utf8mb4)), IFNULL(LENGTH(`title`), 0) * 3) + IFNULL(LENGTH(`name`), 0) + IFNULL(LENGTH(`body`), 0) + IFNULL(LENGTH(`data`), 0)) AS undo_command_row_bytes FROM `wp_posts` ORDER BY `id` LIMIT 500',
			Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, $details, null, 'utf8mb4' )
		);
	}

	public function test_without_a_where_the_pages_go_by_key_only() {
		$size = '(IFNULL(LENGTH(`ID`), 0) + IFNULL(LENGTH(`post_content`), 0)) AS undo_command_row_bytes';

		$this->assertSame( "SELECT `ID`, {$size} FROM `wp_posts` ORDER BY `ID` LIMIT 500", Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, self::posts(), null, 'utf8mb4' ) );
		$this->assertSame( "SELECT `ID`, {$size} FROM `wp_posts` WHERE (`ID` > 500) ORDER BY `ID` LIMIT 500", Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, self::posts(), array( 'ID' => '500' ), 'utf8mb4' ) );
	}

	public function test_an_integer_key_above_php_integer_range_stays_exact() {
		$this->assertStringContainsString(
			'(`ID` > 18446744073709551615)',
			Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, self::posts(), array( 'ID' => '18446744073709551615' ), 'utf8mb4' )
		);
	}

	public function test_a_composite_key_continues_in_the_expanded_form_and_text_keeps_its_collation() {
		$details = self::details(
			array(
				'post_id' => self::column( 'integer' ),
				'name'    => self::column( 'text', 'latin1', 'latin1_swedish_ci' ),
				'amount'  => self::column( 'decimal' ),
			),
			array( 'post_id', 'name', 'amount' )
		);

		$query = Key_Queries::key_page_query(
			new Fake_Database(),
			'`wp_t`',
			'a = 1',
			$details,
			array(
				'post_id' => '7',
				'name'    => "x'y",
				'amount'  => '-12.50',
			),
			'utf8mb4'
		);

		$name = "CONVERT(CONVERT(UNHEX('782779') USING utf8mb4) USING latin1) COLLATE latin1_swedish_ci";
		$this->assertStringContainsString( "WHERE (a = 1) AND (`post_id` > 7 OR (`post_id` = 7 AND (`name` > {$name} OR (`name` = {$name} AND (`amount` > -12.50))))) ORDER BY `post_id`, `name`, `amount` LIMIT 500", $query );
	}

	public function test_rows_by_key_are_read_with_every_column_named_and_a_limit() {
		$details = self::details(
			array(
				'ID'    => self::column( 'integer' ),
				'score' => self::column( 'float' ),
			),
			array( 'ID' )
		);

		$this->assertSame(
			'SELECT `ID`, CAST(`score` AS DOUBLE) AS `score` FROM `wp_main`.`wp_posts` WHERE `ID` IN (1, 2) LIMIT 2',
			Key_Queries::by_key_query( new Fake_Database(), '`wp_main`.`wp_posts`', $details, array( array( 'ID' => '1' ), array( 'ID' => '2' ) ), 'row', 'utf8mb4' )
		);
		$this->assertSame(
			'SELECT `ID` FROM `wp_main`.`wp_posts` WHERE `ID` IN (1) LIMIT 1',
			Key_Queries::by_key_query( new Fake_Database(), '`wp_main`.`wp_posts`', $details, array( array( 'ID' => '1' ) ), 'key', 'utf8mb4' )
		);
	}

	public function test_composite_keys_are_matched_column_by_column() {
		$details = self::details(
			array(
				'a' => self::column( 'integer' ),
				'b' => self::column( 'integer' ),
			),
			array( 'a', 'b' )
		);

		$this->assertSame(
			'SELECT `a`, `b` FROM `t` WHERE ((`a` = 9223372036854775808 AND `b` = 1) OR (`a` = 9223372036854775809 AND `b` = 2)) LIMIT 2',
			Key_Queries::by_key_query(
				new Fake_Database(),
				'`t`',
				$details,
				array(
					array(
						'a' => '9223372036854775808',
						'b' => '1',
					),
					array(
						'a' => '9223372036854775809',
						'b' => '2',
					),
				),
				'key',
				'utf8mb4'
			)
		);
	}

	public function test_binary_key_bytes_are_sent_as_hex() {
		$details = self::details( array( 'k' => self::column( 'binary' ) ), array( 'k' ) );

		$this->assertStringContainsString(
			"WHERE (`k` > UNHEX('00ff')) ORDER BY `k` LIMIT 500",
			Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, $details, array( 'k' => "\x00\xff" ), 'utf8mb4' )
		);
	}

	public function test_an_integer_key_value_of_another_shape_is_refused() {
		$this->expectException( \RuntimeException::class );

		Key_Queries::key_page_query( new Fake_Database(), '`wp_posts`', null, self::posts(), array( 'ID' => '1 OR 1=1' ), 'utf8mb4' );
	}
}
