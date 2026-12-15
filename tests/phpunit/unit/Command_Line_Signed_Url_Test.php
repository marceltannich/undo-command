<?php

namespace Tannich\Undo_Command\Tests\Unit;

use Tannich\Undo_Command\Command_Line;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Signatures of signed URLs whose parameter name holds no secret word.
 */
final class Command_Line_Signed_Url_Test extends TestCase {

	public function test_the_signature_of_an_azure_shared_access_signature_url_is_not_stored() {
		$line = Command_Line::mask( array( 'media', 'import', 'https://account.blob.core.windows.net/c/f.jpg?sv=2020-08-04&se=2026-12-31&sp=r&sig=AzureSecretZ9' ), array() );
		$this->assertStringNotContainsString( 'AzureSecretZ9', $line );
		$this->assertStringContainsString( 'account.blob.core.windows.net', $line );
	}

	public function test_options_named_sig_or_pw_are_masked() {
		$this->assertSame(
			'example run --sig=*** --PW=***',
			Command_Line::mask(
				array( 'example', 'run' ),
				array(
					'sig' => 'SigSecret1',
					'PW'  => 'PwSecret1',
				)
			)
		);
	}

	public function test_parameters_named_sig_or_pw_are_masked_in_values() {
		$line = Command_Line::mask( array( 'option', 'update', 'feed', 'https://example.com/f?user=me&pw=PwSecret2&x=1' ), array( 'config' => 'sig: SigSecret2' ) );
		$this->assertStringNotContainsString( 'PwSecret2', $line );
		$this->assertStringNotContainsString( 'SigSecret2', $line );
		$this->assertStringContainsString( 'user=me', $line );
		$this->assertStringContainsString( 'x=1', $line );
	}

	public function test_longer_names_that_only_start_with_sig_or_pw_are_not_masked() {
		$line = Command_Line::mask(
			array( 'example', 'run' ),
			array(
				'signal' => 'term',
				'pwa'    => 'on',
				'url'    => 'https://example.com/?design=1&pwned=no',
			)
		);
		$this->assertStringNotContainsString( '***', $line );
		$this->assertStringContainsString( '--signal=term --pwa=on', $line );
		$this->assertStringContainsString( 'pwned=no', $line );
	}

	public function data_names_that_end_in_pw_or_sig_after_a_separator() {
		return array(
			'option with an underscore prefix' => array( array( 'example', 'run' ), array( 'db_pw' => 'PwSecret3' ), 'PwSecret3' ),
			'option with a hyphen prefix'      => array( array( 'example', 'run' ), array( 'smtp-pw' => 'PwSecret4' ), 'PwSecret4' ),
			'name and colon in a value'        => array( array( 'option', 'update', 'x', 'smtp_pw: PwSecret5' ), array(), 'PwSecret5' ),
			'json key'                         => array( array( 'option', 'update', 'x', '{"user_pw":"PwSecret6"}' ), array(), 'PwSecret6' ),
			'query parameter api_sig'          => array( array( 'media', 'import', 'https://example.com/f.jpg?api_key_id=1&api_sig=SigSecret3' ), array(), 'SigSecret3' ),
		);
	}

	/**
	 * @dataProvider data_names_that_end_in_pw_or_sig_after_a_separator
	 */
	public function test_names_that_end_in_pw_or_sig_after_a_separator_are_masked( $arguments, $assoc_args, $secret ) {
		$this->assertStringNotContainsString( $secret, Command_Line::mask( $arguments, $assoc_args ) );
	}

	public function test_a_php_serialized_value_under_the_key_pw_is_not_stored() {
		$line = Command_Line::mask( array( 'option', 'update', 'x', 'a:1:{s:2:"pw";s:9:"PwSecret7";}' ), array() );
		$this->assertStringNotContainsString( 'PwSecret7', $line );
	}

	public function test_a_tag_named_pw_does_not_store_its_content() {
		$line = Command_Line::mask( array( 'option', 'update', 'x', '<pw>PwSecret8</pw>' ), array() );
		$this->assertStringNotContainsString( 'PwSecret8', $line );
	}

	public function test_a_positional_argument_after_a_name_pw_is_masked() {
		$this->assertSame( 'option update pw ***', Command_Line::mask( array( 'option', 'update', 'pw', 'PwSecret9' ), array() ) );
		$this->assertSame( 'option update smtp_pw ***', Command_Line::mask( array( 'option', 'update', 'smtp_pw', 'PwSecret10' ), array() ) );
	}

	public function test_names_with_sig_or_pw_inside_another_word_stay_readable() {
		$line = Command_Line::mask(
			array( 'option', 'update', 'sig_color', 'blue' ),
			array(
				'design' => 'pwned',
				'url'    => 'https://example.com/?sig_color=red&signal=1',
			)
		);
		$this->assertStringNotContainsString( '***', $line );
	}

	public function data_pw_and_sig_names_in_other_spellings() {
		return array(
			'array index in a value'   => array( array( 'option', 'update', 'x', 'pw[0]=PwSecret11' ), array(), 'PwSecret11' ),
			'array option'             => array( array( 'example', 'run' ), array( 'pw[]' => 'PwSecret12' ), 'PwSecret12' ),
			'camel case pw in a value' => array( array( 'option', 'update', 'x', 'dbPw=PwSecret13' ), array(), 'PwSecret13' ),
			'camel case sig in a json' => array( array( 'option', 'update', 'x', '{"apiSig":"SigSecret13"}' ), array(), 'SigSecret13' ),
			'camel case option'        => array( array( 'example', 'run' ), array( 'smtpPw' => 'PwSecret14' ), 'PwSecret14' ),
			'bracket key in a value'   => array( array( 'option', 'update', 'x', 'smtp[pw]=PwSecret15' ), array(), 'PwSecret15' ),
			'bracket key in a query'   => array( array( 'media', 'import', 'https://example.com/f.jpg?user[pw]=PwSecret16&x=1' ), array(), 'PwSecret16' ),
			'camel case positional'    => array( array( 'option', 'update', 'smtpPw', 'PwSecret17' ), array(), 'PwSecret17' ),
		);
	}

	/**
	 * @dataProvider data_pw_and_sig_names_in_other_spellings
	 */
	public function test_pw_and_sig_names_in_other_spellings_are_masked( $arguments, $assoc_args, $secret ) {
		$this->assertStringNotContainsString( $secret, Command_Line::mask( $arguments, $assoc_args ) );
	}

	public function test_run_on_words_that_end_in_pw_or_sig_stay_readable() {
		$line = Command_Line::mask( array( 'option', 'update', 'x', 'upw=1 xsig=2 signal=3 pwa=4 sig_color=5 design=6 DBPW=7' ), array( 'upw' => 'a' ) );
		$this->assertStringNotContainsString( '***', $line );
	}
}
