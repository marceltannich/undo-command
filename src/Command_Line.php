<?php
/**
 * The command line as it is stored in the journal.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Builds the command line of an entry with secrets masked.
 *
 * The rules are those of docs/design.md "The journal". They err on the side
 * of masking too much: a masked harmless value loses information, an unmasked
 * secret leaks.
 *
 * @since 0.1.0
 */
final class Command_Line {

	/**
	 * What a masked value is replaced with, whatever its length.
	 *
	 * @since 0.1.0
	 */
	const MASK = '***';

	/**
	 * Words that make a name or argument look like a secret, compared without regard to case.
	 */
	private const SECRET_WORDS = array( 'pass', 'pwd', 'key', 'token', 'secret', 'salt', 'credential', 'auth', 'private', 'license', 'licence', 'dsn', 'cookie', 'session', 'signature' );

	/**
	 * Names that are secret only as a part of their own: the whole name, the last part after `_`, `-` or
	 * `.` (`db_pw`), a camelCase ending (`dbPw`, `apiSig`), or a bracket key or the name before an index
	 * (`smtp[pw]`, `pw[0]`, `pw[]`). Inside other words (`signal`, `pwa`, `upw`, `sig_color`) they mean
	 * something else. `sig` signs Azure shared access URLs.
	 */
	private const SECRET_NAMES = array( 'sig', 'pw' );

	/**
	 * Bytes that a value may contain without being quoted. The line is for people to read, so `*` stays bare, as in the mask.
	 */
	private const UNQUOTED_BYTES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_./:@%+,=*-';

	/**
	 * What stands in for a byte that is not part of valid UTF-8: U+FFFD.
	 */
	private const SUBSTITUTE = "\xEF\xBF\xBD";

	/**
	 * What marks the end of a cut text.
	 */
	private const CUT_MARK = ' [cut]';

	/**
	 * Builds the masked command line from the runner's arguments of the outer command.
	 *
	 * Global parameters such as --path or --user are not part of $assoc_args
	 * and are not stored.
	 *
	 * @since 0.1.0
	 *
	 * @param array      $arguments     Positional arguments, command words included (`option`, `update`, ...).
	 * @param array      $assoc_args    Associative arguments: true for a flag, false for `--no-` flags,
	 *                                  a string, or a list of strings for a repeated argument.
	 * @param array      $sensitive     What is known about the command, see Sensitive_Arguments: `assoc` (names
	 *                                  the synopsis marks sensitive), `positional_from` (index into $arguments
	 *                                  from which every positional argument is masked) and `command_words` (how
	 *                                  many positional arguments name the command; they are never masked).
	 * @param array|null $raw_arguments The command line as typed, without the script name, or null when it is
	 *                                  not known. Only used to find the value typed after a secret flag that
	 *                                  has no `=`.
	 * @return string The command line without the leading `wp`, valid UTF-8.
	 */
	public static function mask( array $arguments, array $assoc_args, array $sensitive = array(), $raw_arguments = null ): string {
		$arguments       = array_values( array_map( 'strval', $arguments ) );
		$sensitive_names = isset( $sensitive['assoc'] ) ? array_map( 'strval', (array) $sensitive['assoc'] ) : array();
		$positional_from = isset( $sensitive['positional_from'] ) ? (int) $sensitive['positional_from'] : null;
		$command_words   = isset( $sensitive['command_words'] ) ? max( 0, (int) $sensitive['command_words'] ) : 0;

		$parts = array();
		if ( isset( $arguments[0] ) && 'eval' === $arguments[0] ) {
			// Code often carries keys, and no rule can tell which part of it is one.
			$parts[] = 'eval';
			if ( count( $arguments ) > 1 ) {
				$parts[] = self::MASK;
			}
		} else {
			$masked_positions = self::positions_after_secret_flags( $arguments, $assoc_args, $sensitive_names, $raw_arguments, $command_words );
			$mask_rest        = false;
			foreach ( $arguments as $position => $argument ) {
				if ( $position < $command_words ) {
					// A command name stays readable, but `license activate <key>` still masks the key.
					$parts[] = self::shown_value( $argument );
					if ( self::is_secret_name( $argument ) ) {
						$mask_rest = true;
					}
					continue;
				}
				$masked  = $mask_rest || isset( $masked_positions[ $position ] ) || ( null !== $positional_from && $position >= $positional_from );
				$parts[] = $masked ? self::MASK : self::shown_value( $argument );
				if ( self::is_secret_name( $argument ) ) {
					$mask_rest = true;
				}
			}
		}//end if

		foreach ( $assoc_args as $name => $value ) {
			$name = (string) $name;
			foreach ( is_array( $value ) ? $value : array( $value ) as $single_value ) {
				$parts[] = self::associative_part( $name, $single_value, in_array( $name, $sensitive_names, true ) );
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Text as valid UTF-8: every byte that is not part of a valid sequence becomes U+FFFD.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Any bytes.
	 * @return string
	 */
	public static function valid_utf8( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}

		$valid_text = '';
		$length     = strlen( $text );
		$offset     = 0;
		while ( $offset < $length ) {
			$sequence_length = self::utf8_sequence_length( $text, $offset );
			if ( 0 === $sequence_length ) {
				$valid_text .= self::SUBSTITUTE;
				++$offset;
				continue;
			}
			$valid_text .= substr( $text, $offset, $sequence_length );
			$offset     += $sequence_length;
		}

		return $valid_text;
	}

	/**
	 * Valid UTF-8 text of at most $max_bytes bytes, cut at a character boundary and marked when cut.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text      Valid UTF-8.
	 * @param int    $max_bytes The limit, at least the length of the mark.
	 * @return string
	 */
	public static function cut( string $text, int $max_bytes ): string {
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}

		$kept = substr( $text, 0, max( 0, $max_bytes - strlen( self::CUT_MARK ) ) );
		// Drop the bytes of a character the cut split.
		$offset = strlen( $kept );
		while ( $offset > 0 && 0x80 === ( ord( $kept[ $offset - 1 ] ) & 0xC0 ) ) {
			--$offset;
		}
		if ( $offset > 0 && ord( $kept[ $offset - 1 ] ) >= 0xC0 ) {
			$lead_length = self::utf8_sequence_length( $kept, $offset - 1 );
			if ( 0 === $lead_length ) {
				$kept = substr( $kept, 0, $offset - 1 );
			}
		}

		return $kept . self::CUT_MARK;
	}

	/**
	 * The length of the valid UTF-8 sequence at $offset, or 0 when the bytes there are not one.
	 */
	private static function utf8_sequence_length( string $text, int $offset ): int {
		$length = strlen( $text );
		$first  = ord( $text[ $offset ] );
		if ( $first < 0x80 ) {
			return 1;
		}

		if ( $first >= 0xC2 && $first <= 0xDF ) {
			$sequence_length = 2;
			$second_low      = 0x80;
			$second_high     = 0xBF;
		} elseif ( $first >= 0xE0 && $first <= 0xEF ) {
			$sequence_length = 3;
			$second_low      = 0xE0 === $first ? 0xA0 : 0x80;
			$second_high     = 0xED === $first ? 0x9F : 0xBF;
		} elseif ( $first >= 0xF0 && $first <= 0xF4 ) {
			$sequence_length = 4;
			$second_low      = 0xF0 === $first ? 0x90 : 0x80;
			$second_high     = 0xF4 === $first ? 0x8F : 0xBF;
		} else {
			return 0;
		}

		if ( $offset + $sequence_length > $length ) {
			return 0;
		}
		$second = ord( $text[ $offset + 1 ] );
		if ( $second < $second_low || $second > $second_high ) {
			return 0;
		}
		for ( $continuation = 2; $continuation < $sequence_length; $continuation++ ) {
			if ( 0x80 !== ( ord( $text[ $offset + $continuation ] ) & 0xC0 ) ) {
				return 0;
			}
		}

		return $sequence_length;
	}

	/**
	 * Positions of positional arguments that were typed as the value of a secret flag without a value.
	 *
	 * WP-CLI reads `--user_pass s3cret` as the flag `--user_pass` and the
	 * positional argument `s3cret`, and `--user_pass= s3cret` as an empty
	 * value and the positional argument. With the raw command line, the
	 * words typed after such an argument, up to the next word that starts
	 * with `--`, are found and masked wherever they ended up. Without it,
	 * every positional argument after the command words is masked (after
	 * the first argument when the command words are not known).
	 *
	 * @param string[]   $arguments       Positional arguments.
	 * @param array      $assoc_args      Associative arguments.
	 * @param string[]   $sensitive_names Names the synopsis marks sensitive.
	 * @param array|null $raw_arguments   The command line as typed, or null.
	 * @param int        $command_words   How many positional arguments name the command, 0 when unknown.
	 * @return bool[] Positions, as keys.
	 */
	private static function positions_after_secret_flags( array $arguments, array $assoc_args, array $sensitive_names, $raw_arguments, int $command_words ): array {
		$secret_flags = array();
		foreach ( $assoc_args as $name => $value ) {
			if ( ( true === $value || '' === $value ) && ( self::is_secret_name( (string) $name ) || in_array( (string) $name, $sensitive_names, true ) ) ) {
				$secret_flags[] = '--' . $name;
				$secret_flags[] = '--' . $name . '=';
			}
		}
		if ( array() === $secret_flags ) {
			return array();
		}

		if ( ! is_array( $raw_arguments ) ) {
			$positions = array();
			foreach ( array_keys( $arguments ) as $position ) {
				if ( $position >= max( 1, $command_words ) ) {
					$positions[ $position ] = true;
				}
			}
			return $positions;
		}

		$typed_values  = array();
		$raw_arguments = array_values( array_map( 'strval', $raw_arguments ) );
		foreach ( $raw_arguments as $raw_position => $raw_argument ) {
			if ( ! in_array( $raw_argument, $secret_flags, true ) ) {
				continue;
			}
			// WP-CLI reads only `--` as the start of an associative argument; `-Xy7` is a value.
			foreach ( array_slice( $raw_arguments, $raw_position + 1 ) as $following_argument ) {
				if ( 0 === strpos( $following_argument, '--' ) ) {
					break;
				}
				$typed_values[ $following_argument ] = true;
			}
		}

		$positions = array();
		foreach ( $arguments as $position => $argument ) {
			if ( isset( $typed_values[ $argument ] ) ) {
				$positions[ $position ] = true;
			}
		}
		return $positions;
	}

	/**
	 * One `--name=value` part.
	 *
	 * @param string $name      The argument name.
	 * @param mixed  $value     The value.
	 * @param bool   $sensitive Whether the synopsis marks the argument sensitive.
	 */
	private static function associative_part( string $name, $value, bool $sensitive ): string {
		$shown_name = self::valid_utf8( $name );
		if ( true === $value ) {
			return '--' . $shown_name;
		}
		if ( false === $value ) {
			return '--no-' . $shown_name;
		}
		if ( $sensitive || self::is_secret_name( $name ) ) {
			return '--' . $shown_name . '=' . self::MASK;
		}

		return '--' . $shown_name . '=' . self::shown_value( (string) $value );
	}

	/**
	 * A value as it is stored: valid UTF-8, secrets inside it masked, quoted when needed.
	 */
	private static function shown_value( string $value ): string {
		return self::shell_word( self::without_named_secrets( self::without_url_user_information( self::valid_utf8( $value ) ) ) );
	}

	/**
	 * Whether a name or argument contains a secret word, or ends in one of the secret names as its whole name or last part.
	 */
	private static function is_secret_name( string $name ): bool {
		return self::looks_like_secret( $name ) || 1 === preg_match( '/^' . self::secret_name( 'A-Za-z0-9_.\-' ) . '$/', $name );
	}

	/**
	 * A pattern fragment for one of SECRET_NAMES as a part of its own, case rules included, whatever flags the pattern has.
	 *
	 * Lower case before the part rules out a run-on word (`upw`), except for a camelCase ending, whose
	 * first letter is upper case (`dbPw`).
	 */
	private static function secret_name_part(): string {
		$camel_case = array();
		foreach ( self::SECRET_NAMES as $secret_name ) {
			$letters = strtoupper( $secret_name[0] );
			foreach ( str_split( substr( $secret_name, 1 ) ) as $letter ) {
				$letters .= '[' . $letter . strtoupper( $letter ) . ']';
			}
			$camel_case[] = $letters;
		}
		return '(?:(?<![A-Za-z0-9])(?i:' . implode( '|', self::SECRET_NAMES ) . ')|(?-i:(?<=[a-z0-9])(?:' . implode( '|', $camel_case ) . ')))';
	}

	/**
	 * A pattern fragment for a name, made of $name_characters and brackets, that holds a secret name part at the end of a part.
	 *
	 * @param string $name_characters The characters of a name besides brackets, for a character class.
	 */
	private static function secret_name( string $name_characters ): string {
		return '[' . $name_characters . '\[\]]*?' . self::secret_name_part() . '(?![' . $name_characters . '])(?:\]|\[[^\]\s]*\])*';
	}

	/**
	 * Whether a text holds `sig` or `pw` as a word of its own, so that a name, a serialized key or a tag may end in it.
	 *
	 * Only a first check: the masking patterns decide what is a name.
	 */
	private static function mentions_secret_name( string $text ): bool {
		return 1 === preg_match( '/' . self::secret_name_part() . '(?![A-Za-z0-9])/', $text );
	}

	/**
	 * The pattern of a secret name as a whole name, its separator and its value, unquoted up to one of $value_ends.
	 *
	 * @param string $value_ends Characters that end an unquoted value; '' for the end of the text.
	 */
	private static function secret_name_pattern( string $value_ends ): string {
		$unquoted_value = '' === $value_ends ? '.*+' : '[^' . preg_quote( $value_ends, '/' ) . ']*+';
		return '/(?<![A-Za-z0-9_.\-\[\]])(' . self::secret_name( 'A-Za-z0-9_.\-' ) . '["\']?)(\s*[=:]\s*)(?:"(?:[^"\\\\]|\\\\.)*+"?|\'(?:[^\'\\\\]|\\\\.)*+\'?|' . $unquoted_value . ')/is';
	}

	/**
	 * Whether a name or argument contains one of the secret words.
	 */
	private static function looks_like_secret( string $text ): bool {
		$lower_text = strtolower( $text );
		foreach ( self::SECRET_WORDS as $secret_word ) {
			if ( false !== strpos( $lower_text, $secret_word ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Masks the user information of every URL: `//user:***@host`, or `//***@host` without a colon.
	 *
	 * A URL starts at `//`, with or without a scheme. Passwords are typed as
	 * they are, not percent-encoded, so they can hold `@`, `/`, `#`, `?` and
	 * even `://`. The user information therefore reaches up to the last `@`
	 * before the next whitespace; when there is none, as with a space in the
	 * password, up to the last `@` before the next `//` or the end.
	 */
	private static function without_url_user_information( string $text ): string {
		if ( false === strpos( $text, '//' ) || false === strpos( $text, '@' ) ) {
			return $text;
		}

		$masked_text = '';
		$offset      = 0;
		$text_length = strlen( $text );
		$slashes     = strpos( $text, '//' );
		while ( false !== $slashes ) {
			$authority_start = $slashes + 2;
			$word_length     = strcspn( $text, " \t\n\r\x0B\x0C", $authority_start );
			$last_at         = strrpos( substr( $text, $authority_start, $word_length ), '@' );
			if ( false === $last_at ) {
				$next_url = strpos( $text, '//', $authority_start );
				$limit    = false === $next_url ? $text_length : $next_url;
				$last_at  = strrpos( substr( $text, $authority_start, $limit - $authority_start ), '@' );
			}
			if ( false === $last_at ) {
				$slashes = strpos( $text, '//', $authority_start );
				continue;
			}

			$user_information = substr( $text, $authority_start, $last_at );
			$colon            = strpos( $user_information, ':' );
			$masked_text     .= substr( $text, $offset, $authority_start - $offset )
				. ( false === $colon ? self::MASK : substr( $user_information, 0, $colon ) . ':' . self::MASK );
			$offset           = $authority_start + $last_at;
			$slashes          = strpos( $text, '//', $offset );
		}//end while

		return $masked_text . substr( $text, $offset );
	}

	/**
	 * Masks the value of every `name=value` or `name: value` whose name contains a secret word.
	 *
	 * Covers `password="a b"`, header-like text (`Authorization: Bearer
	 * ...`), query strings (`?license_key=...`) and names in quotes, as in
	 * JSON (`"smtp_pass":"..."`). A quoted value is masked
	 * up to its closing quote, honouring backslash escapes. Inside the query
	 * string of a URL, any other value ends at `&`, `;` or `#`. Everywhere
	 * else it runs to the end of the argument, because passwords contain `;`
	 * and `&` and the end of the value is not known. Before that, a bearer
	 * token, a PHP-serialized secret key and a tag named like a secret are
	 * masked.
	 */
	private static function without_named_secrets( string $text ): string {
		$text = self::without_bearer_tokens( $text );
		if ( ! self::looks_like_secret( $text ) && ! self::mentions_secret_name( $text ) ) {
			return $text;
		}

		$text = self::without_serialized_or_tagged_secrets( $text );

		$url_start   = strpos( $text, '//' );
		$query_start = false === $url_start ? false : strpos( $text, '?', $url_start );
		if ( false === $query_start ) {
			return self::masked_named_secrets( $text, '' );
		}

		$before_query = self::masked_named_secrets( substr( $text, 0, $query_start ), '' );
		if ( substr( $text, 0, $query_start ) !== $before_query ) {
			// A secret before the query string runs to the end of the argument.
			return $before_query . self::MASK;
		}
		return $before_query . self::masked_named_secrets( substr( $text, $query_start ), '&;#' );
	}

	/**
	 * Masks named secrets in a text whose unquoted values end at one of $value_ends or at its end.
	 *
	 * Any quote after the name is taken as its closing quote, without
	 * checking for an opening one: a stray quote masks too much, never too
	 * little.
	 *
	 * @param string $text       Part of an argument.
	 * @param string $value_ends Characters that end an unquoted value.
	 */
	private static function masked_named_secrets( string $text, string $value_ends ): string {
		$unquoted_value = '' === $value_ends ? '.*+' : '[^' . preg_quote( $value_ends, '/' ) . ']*+';
		$masked_text    = preg_replace(
			'/([A-Za-z0-9_.\-\[\]]*(?:' . implode( '|', self::SECRET_WORDS ) . ')[A-Za-z0-9_.\-\[\]]*["\']?)(\s*[=:]\s*)(?:"(?:[^"\\\\]|\\\\.)*+"?|\'(?:[^\'\\\\]|\\\\.)*+\'?|' . $unquoted_value . ')/is',
			'$1$2' . self::MASK,
			$text
		);
		if ( null === $masked_text ) {
			return self::MASK;
		}
		$masked_text = preg_replace( self::secret_name_pattern( $value_ends ), '$1$2' . self::MASK, $masked_text );
		return null === $masked_text ? self::MASK : $masked_text;
	}

	/**
	 * Masks the token after every `bearer` that is not the end of a longer word, as in `Bearer abc.def`.
	 *
	 * No header name is needed: the word itself says that a token follows.
	 */
	private static function without_bearer_tokens( string $text ): string {
		if ( false === stripos( $text, 'bearer' ) ) {
			return $text;
		}

		$masked_text = preg_replace( '/(?<![A-Za-z0-9_])(bearer\s+)\S+/i', '$1' . self::MASK, $text );
		return null === $masked_text ? self::MASK : $masked_text;
	}

	/**
	 * Masks everything after a PHP-serialized key (`s:9:"smtp_pass";`) or a tag (`<api_key ...>`) named like a secret.
	 *
	 * Neither shape says where the secret value ends without parsing the
	 * whole text, so the rest of the argument is masked.
	 */
	private static function without_serialized_or_tagged_secrets( string $text ): string {
		$secret_word = '(?:' . implode( '|', self::SECRET_WORDS ) . ')';
		$secret_name = self::secret_name( 'A-Za-z0-9_.:\-' );
		$masked_text = preg_replace(
			'/(s:\d+:"(?:[^"]*' . $secret_word . '[^"]*|' . $secret_name . ')";|<(?:[A-Za-z0-9_.:\-]*' . $secret_word . '[A-Za-z0-9_.:\-]*|' . $secret_name . ')(?:\s[^<>]*)?>).*+/is',
			'$1' . self::MASK,
			$text,
			1
		);
		return null === $masked_text ? self::MASK : $masked_text;
	}

	/**
	 * Quotes a value for the shell when it contains anything beyond a safe set of bytes.
	 */
	private static function shell_word( string $value ): string {
		if ( '' !== $value && strlen( $value ) === strspn( $value, self::UNQUOTED_BYTES ) ) {
			return $value;
		}

		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}
}
