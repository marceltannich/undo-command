<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Command_Line;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Secrets that the masking rules of docs/design.md "The journal" are meant to
 * catch, in shapes people type.
 */
final class Command_Line_Masking_Gaps_Test extends TestCase {

	public function data_url_passwords_with_reserved_characters() {
		return array(
			'@ in the password' => array( 'mysql://admin:p@ssw0rd@db.example.com/wp', 'ssw0rd' ),
			'/ in the password' => array( 'https://admin:pa/ss@example.com/backup.zip', 'pa/ss' ),
			'# in the password' => array( 'https://admin:pa#ss@example.com/backup.zip', 'pa#ss' ),
			'? in the password' => array( 'https://admin:pa?ss@example.com/backup.zip', 'pa?ss' ),
		);
	}

	/**
	 * @dataProvider data_url_passwords_with_reserved_characters
	 */
	public function test_url_password_with_a_reserved_character_is_masked_in_a_positional_argument( $url, $secret ) {
		$masked = Command_Line::mask( array( 'plugin', 'install', $url ), array() );

		$this->assertStringNotContainsString( $secret, $masked );
	}

	/**
	 * @dataProvider data_url_passwords_with_reserved_characters
	 */
	public function test_url_password_with_a_reserved_character_is_masked_in_an_associative_value( $url, $secret ) {
		$masked = Command_Line::mask( array( 'import', 'run' ), array( 'source' => $url ) );

		$this->assertStringNotContainsString( $secret, $masked );
	}

	public function test_url_password_without_a_user_name_is_masked() {
		$this->assertSame(
			'cache set-url redis://:***@cache.example.com:6379',
			Command_Line::mask( array( 'cache', 'set-url', 'redis://:hunter2@cache.example.com:6379' ), array() )
		);
	}

	public function test_licence_key_in_the_query_string_of_a_plugin_url_is_masked() {
		// The argument that contains the secret word is itself the secret here.
		$masked = Command_Line::mask(
			array( 'plugin', 'install', 'https://example.com/download/pro.zip?license_key=ABCD-1234-SECRET' ),
			array( 'activate' => true )
		);

		$this->assertStringNotContainsString( 'ABCD-1234-SECRET', $masked );
	}

	public function test_a_name_value_pair_in_one_positional_argument_is_masked() {
		$masked = Command_Line::mask( array( 'eval-file', 'deploy.php', 'api_token=tok_live_123' ), array() );

		$this->assertStringNotContainsString( 'tok_live_123', $masked );
	}

	public function test_a_secret_word_in_a_value_masks_the_positional_arguments_after_it() {
		$this->assertSame(
			'user meta update 1 api_token ***',
			Command_Line::mask( array( 'user', 'meta', 'update', '1', 'api_token', 'tok_live_123' ), array() )
		);
	}

	public function test_a_secret_typed_after_command_words_that_contain_a_secret_word_is_masked() {
		// A third-party command such as `example-pro license activate <key>` rarely marks its synopsis `sensitive`.
		$masked = Command_Line::mask(
			array( 'example-pro', 'license', 'activate', 'ABCD-1234-SECRET' ),
			array(),
			array(
				'assoc'           => array(),
				'positional_from' => null,
				'command_words'   => 3,
			)
		);

		$this->assertStringNotContainsString( 'ABCD-1234-SECRET', $masked );
	}
}
