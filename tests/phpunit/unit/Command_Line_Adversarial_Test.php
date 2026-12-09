<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Command_Line;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Attacks on the masking rules: secrets that reach the stored command line
 * although a rule of docs/design.md "The journal" names them.
 *
 * The rule says "the password of a URL (scheme://user:password@host) is
 * masked". Passwords are typed into WP-CLI as they are, not percent-encoded,
 * and PHP's parse_url() takes the last `@` before the path as the end of the
 * user information. Masking too much is the stated safe side.
 */
final class Command_Line_Adversarial_Test extends TestCase {

	public function data_url_passwords_with_reserved_characters() {
		return array(
			'at sign in the password'       => array( 'mysql://wp:p@ssw0rd-QA@db.example.com/wp', 'ssw0rd-QA' ),
			'two at signs in the password'  => array( 'https://admin:a@b@c-QA@example.com/', 'c-QA' ),
			'slash in the password'         => array( 'https://admin:pa/ss-QA@example.com/', 'ss-QA' ),
			'hash in the password'          => array( 'https://admin:pa#ss-QA@example.com/', 'ss-QA' ),
			'question mark in the password' => array( 'https://admin:pa?ss-QA@example.com/', 'ss-QA' ),
			'space in the password'         => array( 'https://admin:pa ss-QA@example.com/', 'ss-QA' ),
		);
	}

	/**
	 * @dataProvider data_url_passwords_with_reserved_characters
	 */
	public function test_no_part_of_a_url_password_with_reserved_characters_is_stored_in_a_positional_argument( $url, $secret_part ) {
		$stored = Command_Line::mask( array( 'search-replace', $url, 'https://example.com' ), array() );

		$this->assertStringNotContainsString( $secret_part, $stored );
	}

	/**
	 * @dataProvider data_url_passwords_with_reserved_characters
	 */
	public function test_no_part_of_a_url_password_with_reserved_characters_is_stored_in_an_associative_value( $url, $secret_part ) {
		$stored = Command_Line::mask( array( 'option', 'update', 'mirror' ), array( 'source' => $url ) );

		$this->assertStringNotContainsString( $secret_part, $stored );
	}

	public function test_a_secret_flag_written_without_an_equals_sign_does_not_store_the_value_that_follows() {
		// `wp user update 1 --user_pass s3cret-QA` is a common typo: WP-CLI
		// parses --user_pass as a flag and the secret as a positional argument.
		$stored = Command_Line::mask( array( 'user', 'update', '1', 's3cret-QA' ), array( 'user_pass' => true ) );

		$this->assertStringNotContainsString( 's3cret-QA', $stored );
	}

	public function test_a_url_password_in_upper_case_scheme_is_masked() {
		$stored = Command_Line::mask( array( 'search-replace', 'HTTPS://admin:Upper-QA@example.com', 'x' ), array() );

		$this->assertStringNotContainsString( 'Upper-QA', $stored );
	}

	public function test_a_url_password_inside_a_longer_text_is_masked() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mirror', 'see ftp://user:Inline-QA@files.example.com/x and more' ), array() );

		$this->assertStringNotContainsString( 'Inline-QA', $stored );
	}

	public function test_several_url_passwords_in_one_argument_are_all_masked() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mirrors', 'https://a:First-QA@one.example.com https://b:Second-QA@two.example.com' ), array() );

		$this->assertStringNotContainsString( 'First-QA', $stored );
		$this->assertStringNotContainsString( 'Second-QA', $stored );
	}

	public function test_secret_words_are_found_in_any_case_and_inside_longer_names() {
		$stored = Command_Line::mask( array( 'config', 'set', 'Stripe_Live_SECRET_Key', 'sk-QA' ), array( 'Api-TOKEN-x' => 'tok-QA' ) );

		$this->assertStringNotContainsString( 'sk-QA', $stored );
		$this->assertStringNotContainsString( 'tok-QA', $stored );
	}

	public function test_a_secret_named_associative_argument_with_an_array_of_values_masks_each() {
		$stored = Command_Line::mask( array( 'x' ), array( 'api_key' => array( 'one-QA', 'two-QA' ) ) );

		$this->assertStringNotContainsString( 'one-QA', $stored );
		$this->assertStringNotContainsString( 'two-QA', $stored );
	}

	public function test_eval_with_a_second_positional_argument_masks_everything_after_eval() {
		$stored = Command_Line::mask( array( 'eval', 'echo 1;', 'extra-QA' ), array() );

		$this->assertSame( 'eval ***', $stored );
	}


	public function test_a_secret_flag_followed_by_a_value_that_starts_with_a_dash_does_not_store_the_value() {
		// WP-CLI reads only `--` as the start of an associative argument, so
		// `-Xy7` after `--user_pass` is a positional argument. Generated
		// passwords often start with a dash.
		$stored = Command_Line::mask(
			array( 'user', 'update', '1', '-Xy7-QA' ),
			array( 'user_pass' => true ),
			array(),
			array( 'user', 'update', '1', '--user_pass', '-Xy7-QA' )
		);

		$this->assertStringNotContainsString( 'Xy7-QA', $stored );
	}

	public function test_a_secret_argument_with_an_empty_value_followed_by_the_value_does_not_store_the_value() {
		// `--user_pass= s3cret` (a space after the equals sign) gives an empty
		// value and the secret as a positional argument.
		$stored = Command_Line::mask(
			array( 'user', 'update', '1', 'EmptyThen-QA' ),
			array( 'user_pass' => '' ),
			array(),
			array( 'user', 'update', '1', '--user_pass=', 'EmptyThen-QA' )
		);

		$this->assertStringNotContainsString( 'EmptyThen-QA', $stored );
	}

	public function test_a_named_secret_with_a_quoted_value_that_contains_spaces_is_masked_whole() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mailer', 'password="correct horse-QA battery"' ), array() );

		$this->assertStringNotContainsString( 'horse-QA', $stored );
	}

	public function test_a_url_password_that_contains_a_scheme_like_part_is_masked_whole() {
		$stored = Command_Line::mask( array( 'search-replace', 'https://admin:Part1-QA://Part2-QA@example.com', 'x' ), array() );

		$this->assertStringNotContainsString( 'Part1-QA', $stored );
		$this->assertStringNotContainsString( 'Part2-QA', $stored );
	}

	public function test_a_protocol_relative_url_with_a_password_is_masked() {
		$stored = Command_Line::mask( array( 'search-replace', '//admin:Relative-QA@old.example.com', '//new.example.com' ), array() );

		$this->assertStringNotContainsString( 'Relative-QA', $stored );
	}


	/**
	 * The positional rule masks everything after an argument with a secret
	 * word. The command words are kept readable, but a secret word in a
	 * command's own name (a plugin's `license activate <key>`) still masks
	 * the key that follows.
	 */
	public function test_a_command_named_with_a_secret_word_still_masks_the_argument_that_follows() {
		$stored = Command_Line::mask( array( 'test-license', 'activate', 'LIC-TEST-123' ), array(), array( 'command_words' => 2 ) );

		$this->assertStringNotContainsString( 'LIC-TEST-123', $stored );
	}

	public function data_named_secrets_with_separator_characters() {
		return array(
			'semicolon in the value' => array( 'password=ab;cd-QA', 'cd-QA' ),
			'ampersand in the value' => array( 'token=p&ss-QA', 'ss-QA' ),
		);
	}

	/**
	 * Passwords contain `;` and `&`. Outside a query string, the end of the
	 * value is not known; masking too much is the stated safe side.
	 *
	 * @dataProvider data_named_secrets_with_separator_characters
	 */
	public function test_a_named_secret_whose_value_contains_a_separator_is_masked_whole( $argument, $secret_part ) {
		$stored = Command_Line::mask( array( 'option', 'update', 'smtp', $argument ), array() );

		$this->assertStringNotContainsString( $secret_part, $stored );
	}
}
