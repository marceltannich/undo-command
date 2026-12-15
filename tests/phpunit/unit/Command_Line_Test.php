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
			'user update 1 *** --display_name=Editor --user_pass',
			Command_Line::mask(
				array( 'user', 'update', '1', 's3cret' ),
				array(
					'display_name' => 'Editor',
					'user_pass'    => true,
				),
				array(),
				array( '--path=/srv/www', 'user', 'update', '1', '--display_name=Editor', '--user_pass', 's3cret' )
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
			'option update smtp \'{"host":"x","port":587}\' --format=json',
			Command_Line::mask( array( 'option', 'update', 'smtp', '{"host":"x","port":587}' ), array( 'format' => 'json' ) )
		);
	}

	public function data_quoted_secret_names() {
		return array(
			'json with a secret key'        => array( array( 'option', 'update', 'mailer', '{"smtp_pass":"hunter2","host":"x"}' ), 'option update mailer \'{"smtp_pass":***,"host":"x"}\'' ),
			'space after the colon'         => array( array( 'option', 'update', 'x', '{"apiKey": "abc"}' ), 'option update x \'{"apiKey": ***}\'' ),
			'json key named key'            => array( array( 'option', 'update', 'settings', '{"key":"value"}' ), 'option update settings \'{"key":***}\'' ),
			'nested object runs to the end' => array( array( 'option', 'update', 'x', '{"auth":{"user":"a","pass":"b"}}' ), 'option update x \'{"auth":***\'' ),
			'single quoted name'            => array( array( 'x', "'api_key' = 'x'" ), "x ''\\''api_key'\\'' = ***'" ),
		);
	}

	/**
	 * @dataProvider data_quoted_secret_names
	 */
	public function test_a_secret_name_in_quotes_masks_its_value( $arguments, $expected ) {
		$this->assertSame( $expected, Command_Line::mask( $arguments, array() ) );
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
			Command_Line::mask( array( 'x', 'password="ab\\"cd-Z9" next' ), array() )
		);
		$this->assertStringNotContainsString( 'cd-Z9', Command_Line::mask( array( 'x', "password='ab\\'cd-Z9'" ), array() ) );
	}

	// Secrets in shapes people type. Passwords are typed into WP-CLI as they
	// are, not percent-encoded, and parse_url() takes the last `@` before the
	// path as the end of the user information. Masking too much is the
	// stated safe side.

	public function data_url_passwords_with_reserved_characters() {
		return array(
			'at sign in the password'       => array( 'mysql://wp:p@ssw0rd-Z9@db.example.com/wp', 'ssw0rd-Z9' ),
			'two at signs in the password'  => array( 'https://admin:a@b@c-Z9@example.com/', 'c-Z9' ),
			'slash in the password'         => array( 'https://admin:pa/ss-Z9@example.com/', 'ss-Z9' ),
			'hash in the password'          => array( 'https://admin:pa#ss-Z9@example.com/', 'ss-Z9' ),
			'question mark in the password' => array( 'https://admin:pa?ss-Z9@example.com/', 'ss-Z9' ),
			'space in the password'         => array( 'https://admin:pa ss-Z9@example.com/', 'ss-Z9' ),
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

	public function test_no_part_of_a_url_password_with_a_slash_is_stored_when_a_path_follows_the_host() {
		$stored = Command_Line::mask( array( 'plugin', 'install', 'https://admin:Left9/Right9@example.com/files/backup.zip' ), array() );

		$this->assertStringNotContainsString( 'Left9', $stored );
		$this->assertStringNotContainsString( 'Right9', $stored );
	}

	public function test_a_secret_flag_written_without_an_equals_sign_does_not_store_the_value_that_follows() {
		// `wp user update 1 --user_pass s3cret-Z9` is a common typo: WP-CLI
		// parses --user_pass as a flag and the secret as a positional argument.
		$stored = Command_Line::mask( array( 'user', 'update', '1', 's3cret-Z9' ), array( 'user_pass' => true ) );

		$this->assertStringNotContainsString( 's3cret-Z9', $stored );
	}

	public function test_a_url_password_in_upper_case_scheme_is_masked() {
		$stored = Command_Line::mask( array( 'search-replace', 'HTTPS://admin:Upper-Z9@example.com', 'x' ), array() );

		$this->assertStringNotContainsString( 'Upper-Z9', $stored );
	}

	public function test_a_url_password_inside_a_longer_text_is_masked() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mirror', 'see ftp://user:Inline-Z9@files.example.com/x and more' ), array() );

		$this->assertStringNotContainsString( 'Inline-Z9', $stored );
	}

	public function test_several_url_passwords_in_one_argument_are_all_masked() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mirrors', 'https://a:First-Z9@one.example.com https://b:Second-Z9@two.example.com' ), array() );

		$this->assertStringNotContainsString( 'First-Z9', $stored );
		$this->assertStringNotContainsString( 'Second-Z9', $stored );
	}

	public function test_secret_words_are_found_in_any_case_and_inside_longer_names() {
		$stored = Command_Line::mask( array( 'config', 'set', 'Stripe_Live_SECRET_Key', 'sk-Z9' ), array( 'Api-TOKEN-x' => 'tok-Z9' ) );

		$this->assertStringNotContainsString( 'sk-Z9', $stored );
		$this->assertStringNotContainsString( 'tok-Z9', $stored );
	}

	public function test_a_secret_named_associative_argument_with_an_array_of_values_masks_each() {
		$stored = Command_Line::mask( array( 'x' ), array( 'api_key' => array( 'one-Z9', 'two-Z9' ) ) );

		$this->assertStringNotContainsString( 'one-Z9', $stored );
		$this->assertStringNotContainsString( 'two-Z9', $stored );
	}

	public function test_eval_with_a_second_positional_argument_masks_everything_after_eval() {
		$stored = Command_Line::mask( array( 'eval', 'echo 1;', 'extra-Z9' ), array() );

		$this->assertSame( 'eval ***', $stored );
	}

	public function test_a_secret_flag_followed_by_a_value_that_starts_with_a_dash_does_not_store_the_value() {
		// WP-CLI reads only `--` as the start of an associative argument, so
		// `-Xy7` after `--user_pass` is a positional argument. Generated
		// passwords often start with a dash.
		$stored = Command_Line::mask(
			array( 'user', 'update', '1', '-Xy7-Z9' ),
			array( 'user_pass' => true ),
			array(),
			array( 'user', 'update', '1', '--user_pass', '-Xy7-Z9' )
		);

		$this->assertStringNotContainsString( 'Xy7-Z9', $stored );
	}

	public function test_a_secret_argument_with_an_empty_value_followed_by_the_value_does_not_store_the_value() {
		// `--user_pass= s3cret` (a space after the equals sign) gives an empty
		// value and the secret as a positional argument.
		$stored = Command_Line::mask(
			array( 'user', 'update', '1', 'EmptyThen-Z9' ),
			array( 'user_pass' => '' ),
			array(),
			array( 'user', 'update', '1', '--user_pass=', 'EmptyThen-Z9' )
		);

		$this->assertStringNotContainsString( 'EmptyThen-Z9', $stored );
	}

	public function test_a_named_secret_with_a_quoted_value_that_contains_spaces_is_masked_whole() {
		$stored = Command_Line::mask( array( 'option', 'update', 'mailer', 'password="correct horse-Z9 battery"' ), array() );

		$this->assertStringNotContainsString( 'horse-Z9', $stored );
	}

	public function test_a_url_password_that_contains_a_scheme_like_part_is_masked_whole() {
		$stored = Command_Line::mask( array( 'search-replace', 'https://admin:Part1-Z9://Part2-Z9@example.com', 'x' ), array() );

		$this->assertStringNotContainsString( 'Part1-Z9', $stored );
		$this->assertStringNotContainsString( 'Part2-Z9', $stored );
	}

	public function test_a_protocol_relative_url_with_a_password_is_masked() {
		$stored = Command_Line::mask( array( 'search-replace', '//admin:Relative-Z9@old.example.com', '//new.example.com' ), array() );

		$this->assertStringNotContainsString( 'Relative-Z9', $stored );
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
			'semicolon in the value' => array( 'password=ab;cd-Z9', 'cd-Z9' ),
			'ampersand in the value' => array( 'token=p&ss-Z9', 'ss-Z9' ),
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

	public function test_a_newline_before_the_separator_of_a_named_secret_does_not_store_the_value() {
		$this->assertSame(
			"option update x 'smtp_pass\n=***'",
			Command_Line::mask( array( 'option', 'update', 'x', "smtp_pass\n=hunter2" ), array() )
		);
		$this->assertSame(
			"option update x 'smtp_pass:\n***'",
			Command_Line::mask( array( 'option', 'update', 'x', "smtp_pass:\nhunter2" ), array() )
		);
	}

	public function test_a_php_serialized_secret_key_masks_the_rest_of_the_argument() {
		$this->assertSame(
			"option update mailer 'a:1:{s:9:\"smtp_pass\";***'",
			Command_Line::mask( array( 'option', 'update', 'mailer', 'a:1:{s:9:"smtp_pass";s:7:"hunter2";}' ), array() )
		);
	}

	public function test_a_tag_named_like_a_secret_masks_the_rest_of_the_argument() {
		$this->assertSame(
			"option update x '<password>***'",
			Command_Line::mask( array( 'option', 'update', 'x', '<password>hunter2</password>' ), array() )
		);
		$this->assertSame(
			"option update x '<cfg><api_key type=\"live\">***'",
			Command_Line::mask( array( 'option', 'update', 'x', '<cfg><api_key type="live">abc</api_key></cfg>' ), array() )
		);
	}

	public function test_a_bearer_token_without_a_header_name_is_masked() {
		$this->assertSame(
			"post meta update 1 hdr 'Bearer ***'",
			Command_Line::mask( array( 'post', 'meta', 'update', '1', 'hdr', 'Bearer abc.def' ), array() )
		);
		$this->assertSame(
			"x 'use bEaReR\t***'",
			Command_Line::mask( array( 'x', "use bEaReR\tabc.def" ), array() )
		);
	}

	public function test_a_signed_url_does_not_store_its_signature() {
		$this->assertSame(
			"plugin install 'https://s3.amazonaws.com/b/p.zip?X-Amz-Signature=***&X-Amz-Expires=3'",
			Command_Line::mask( array( 'plugin', 'install', 'https://s3.amazonaws.com/b/p.zip?X-Amz-Signature=deadbeef&X-Amz-Expires=3' ), array() )
		);
	}

	public function data_values_that_stay_readable() {
		return array(
			'html content'          => array( array( 'post', 'create' ), array( 'post_content' => '<p>Hello</p>' ), "post create --post_content='<p>Hello</p>'" ),
			'json without a secret' => array( array( 'option', 'update', 'smtp', '{"host":"x","port":587}' ), array(), 'option update smtp \'{"host":"x","port":587}\'' ),
			'word with sig in it'   => array( array( 'option', 'update', 'theme_design', 'dark' ), array(), 'option update theme_design dark' ),
			'bearer inside a word'  => array( array( 'option', 'update', 'role', 'cupbearer' ), array(), 'option update role cupbearer' ),
			'serialized no secret'  => array( array( 'option', 'update', 'x', 'a:1:{s:4:"host";s:1:"x";}' ), array(), 'option update x \'a:1:{s:4:"host";s:1:"x";}\'' ),
		);
	}

	/**
	 * @dataProvider data_values_that_stay_readable
	 */
	public function test_values_without_a_secret_stay_readable( $arguments, $assoc_args, $expected ) {
		$this->assertSame( $expected, Command_Line::mask( $arguments, $assoc_args ) );
	}
}
