<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Command_Line;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The masking rules of docs/design.md "The journal": one test per rule, with
 * the cases where a harmless value is masked too.
 */
final class Command_Line_Test extends TestCase {

	public function test_plain_arguments_are_stored_as_typed() {
		$this->assertSame(
			'option update blogname Example',
			Command_Line::mask( array( 'option', 'update', 'blogname', 'Example' ), array() )
		);
	}

	public function test_values_with_spaces_or_quotes_are_quoted_for_the_shell() {
		$this->assertSame(
			"option update blogname 'My Site' 'it'\\''s'",
			Command_Line::mask( array( 'option', 'update', 'blogname', 'My Site', "it's" ), array() )
		);
	}

	public function test_empty_value_is_shown_as_empty_quotes() {
		$this->assertSame( "option update blogname ''", Command_Line::mask( array( 'option', 'update', 'blogname', '' ), array() ) );
	}

	public function test_associative_flags_and_values_are_kept() {
		$this->assertSame(
			'post list --post_type=page --format=ids --no-paging --porcelain',
			Command_Line::mask(
				array( 'post', 'list' ),
				array(
					'post_type' => 'page',
					'format'    => 'ids',
					'paging'    => false,
					'porcelain' => true,
				)
			)
		);
	}

	public function data_secret_associative_names() {
		return array(
			'pass'           => array( 'user_pass' ),
			'pwd'            => array( 'dbpwd' ),
			'key'            => array( 'api-key' ),
			'token'          => array( 'access_token' ),
			'secret'         => array( 'client_secret' ),
			'salt'           => array( 'salt' ),
			'credential'     => array( 'credentials' ),
			'upper case'     => array( 'DB_PASSWORD' ),
			'mixed case'     => array( 'ApiToken' ),
			'over-masked ok' => array( 'meta_key' ),
		);
	}

	/**
	 * @dataProvider data_secret_associative_names
	 */
	public function test_associative_argument_named_like_a_secret_is_masked( $name ) {
		$this->assertSame(
			'user update 1 --' . $name . '=***',
			Command_Line::mask( array( 'user', 'update', '1' ), array( $name => 'hunter2 with spaces' ) )
		);
	}

	public function test_secret_flag_without_value_is_kept_as_a_flag_and_the_values_after_it_are_masked() {
		// The value of `--send-key secret` ends up as a positional argument; without the raw line it cannot be told apart.
		$this->assertSame( 'user *** *** --send-key', Command_Line::mask( array( 'user', 'create', 'bob' ), array( 'send-key' => true ) ) );
		$this->assertSame(
			'user create bob --send-key',
			Command_Line::mask( array( 'user', 'create', 'bob' ), array( 'send-key' => true ), array(), array( 'user', 'create', 'bob', '--send-key' ) )
		);
	}

	public function test_repeated_associative_argument_masks_every_value() {
		$this->assertSame(
			'x --api_key=*** --api_key=***',
			Command_Line::mask( array( 'x' ), array( 'api_key' => array( 'first', 'second' ) ) )
		);
	}

	public function test_positional_arguments_after_a_secret_word_are_masked() {
		$this->assertSame( 'option update my_api_key ***', Command_Line::mask( array( 'option', 'update', 'my_api_key', 'sk-live-123' ), array() ) );
		$this->assertSame( 'user meta update 1 api_token ***', Command_Line::mask( array( 'user', 'meta', 'update', '1', 'api_token', 'abc' ), array() ) );
		$this->assertSame( 'config set DB_PASSWORD ***', Command_Line::mask( array( 'config', 'set', 'DB_PASSWORD', 'hunter2' ), array() ) );
	}

	public function test_every_positional_argument_after_the_first_secret_word_is_masked() {
		$this->assertSame(
			'user application-password *** *** ***',
			Command_Line::mask( array( 'user', 'application-password', 'create', '1', 'myapp' ), array() )
		);
	}

	public function test_positional_secret_word_does_not_mask_associative_arguments_by_itself() {
		$this->assertSame(
			'config set DB_PASSWORD *** --type=constant',
			Command_Line::mask( array( 'config', 'set', 'DB_PASSWORD', 'hunter2' ), array( 'type' => 'constant' ) )
		);
	}

	public function test_eval_code_is_masked_as_a_whole() {
		$this->assertSame( 'eval ***', Command_Line::mask( array( 'eval', 'update_option( "blogname", "x" );' ), array() ) );
	}

	public function test_eval_keeps_its_associative_arguments_masked_by_the_same_rules() {
		$this->assertSame(
			'eval *** --skip-wordpress --token=***',
			Command_Line::mask(
				array( 'eval', 'echo 1;' ),
				array(
					'skip-wordpress' => true,
					'token'          => 'abc',
				)
			)
		);
	}

	public function test_eval_file_path_is_not_masked() {
		$this->assertSame( 'eval-file migrate.php', Command_Line::mask( array( 'eval-file', 'migrate.php' ), array() ) );
	}

	public function test_url_password_is_masked_in_a_positional_argument() {
		$this->assertSame(
			'search-replace https://user:***@old.example.com https://example.com',
			Command_Line::mask( array( 'search-replace', 'https://user:hunter2@old.example.com', 'https://example.com' ), array() )
		);
	}

	public function test_url_password_is_masked_in_an_associative_value() {
		$this->assertSame(
			'import --from=ftp://admin:***@example.com/file.xml',
			Command_Line::mask( array( 'import' ), array( 'from' => 'ftp://admin:p4ss@example.com/file.xml' ) )
		);
	}

	public function test_url_user_information_without_a_colon_is_masked_as_a_token() {
		$this->assertSame(
			'option update siteurl https://***@example.com:8080/path',
			Command_Line::mask( array( 'option', 'update', 'siteurl', 'https://ghp_token123@example.com:8080/path' ), array() )
		);
	}

	public function test_url_without_user_information_is_kept() {
		$this->assertSame(
			'option update siteurl https://example.com:8080/path',
			Command_Line::mask( array( 'option', 'update', 'siteurl', 'https://example.com:8080/path' ), array() )
		);
	}

	public function test_url_password_with_an_at_sign_is_masked_up_to_the_last_at_sign() {
		$this->assertSame(
			'option update mirror mysql://wp:***@db.example.com/wp',
			Command_Line::mask( array( 'option', 'update', 'mirror', 'mysql://wp:p@ss@db.example.com/wp' ), array() )
		);
	}

	public function test_two_urls_in_one_argument_keep_their_hosts() {
		$this->assertSame(
			"option update mirrors 'https://a:***@one.example.com https://b:***@two.example.com'",
			Command_Line::mask( array( 'option', 'update', 'mirrors', 'https://a:one@one.example.com https://b:two@two.example.com' ), array() )
		);
	}

	public function test_a_secret_name_with_a_value_inside_an_argument_is_masked() {
		$this->assertSame(
			'eval-file deploy.php api_token=*** ***',
			Command_Line::mask( array( 'eval-file', 'deploy.php', 'api_token=tok_live_123', 'stage=live' ), array() )
		);
	}

	public function test_a_secret_query_parameter_in_an_associative_value_is_masked() {
		$this->assertSame(
			"plugin install --source='https://example.com/pro.zip?license=***&ref=docs'",
			Command_Line::mask( array( 'plugin', 'install' ), array( 'source' => 'https://example.com/pro.zip?license=ABCD&ref=docs' ) )
		);
	}

	public function data_added_secret_words() {
		return array(
			'auth'    => array( 'auth' ),
			'private' => array( 'private_value' ),
			'license' => array( 'license' ),
			'licence' => array( 'licence' ),
			'dsn'     => array( 'dsn' ),
			'cookie'  => array( 'cookie' ),
			'session' => array( 'session_id' ),
		);
	}

	/**
	 * @dataProvider data_added_secret_words
	 */
	public function test_added_secret_words_mask_associative_values( $name ) {
		$this->assertSame( 'x --' . $name . '=***', Command_Line::mask( array( 'x' ), array( $name => 'value' ) ) );
	}

	public function test_a_secret_flag_without_a_value_masks_the_value_typed_after_it() {
		$this->assertSame(
			'user update 1 *** --display_name=QA --user_pass',
			Command_Line::mask(
				array( 'user', 'update', '1', 's3cret' ),
				array(
					'display_name' => 'QA',
					'user_pass'    => true,
				),
				array(),
				array( '--path=/srv/www', 'user', 'update', '1', '--display_name=QA', '--user_pass', 's3cret' )
			)
		);
	}

	public function test_a_secret_flag_without_a_value_masks_every_positional_argument_after_the_first_when_the_raw_line_is_unknown() {
		$this->assertSame(
			'user *** *** *** --user_pass',
			Command_Line::mask( array( 'user', 'update', '1', 's3cret' ), array( 'user_pass' => true ) )
		);
	}

	public function test_arguments_marked_sensitive_in_the_synopsis_are_masked() {
		$this->assertSame(
			'test-command one *** *** --code=*** --label=x',
			Command_Line::mask(
				array( 'test-command', 'one', 'two', 'three' ),
				array(
					'code'  => 'abc',
					'label' => 'x',
				),
				array(
					'assoc'           => array( 'code' ),
					'positional_from' => 2,
				)
			)
		);
	}

	public function test_bytes_that_are_not_utf8_are_replaced_with_a_visible_substitute() {
		$this->assertSame( "option update blogname 'caf\u{FFFD}'", Command_Line::mask( array( 'option', 'update', 'blogname', "caf\xE9" ), array() ) );
		$this->assertSame( "x '\u{FFFD}(ok'", Command_Line::mask( array( 'x', "\xC3\x28ok" ), array() ) );
		$this->assertSame( "x '\u{FFFD}\u{FFFD}'", Command_Line::mask( array( 'x', "\xED\xA0" ), array() ) );
	}

	public function test_valid_multibyte_text_is_kept() {
		$this->assertSame( "option update blogname 'Zürich 😀'", Command_Line::mask( array( 'option', 'update', 'blogname', 'Zürich 😀' ), array() ) );
	}

	public function test_cut_keeps_whole_characters_and_marks_the_cut() {
		$this->assertSame( 'abc [cut]', Command_Line::cut( 'abcdefghijklmnop', 9 ) );
		$this->assertSame( 'ab [cut]', Command_Line::cut( 'abü' . str_repeat( 'x', 20 ), 9 ) );
		$this->assertSame( 'short', Command_Line::cut( 'short', 9 ) );
	}

	public function test_value_that_does_not_look_like_a_secret_is_stored_as_typed() {
		$this->assertSame(
			'option update settings \'{"key":"value"}\' --format=json',
			Command_Line::mask( array( 'option', 'update', 'settings', '{"key":"value"}' ), array( 'format' => 'json' ) )
		);
	}

	public function test_no_arguments_gives_an_empty_line() {
		$this->assertSame( '', Command_Line::mask( array(), array() ) );
	}

	public function test_command_words_stay_readable_but_a_secret_word_in_them_masks_what_follows() {
		$this->assertSame(
			'user session destroy *** --all',
			Command_Line::mask( array( 'user', 'session', 'destroy', '1' ), array( 'all' => true ), array( 'command_words' => 3 ) )
		);
	}

	public function test_without_known_command_words_a_secret_word_in_the_command_name_masks_what_follows() {
		$this->assertSame( 'user session *** ***', Command_Line::mask( array( 'user', 'session', 'destroy', '1' ), array() ) );
	}

	public function test_a_secret_flag_without_a_value_masks_after_the_command_words_when_the_raw_line_is_unknown() {
		$this->assertSame(
			'user update *** *** --user_pass',
			Command_Line::mask( array( 'user', 'update', '1', 's3cret' ), array( 'user_pass' => true ), array( 'command_words' => 2 ) )
		);
	}

	public function test_a_header_like_secret_is_masked_to_the_end_of_the_argument() {
		$this->assertSame(
			"http get 'Authorization: ***'",
			Command_Line::mask( array( 'http', 'get', 'Authorization: Bearer abc def' ), array() )
		);
	}

	public function test_spaces_around_the_equals_sign_and_inside_the_value_are_masked() {
		$this->assertSame(
			"x 'db_password = ***'",
			Command_Line::mask( array( 'x', 'db_password = two words' ), array() )
		);
		$this->assertSame(
			"x 'password=***&next=1'",
			Command_Line::mask( array( 'x', "password='a b'&next=1" ), array() )
		);
	}

	public function test_a_named_secret_outside_a_query_string_runs_to_the_end_of_the_argument() {
		$this->assertSame( 'x password=***', Command_Line::mask( array( 'x', 'password=ab;cd&ef gh' ), array() ) );
	}

	public function test_a_named_secret_inside_a_url_query_string_ends_at_the_next_parameter() {
		$this->assertSame(
			"x 'https://example.com/a?token=***&page=2'",
			Command_Line::mask( array( 'x', 'https://example.com/a?token=abc&page=2' ), array() )
		);
	}

	public function test_a_quoted_secret_with_an_escaped_quote_is_masked_to_its_real_closing_quote() {
		$this->assertSame(
			"x 'password=*** next'",
			Command_Line::mask( array( 'x', 'password="ab\\"cd-QA" next' ), array() )
		);
		$this->assertStringNotContainsString( 'cd-QA', Command_Line::mask( array( 'x', "password='ab\\'cd-QA'" ), array() ) );
	}
}
