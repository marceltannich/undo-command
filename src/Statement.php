<?php
/**
 * Classification of one SQL statement.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use InvalidArgumentException;

/**
 * One SQL statement, classified for recording.
 *
 * Statement::parse() takes the SQL string the `query` filter receives and
 * returns what recording needs: the class, the table, the `WHERE` clause, the
 * `SET` columns, the columns and values of a single-row insert, the effect on
 * a transaction, and the reasons the statement makes an entry partial. Only
 * UPDATE, DELETE, INSERT and UPSERT with an empty reasons list can be recorded
 * row by row.
 *
 * Reads are detected by a prefix check, so that the cost for the most common
 * statement stays low. Everything else is masked first: string literals,
 * quoted identifiers and comments are found by a scanner that jumps from one
 * special character to the next with strcspn(), and replaced in a copy of the
 * same byte length. Keywords are only searched in that copy, and text such as
 * the `WHERE` clause is cut from the original at the same offsets. The scanner
 * runs no regular expression: the obvious masking pattern fails on statements
 * of 1 MB and more, and a failure must never turn a write into a read.
 *
 * The scanner assumes MySQL's default quoting: backslash escapes, double
 * quotes as string delimiters (no ANSI_QUOTES), and a connection charset in
 * which the byte 0x5C is never part of a multibyte character.
 *
 * @since 1.0.0
 */
final class Statement {

	const READ        = 'read';
	const UPDATE      = 'update';
	const DELETE      = 'delete';
	const INSERT      = 'insert';
	const UPSERT      = 'upsert';
	const SCHEMA      = 'schema';
	const TRANSACTION = 'transaction';
	const OTHER       = 'other';

	const REASON_SCHEMA                = 'schema';
	const REASON_TRANSACTION           = 'transaction';
	const REASON_LIMIT                 = 'limit';
	const REASON_UNSUPPORTED_STATEMENT = 'unsupported_statement';
	const REASON_PARSE_FAILURE         = 'parse_failure';

	const TRANSACTION_OPEN  = 'open';
	const TRANSACTION_CLOSE = 'close';

	/**
	 * MySQL's whitespace characters.
	 */
	private const WHITESPACE = " \t\n\r\x0B\x0C";

	/**
	 * Characters at which the masking scanner stops: quotes and comment starts.
	 */
	private const SCANNER_STOPS = "'\"`#-/";

	/**
	 * Byte that replaces the inside of a literal or quoted identifier in the masked copy.
	 *
	 * A space, so that skip_expression() can pass over whole string literals
	 * in one strspn() call. The quote characters stay, so a literal never
	 * merges with the tokens around it.
	 */
	private const LITERAL_FILLER = ' ';

	/**
	 * Bytes that skip_expression() passes over without reading tokens: whitespace, digits and string literals.
	 */
	private const SKIPPABLE = " \t\n\r\x0B\x0C0123456789'\"";

	/**
	 * The same, with commas, for use inside parentheses or where a comma does not end the expression.
	 */
	private const SKIPPABLE_OR_COMMA = " \t\n\r\x0B\x0C0123456789'\",";

	private const MODE_PLAIN = 0;
	private const MODE_SET   = 1;
	private const MODE_WHERE = 2;

	/**
	 * Columns of a MariaDB sequence that read or advance it: `seq.nextval`.
	 */
	private const SEQUENCE_COLUMNS = array(
		'NEXTVAL' => true,
		'CURRVAL' => true,
		'LASTVAL' => true,
	);

	/**
	 * Built-ins that give a different result on every call but write nothing.
	 *
	 * Accepted in `SET` and `ON DUPLICATE KEY UPDATE`, because the after-image
	 * is read back from the table; never in a `WHERE`. `VALUES()` refers to
	 * the row an upsert tried to insert.
	 */
	private const ALLOWED_BEFORE_PARENTHESIS_IN_SET = array(
		'CURDATE'           => true,
		'CURRENT_DATE'      => true,
		'CURRENT_TIME'      => true,
		'CURRENT_TIMESTAMP' => true,
		'CURTIME'           => true,
		'LOCALTIME'         => true,
		'LOCALTIMESTAMP'    => true,
		'NOW'               => true,
		'RAND'              => true,
		'SYSDATE'           => true,
		'UNIX_TIMESTAMP'    => true,
		'UTC_DATE'          => true,
		'UTC_TIME'          => true,
		'UTC_TIMESTAMP'     => true,
		'UUID'              => true,
		'UUID_SHORT'        => true,
		'VALUES'            => true,
	);

	/**
	 * MySQL's identifier length limit, in characters.
	 */
	private const MAX_IDENTIFIER_LENGTH = 64;

	/**
	 * Keywords that end a `WHERE` at parenthesis depth 0 in a statement that cannot have them.
	 *
	 * They belong to a `SELECT`; text after them would end up in the `WHERE`.
	 */
	private const CLAUSES_NOT_IN_WHERE = array(
		'UNION'     => true,
		'INTO'      => true,
		'FOR'       => true,
		'LOCK'      => true,
		'PROCEDURE' => true,
		'WINDOW'    => true,
		'GROUP'     => true,
		'HAVING'    => true,
		'RETURNING' => true,
	);

	/**
	 * Functions that read the clock without parentheses. A `WHERE` that uses
	 * them can select other rows when it runs again.
	 */
	private const CLOCK_WORDS = array(
		'CURRENT_DATE'      => true,
		'CURRENT_TIME'      => true,
		'CURRENT_TIMESTAMP' => true,
		'LOCALTIME'         => true,
		'LOCALTIMESTAMP'    => true,
		'UTC_DATE'          => true,
		'UTC_TIME'          => true,
		'UTC_TIMESTAMP'     => true,
	);

	/**
	 * Words that may stand before `(` in a `WHERE` that is run again for the before-image.
	 *
	 * Keywords that open a subquery or a list, and built-in functions that
	 * have no side effects and return the same result for the same arguments.
	 * Any other name before `(` is a call that may write, sleep, read a
	 * sequence or give a different answer the second time, so the statement
	 * becomes "other".
	 */
	private const ALLOWED_BEFORE_PARENTHESIS = array(
		// Keywords.
		'AGAINST'          => true,
		'ALL'              => true,
		'AND'              => true,
		'ANY'              => true,
		'AS'               => true,
		'BETWEEN'          => true,
		'BY'               => true,
		'CASE'             => true,
		'DISTINCT'         => true,
		'DIV'              => true,
		'ELSE'             => true,
		'ESCAPE'           => true,
		'EXISTS'           => true,
		'FROM'             => true,
		'HAVING'           => true,
		'IN'               => true,
		'IS'               => true,
		'JOIN'             => true,
		'LIKE'             => true,
		'NOT'              => true,
		'OF'               => true,
		'ON'               => true,
		'OR'               => true,
		'REGEXP'           => true,
		'RLIKE'            => true,
		'SELECT'           => true,
		'SOME'             => true,
		'THEN'             => true,
		'USING'            => true,
		'WHEN'             => true,
		'WHERE'            => true,
		'XOR'              => true,
		// Deterministic built-in functions without side effects.
		'ABS'              => true,
		'ASCII'            => true,
		'AVG'              => true,
		'BINARY'           => true,
		'CAST'             => true,
		'CEIL'             => true,
		'CEILING'          => true,
		'CHAR'             => true,
		'CHAR_LENGTH'      => true,
		'CHARACTER_LENGTH' => true,
		'COALESCE'         => true,
		'CONCAT'           => true,
		'CONCAT_WS'        => true,
		'CONVERT'          => true,
		'COUNT'            => true,
		'CRC32'            => true,
		'DATE'             => true,
		'DATE_ADD'         => true,
		'DATE_FORMAT'      => true,
		'DATE_SUB'         => true,
		'DATEDIFF'         => true,
		'DATETIME'         => true,
		'DAY'              => true,
		'DAYOFMONTH'       => true,
		'DECIMAL'          => true,
		'FIELD'            => true,
		'FIND_IN_SET'      => true,
		'FLOOR'            => true,
		'FROM_UNIXTIME'    => true,
		'GREATEST'         => true,
		'HEX'              => true,
		'HOUR'             => true,
		'IF'               => true,
		'IFNULL'           => true,
		'INSTR'            => true,
		'INTERVAL'         => true,
		'ISNULL'           => true,
		'JSON_CONTAINS'    => true,
		'JSON_EXTRACT'     => true,
		'JSON_UNQUOTE'     => true,
		'LCASE'            => true,
		'LEAST'            => true,
		'LEFT'             => true,
		'LENGTH'           => true,
		'LOCATE'           => true,
		'LOWER'            => true,
		'LPAD'             => true,
		'LTRIM'            => true,
		'MATCH'            => true,
		'MAX'              => true,
		'MD5'              => true,
		'MIN'              => true,
		'MINUTE'           => true,
		'MOD'              => true,
		'MONTH'            => true,
		'NULLIF'           => true,
		'ORD'              => true,
		'REPLACE'          => true,
		'REVERSE'          => true,
		'RIGHT'            => true,
		'ROUND'            => true,
		'ROW'              => true,
		'RPAD'             => true,
		'RTRIM'            => true,
		'SECOND'           => true,
		'SHA1'             => true,
		'SHA2'             => true,
		'SIGN'             => true,
		'STR_TO_DATE'      => true,
		'SUBSTR'           => true,
		'SUBSTRING'        => true,
		'SUBSTRING_INDEX'  => true,
		'SUM'              => true,
		'TIME'             => true,
		'TIMESTAMPDIFF'    => true,
		'TRIM'             => true,
		'TRUNCATE'         => true,
		'UCASE'            => true,
		'UNHEX'            => true,
		'UPPER'            => true,
		'YEAR'             => true,
	);

	/**
	 * Backslash escapes that MySQL turns into another byte. `\%` and `\_` keep
	 * their backslash; any other escaped byte stands for itself.
	 */
	private const BACKSLASH_ESCAPES = array(
		'0'  => "\x00",
		'b'  => "\x08",
		'n'  => "\n",
		'r'  => "\r",
		't'  => "\t",
		'Z'  => "\x1A",
		'%'  => '\\%',
		'_'  => '\\_',
		'\\' => '\\',
	);

	private const TOKEN_WORD            = 'word';
	private const TOKEN_NUMBER          = 'number';
	private const TOKEN_STRING          = 'string';
	private const TOKEN_IDENT           = 'identifier';
	private const TOKEN_USER_VARIABLE   = 'user_variable';
	private const TOKEN_SYSTEM_VARIABLE = 'system_variable';
	private const TOKEN_PUNCT           = 'punctuation';

	private const DIGITS = '0123456789';

	/**
	 * Bytes that may appear in an unquoted identifier or keyword. Built once.
	 *
	 * @var string|null
	 */
	private static $word_characters = null;

	/**
	 * Token type by first byte, built with $word_characters.
	 *
	 * @var array<string, string>
	 */
	private static $token_classes = array();

	/**
	 * One of the class constants.
	 *
	 * @var string
	 */
	private $statement_class;

	/**
	 * Table name, unquoted, prefix as written.
	 *
	 * @var string|null
	 */
	private $table;

	/**
	 * The `WHERE` condition as written, without the keyword.
	 *
	 * @var string|null
	 */
	private $where;

	/**
	 * Distinct target columns of `SET` or `ON DUPLICATE KEY UPDATE`.
	 *
	 * @var string[]
	 */
	private $set_columns;

	/**
	 * `SET` or `ON DUPLICATE KEY UPDATE` columns whose every assignment is `VALUES()` of the same column.
	 *
	 * @var string[]
	 */
	private $set_columns_from_values;

	/**
	 * Whether a transaction control statement is a `SET` that names `autocommit`.
	 *
	 * @var bool
	 */
	private $sets_autocommit;

	/**
	 * Column list of an insert.
	 *
	 * @var string[]
	 */
	private $columns;

	/**
	 * Values of a single-row insert, in column order.
	 *
	 * @var array<int, string|null>
	 */
	private $values;

	/**
	 * TRANSACTION_OPEN, TRANSACTION_CLOSE or null.
	 *
	 * @var string|null
	 */
	private $transaction;

	/**
	 * Reasons that make an entry partial.
	 *
	 * @var string[]
	 */
	private $reasons;

	/**
	 * Use Statement::parse().
	 *
	 * @param string      $statement_class One of the class constants.
	 * @param string[]    $reasons         Reasons that make an entry partial.
	 * @param string|null $table           Table name.
	 * @param string|null $where           `WHERE` condition.
	 * @param string[]    $set_columns     Target columns of `SET`.
	 * @param string[]    $columns         Insert columns.
	 * @param array       $values          Insert values.
	 * @param string|null $transaction     Effect on a transaction.
	 * @param bool        $sets_autocommit Whether the statement is a `SET` that names `autocommit`.
	 * @param string[]    $set_columns_from_values Columns of $set_columns assigned only `VALUES()` of themselves.
	 */
	private function __construct( string $statement_class, array $reasons, $table = null, $where = null, array $set_columns = array(), array $columns = array(), array $values = array(), $transaction = null, bool $sets_autocommit = false, array $set_columns_from_values = array() ) {
		$this->statement_class = $statement_class;
		$this->reasons         = $reasons;
		$this->table           = $table;
		$this->where           = $where;
		$this->set_columns     = $set_columns;
		$this->columns         = $columns;
		$this->values          = $values;
		$this->transaction     = $transaction;
		$this->sets_autocommit = $sets_autocommit;

		$this->set_columns_from_values = $set_columns_from_values;
	}

	/**
	 * Classifies one SQL statement.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sql The statement as the `query` filter receives it.
	 * @return Statement
	 */
	public static function parse( string $sql ): Statement {
		self::word_characters();

		if ( self::is_read( $sql ) ) {
			return new self( self::READ, array() );
		}

		$masked = self::mask( $sql );
		if ( null === $masked ) {
			return self::other();
		}

		$end = self::body_end( $masked );
		if ( null === $end ) {
			return self::other();
		}

		$first = self::token( $masked, 0, $end );
		if ( null === $first || self::TOKEN_WORD !== $first[0] ) {
			return self::other();
		}

		$keyword = strtoupper( self::text( $masked, $first ) );
		switch ( $keyword ) {
			case 'UPDATE':
				return self::parse_update( $sql, $masked, $end, $first[2] );
			case 'DELETE':
				return self::parse_delete( $sql, $masked, $end, $first[2] );
			case 'INSERT':
				return self::parse_insert( $sql, $masked, $end, $first[2] );
			case 'CREATE':
			case 'ALTER':
			case 'DROP':
			case 'TRUNCATE':
			case 'RENAME':
				return new self( self::SCHEMA, array( self::REASON_SCHEMA ) );
			case 'START':
			case 'BEGIN':
			case 'COMMIT':
			case 'ROLLBACK':
			case 'SAVEPOINT':
			case 'RELEASE':
			case 'XA':
				return self::parse_transaction_control( $keyword, $masked, $end, $first[2] );
			case 'SET':
				return self::parse_set( $sql, $masked, $end, $first[2] );
		}//end switch

		return self::other();
	}

	/**
	 * Returns the class of the statement.
	 *
	 * @since 1.0.0
	 *
	 * @return string One of READ, UPDATE, DELETE, INSERT, UPSERT, SCHEMA, TRANSACTION, OTHER.
	 */
	public function get_class(): string {
		return $this->statement_class;
	}

	/**
	 * Returns the table an update, delete, insert or upsert writes to.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null Unquoted name with the prefix as written, null for other classes.
	 */
	public function get_table() {
		return $this->table;
	}

	/**
	 * Returns the `WHERE` condition of an update or delete.
	 *
	 * The text is cut from the original statement without the keyword, before
	 * any `ORDER BY` or `LIMIT`, with surrounding whitespace and comments
	 * removed. Callers always wrap it in parentheses: `(` . get_where() . `)`.
	 * A `WHERE` that could select other rows or have a side effect when it
	 * runs again for the before-image makes the statement "other" instead.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null Null when the statement has no `WHERE`.
	 */
	public function get_where() {
		return $this->where;
	}

	/**
	 * Returns the distinct, unquoted target columns of an update's `SET` or an upsert's `ON DUPLICATE KEY UPDATE`.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function get_set_columns(): array {
		return $this->set_columns;
	}

	/**
	 * Returns the target columns whose every assignment is `VALUES()` of the same column.
	 *
	 * In an upsert, `option_name = VALUES(option_name)` keeps the key a
	 * colliding row already has; any other expression can move the row to
	 * another key.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] A subset of get_set_columns().
	 */
	public function get_set_columns_from_values(): array {
		return $this->set_columns_from_values;
	}

	/**
	 * Returns whether a transaction control statement is a `SET` that names `autocommit`.
	 *
	 * Autocommit outlives `COMMIT` and `ROLLBACK`, so a caller that follows
	 * transactions keeps it apart from `START TRANSACTION`.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function sets_autocommit(): bool {
		return $this->sets_autocommit;
	}

	/**
	 * Returns the column list of an insert or upsert.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function get_columns(): array {
		return $this->columns;
	}

	/**
	 * Returns the values of a single-row insert or upsert, in the order of get_columns().
	 *
	 * Strings are unescaped. Numbers are returned as written, so that no
	 * precision is lost. `NULL` is null.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string|null>
	 */
	public function get_values(): array {
		return $this->values;
	}

	/**
	 * Returns how a transaction control statement affects an open transaction.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null TRANSACTION_OPEN, TRANSACTION_CLOSE, or null when it does neither.
	 */
	public function get_transaction() {
		return $this->transaction;
	}

	/**
	 * Returns the reasons this statement makes an entry partial.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Empty when the statement can be recorded row by row or is a read.
	 */
	public function get_reasons(): array {
		return $this->reasons;
	}

	/**
	 * Quotes a table or column name for use in SQL.
	 *
	 * The result is only safe on a connection whose character set never uses
	 * the backtick byte 0x60 as part of a multibyte character. That holds for
	 * utf8, utf8mb4 and latin1, not for GBK, SJIS, cp932 or Big5, in which
	 * 0x60 can be the trailing byte of a character and end the quoting early.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Unquoted identifier.
	 * @return string The name in backticks, inner backticks doubled.
	 * @throws InvalidArgumentException For an empty name, a NUL byte or more than 64 characters.
	 */
	public static function quote_identifier( string $name ): string {
		if ( '' === $name ) {
			throw new InvalidArgumentException( 'An identifier cannot be empty.' );
		}
		if ( false !== strpos( $name, "\x00" ) ) {
			throw new InvalidArgumentException( 'An identifier cannot contain a NUL byte.' );
		}
		if ( self::character_count( $name ) > self::MAX_IDENTIFIER_LENGTH ) {
			throw new InvalidArgumentException( 'An identifier cannot be longer than 64 characters.' );
		}

		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Counts UTF-8 characters without mbstring: every byte that is not a continuation byte starts one.
	 *
	 * @param string $text UTF-8 text.
	 * @return int
	 */
	private static function character_count( string $text ): int {
		$continuation_bytes = 0;
		foreach ( count_chars( $text, 1 ) as $byte => $occurrences ) {
			if ( $byte >= 0x80 && $byte <= 0xBF ) {
				$continuation_bytes += $occurrences;
			}
		}
		return strlen( $text ) - $continuation_bytes;
	}

	/**
	 * A statement that cannot be recorded.
	 *
	 * @return Statement
	 */
	private static function other(): Statement {
		return new self( self::OTHER, array( self::REASON_UNSUPPORTED_STATEMENT ) );
	}

	/**
	 * Checks whether the statement starts with a read keyword, after leading whitespace and comments.
	 *
	 * @param string $sql Statement.
	 * @return bool
	 */
	private static function is_read( string $sql ): bool {
		$start = self::skip_whitespace_and_comments( $sql, 0 );
		if ( null === $start ) {
			return false;
		}

		$word = self::word_at( $sql, $start );
		if ( 'SELECT' === $word || 'SHOW' === $word ) {
			return true;
		}
		if ( 'EXPLAIN' !== $word && 'DESCRIBE' !== $word && 'DESC' !== $word ) {
			return false;
		}

		// EXPLAIN ANALYZE runs the statement it explains.
		$next = self::skip_whitespace_and_comments( $sql, $start + strlen( $word ) );
		return null !== $next && 'ANALYZE' !== self::word_at( $sql, $next );
	}

	/**
	 * Returns the upper-cased word at an offset if it is short enough to be a keyword we look for.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Start of the word.
	 * @return string Empty when there is no word or it is longer than any read keyword.
	 */
	private static function word_at( string $sql, int $offset ): string {
		$length = strlen( $sql );
		if ( $offset >= $length ) {
			return '';
		}
		$word_length = strspn( $sql, self::word_characters(), $offset, 9 );
		if ( 0 === $word_length || 9 === $word_length ) {
			return '';
		}
		return strtoupper( substr( $sql, $offset, $word_length ) );
	}

	/**
	 * Skips whitespace and comments from an offset, without masking the rest of the statement.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Where to start.
	 * @return int|null Offset of the next significant byte, or null for an unterminated or executable comment.
	 */
	private static function skip_whitespace_and_comments( string $sql, int $offset ) {
		$length = strlen( $sql );
		while ( $offset < $length ) {
			$offset += strspn( $sql, self::WHITESPACE, $offset );
			if ( $offset >= $length ) {
				break;
			}
			$comment_end = self::comment_end( $sql, $offset, $length );
			if ( null === $comment_end ) {
				return null;
			}
			if ( $comment_end === $offset ) {
				break;
			}
			$offset = $comment_end;
		}
		return $offset;
	}

	/**
	 * Finds the end of a comment that starts at an offset.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Offset of `#`, `-` or `/`.
	 * @param int    $length Length of the statement.
	 * @return int|null Offset after the comment; $offset itself when no comment starts there; null for an unterminated or executable comment.
	 */
	private static function comment_end( string $sql, int $offset, int $length ) {
		$char = $sql[ $offset ];

		if ( '#' === $char || ( '-' === $char && self::is_double_dash_comment( $sql, $offset, $length ) ) ) {
			$newline = strpos( $sql, "\n", $offset );
			return false === $newline ? $length : $newline;
		}

		if ( '/' === $char && $offset + 1 < $length && '*' === $sql[ $offset + 1 ] ) {
			// MySQL runs the content of /*! ... */ and MariaDB of /*M! ... */ as SQL.
			$after_opener = substr( $sql, $offset + 2, 2 );
			if ( '' !== $after_opener && ( '!' === $after_opener[0] || 'M!' === $after_opener ) ) {
				return null;
			}
			$close = strpos( $sql, '*/', $offset + 2 );
			return false === $close ? null : $close + 2;
		}

		return $offset;
	}

	/**
	 * `--` starts a comment only when followed by whitespace, a control character or the end of the statement.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Offset of the first `-`.
	 * @param int    $length Length of the statement.
	 * @return bool
	 */
	private static function is_double_dash_comment( string $sql, int $offset, int $length ): bool {
		if ( $offset + 1 >= $length || '-' !== $sql[ $offset + 1 ] ) {
			return false;
		}
		if ( $offset + 2 >= $length ) {
			return true;
		}
		$following = ord( $sql[ $offset + 2 ] );
		return $following <= 0x20 || 0x7F === $following;
	}

	/**
	 * Builds the masked copy: same length, literal and quoted identifier contents replaced, comments replaced by spaces.
	 *
	 * Quote characters stay in place, so that a literal or identifier can
	 * still be found in the masked copy and cut from the original. The copy
	 * is built by appending to one string: an array of pieces costs far more
	 * memory than the bytes it holds when a statement has millions of
	 * literals or comments.
	 *
	 * @param string $sql Statement.
	 * @return string|null Null for an unterminated literal, identifier or comment, or an executable comment.
	 */
	private static function mask( string $sql ) {
		$length    = strlen( $sql );
		$masked    = '';
		$copied_to = 0;
		$offset    = 0;

		while ( $offset < $length ) {
			$offset += strcspn( $sql, self::SCANNER_STOPS, $offset );
			if ( $offset >= $length ) {
				break;
			}
			$char = $sql[ $offset ];

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				// An empty literal is common in long lists; it needs no scan.
				$is_empty = $offset + 1 < $length && $char === $sql[ $offset + 1 ] && ( $offset + 2 >= $length || $char !== $sql[ $offset + 2 ] );
				$close    = $is_empty ? $offset + 1 : self::closing_quote( $sql, $offset, $length );
				if ( null === $close ) {
					return null;
				}
				$masked   .= substr( $sql, $copied_to, $offset + 1 - $copied_to );
				$masked   .= str_repeat( self::LITERAL_FILLER, $close - $offset - 1 );
				$copied_to = $close;
				$offset    = $close + 1;
				continue;
			}

			$comment_end = self::comment_end( $sql, $offset, $length );
			if ( null === $comment_end ) {
				return null;
			}
			if ( $comment_end === $offset ) {
				++$offset;
				continue;
			}
			$masked   .= substr( $sql, $copied_to, $offset - $copied_to );
			$masked   .= str_repeat( ' ', $comment_end - $offset );
			$copied_to = $comment_end;
			$offset    = $comment_end;
		}//end while

		if ( 0 === $copied_to ) {
			return $sql;
		}
		return $masked . substr( $sql, $copied_to );
	}

	/**
	 * Finds the closing quote of a literal or quoted identifier.
	 *
	 * @param string $sql    Statement.
	 * @param int    $open   Offset of the opening quote.
	 * @param int    $length Length of the statement.
	 * @return int|null Offset of the closing quote, null when there is none.
	 */
	private static function closing_quote( string $sql, int $open, int $length ) {
		$quote = $sql[ $open ];
		// Backticks have no backslash escape; both kinds of quote escape themselves by doubling.
		$stops  = '`' === $quote ? '`' : $quote . '\\';
		$offset = $open + 1;

		while ( $offset < $length ) {
			$offset += strcspn( $sql, $stops, $offset );
			if ( $offset >= $length ) {
				return null;
			}
			if ( '\\' === $sql[ $offset ] ) {
				$offset += 2;
				continue;
			}
			if ( $offset + 1 < $length && $quote === $sql[ $offset + 1 ] ) {
				$offset += 2;
				continue;
			}
			return $offset;
		}
		return null;
	}

	/**
	 * Finds where the statement ends: at its first `;` outside literals and comments, or at the end of the string.
	 *
	 * @param string $masked Masked statement.
	 * @return int|null Offset of the end, or null when anything but whitespace follows the `;`.
	 */
	private static function body_end( string $masked ) {
		$length    = strlen( $masked );
		$semicolon = strpos( $masked, ';' );
		if ( false === $semicolon ) {
			return $length;
		}
		$after = $semicolon + 1;
		if ( $after < $length && strspn( $masked, self::WHITESPACE, $after ) !== $length - $after ) {
			return null;
		}
		return $semicolon;
	}

	/**
	 * Bytes allowed in an unquoted identifier: ASCII letters, digits, `_`, `$` and every byte from 0x80.
	 *
	 * Also builds the table token() uses to decide by the first byte what kind
	 * of token starts there; one array lookup per token instead of several
	 * string scans keeps statements with millions of tokens within seconds.
	 *
	 * @return string
	 */
	private static function word_characters(): string {
		if ( null === self::$word_characters ) {
			$characters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$';
			for ( $byte = 0x80; $byte <= 0xFF; $byte++ ) {
				$characters .= chr( $byte );
			}
			$classes = array_fill_keys( str_split( $characters ), self::TOKEN_WORD );
			foreach ( str_split( self::DIGITS ) as $digit ) {
				$classes[ $digit ] = self::TOKEN_NUMBER;
			}
			$classes['.']    = self::TOKEN_NUMBER;
			$classes["'"]    = self::TOKEN_STRING;
			$classes['"']    = self::TOKEN_STRING;
			$classes['`']    = self::TOKEN_IDENT;
			$classes['@']    = self::TOKEN_USER_VARIABLE;
			$classes[' ']    = self::WHITESPACE;
			$classes["\t"]   = self::WHITESPACE;
			$classes["\n"]   = self::WHITESPACE;
			$classes["\r"]   = self::WHITESPACE;
			$classes["\x0B"] = self::WHITESPACE;
			$classes["\x0C"] = self::WHITESPACE;

			self::$token_classes   = $classes;
			self::$word_characters = $characters;
		}//end if
		return self::$word_characters;
	}

	/**
	 * Reads the next token of the masked copy.
	 *
	 * Follows MySQL's lexer where it matters for finding keywords: a number
	 * with a `.` or an exponent ends before the next letter (`1.5WHERE` is
	 * 1.5 and WHERE), digits followed by a letter are an identifier, and a
	 * user or system variable (`@where`, `@a.b`, `@'x'`, `@@session.x`) is
	 * one token, even when its name is a keyword.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $offset Where to start.
	 * @param int    $end    End of the statement body.
	 * @return array{0: string, 1: int, 2: int}|null Type, start and end offset; null at the end of the body.
	 */
	private static function token( string $masked, int $offset, int $end ) {
		if ( $offset >= $end ) {
			return null;
		}
		$class = self::$token_classes[ $masked[ $offset ] ] ?? self::TOKEN_PUNCT;
		if ( self::WHITESPACE === $class ) {
			$offset += strspn( $masked, self::WHITESPACE, $offset, $end - $offset );
			if ( $offset >= $end ) {
				return null;
			}
			$class = self::$token_classes[ $masked[ $offset ] ] ?? self::TOKEN_PUNCT;
		}

		switch ( $class ) {
			case self::TOKEN_PUNCT:
				return array( self::TOKEN_PUNCT, $offset, $offset + 1 );

			case self::TOKEN_STRING:
			case self::TOKEN_IDENT:
				// The masked copy holds no quote characters between the delimiters.
				return array( $class, $offset, strpos( $masked, $masked[ $offset ], $offset + 1 ) + 1 );

			case self::TOKEN_USER_VARIABLE:
				return self::variable_token( $masked, $offset, $end );

			case self::TOKEN_NUMBER:
				$number_end = self::number_end( $masked, $offset, $end );
				if ( null !== $number_end ) {
					return array( self::TOKEN_NUMBER, $offset, $number_end );
				}
				if ( '.' === $masked[ $offset ] ) {
					return array( self::TOKEN_PUNCT, $offset, $offset + 1 );
				}
				break;
		}//end switch

		return array( self::TOKEN_WORD, $offset, $offset + strspn( $masked, self::$word_characters, $offset, $end - $offset ) );
	}

	/**
	 * Reads a user variable (`@name`, `@'name'`) or system variable (`@@name`, `@@scope.name`, @@`name`) at an `@`.
	 *
	 * A bare `@` or `@@` is a variable with an empty name: MariaDB accepts
	 * `@` as a user variable.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $offset Offset of the `@`.
	 * @param int    $end    End of the statement body.
	 * @return array{0: string, 1: int, 2: int}
	 */
	private static function variable_token( string $masked, int $offset, int $end ): array {
		$is_system  = $offset + 1 < $end && '@' === $masked[ $offset + 1 ];
		$name_start = $offset + ( $is_system ? 2 : 1 );
		$type       = $is_system ? self::TOKEN_SYSTEM_VARIABLE : self::TOKEN_USER_VARIABLE;

		if ( $name_start < $end && false !== strpos( "'\"`", $masked[ $name_start ] ) ) {
			$close = strpos( $masked, $masked[ $name_start ], $name_start + 1 );
			return array( $type, $offset, $close + 1 );
		}

		return array( $type, $offset, $name_start + self::span( $masked, self::word_characters() . '.', $name_start, $end ) );
	}

	/**
	 * Returns the text of a token from the masked copy or the original.
	 *
	 * @param string $source Masked or original statement.
	 * @param array  $token  Token.
	 * @return string
	 */
	private static function text( string $source, array $token ): string {
		return substr( $source, $token[1], $token[2] - $token[1] );
	}

	/**
	 * Checks whether a token is a given keyword, case-insensitive.
	 *
	 * @param string     $masked  Masked statement.
	 * @param array|null $token   Token.
	 * @param string     $keyword Upper-case keyword.
	 * @return bool
	 */
	private static function is_keyword( string $masked, $token, string $keyword ): bool {
		$length = strlen( $keyword );
		return null !== $token
			&& self::TOKEN_WORD === $token[0]
			&& $token[2] - $token[1] === $length
			&& 0 === substr_compare( $masked, $keyword, $token[1], $length, true );
	}

	/**
	 * Checks whether a token is one punctuation character.
	 *
	 * @param string     $masked    Masked statement.
	 * @param array|null $token     Token.
	 * @param string     $character The character.
	 * @return bool
	 */
	private static function is_punctuation( string $masked, $token, string $character ): bool {
		return null !== $token && self::TOKEN_PUNCT === $token[0] && $character === $masked[ $token[1] ];
	}

	/**
	 * Returns the unquoted name of an identifier token.
	 *
	 * @param string     $sql   Original statement.
	 * @param array|null $token Token.
	 * @return string|null Null when the token is not a name.
	 */
	private static function identifier( string $sql, $token ) {
		if ( null === $token ) {
			return null;
		}
		if ( self::TOKEN_WORD === $token[0] ) {
			return self::text( $sql, $token );
		}
		if ( self::TOKEN_IDENT === $token[0] && $token[2] - $token[1] > 2 ) {
			return str_replace( '``', '`', substr( $sql, $token[1] + 1, $token[2] - $token[1] - 2 ) );
		}
		return null;
	}

	/**
	 * Parses `UPDATE [LOW_PRIORITY] [IGNORE] table SET ... [WHERE ...] [ORDER BY ...] [LIMIT ...]`.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after `UPDATE`.
	 * @return Statement
	 */
	private static function parse_update( string $sql, string $masked, int $end, int $offset ): Statement {
		$token = self::token( $masked, $offset, $end );
		if ( self::is_keyword( $masked, $token, 'LOW_PRIORITY' ) ) {
			$token = self::token( $masked, $token[2], $end );
		}
		if ( self::is_keyword( $masked, $token, 'IGNORE' ) ) {
			$token = self::token( $masked, $token[2], $end );
		}

		$table = self::identifier( $sql, $token );
		if ( null === $table ) {
			return self::other();
		}

		// Anything between the table and SET is an alias, a second table, a join, a database name or a partition.
		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_keyword( $masked, $token, 'SET' ) ) {
			return self::other();
		}

		$assignments = self::parse_assignments( $sql, $masked, $end, $token[2], $table );
		if ( null === $assignments ) {
			return self::other();
		}
		list( $set_columns, $token ) = $assignments;

		return self::parse_where_order_limit( $sql, $masked, $end, $token, self::UPDATE, $table, $set_columns );
	}

	/**
	 * Parses `DELETE [LOW_PRIORITY] [QUICK] [IGNORE] FROM table [WHERE ...] [ORDER BY ...] [LIMIT ...]`.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after `DELETE`.
	 * @return Statement
	 */
	private static function parse_delete( string $sql, string $masked, int $end, int $offset ): Statement {
		$token = self::token( $masked, $offset, $end );

		// MySQL's grammar accepts these modifiers in any order.
		$modifiers = array( 'LOW_PRIORITY', 'QUICK', 'IGNORE' );
		while ( null !== $token && self::TOKEN_WORD === $token[0] ) {
			$modifier = strtoupper( self::text( $masked, $token ) );
			$position = array_search( $modifier, $modifiers, true );
			if ( false === $position ) {
				break;
			}
			unset( $modifiers[ $position ] );
			$token = self::token( $masked, $token[2], $end );
		}

		// Without FROM right here, this is DELETE t1, t2 FROM ... or DELETE t1 FROM ... JOIN.
		if ( ! self::is_keyword( $masked, $token, 'FROM' ) ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		$table = self::identifier( $sql, $token );
		if ( null === $table ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		return self::parse_where_order_limit( $sql, $masked, $end, $token, self::DELETE, $table, array() );
	}

	/**
	 * Parses the optional `WHERE`, `ORDER BY` and `LIMIT` at the end of an update or delete.
	 *
	 * @param string     $sql             Original statement.
	 * @param string     $masked          Masked statement.
	 * @param int        $end             End of the statement body.
	 * @param array|null $token           First token after the table or the `SET` list.
	 * @param string     $statement_class UPDATE or DELETE.
	 * @param string     $table           Table name.
	 * @param string[]   $set_columns     `SET` columns of an update.
	 * @return Statement
	 */
	private static function parse_where_order_limit( string $sql, string $masked, int $end, $token, string $statement_class, string $table, array $set_columns ): Statement {
		$where   = null;
		$reasons = array();

		if ( self::is_keyword( $masked, $token, 'WHERE' ) ) {
			$where_start  = $token[2];
			$nested_limit = false;
			$token        = self::skip_expression( $sql, $masked, $end, $where_start, array( 'ORDER', 'LIMIT', 'OFFSET', 'FETCH' ), false, self::MODE_WHERE, $nested_limit );
			if ( false === $token ) {
				return self::other();
			}
			$where_end = null === $token ? $end : $token[1];
			$where     = self::trimmed_slice( $sql, $masked, $where_start, $where_end );
			if ( '' === $where ) {
				return self::other();
			}
			// A subquery with LIMIT picks rows that a second run of the WHERE need not pick again.
			if ( $nested_limit ) {
				$reasons[] = self::REASON_LIMIT;
			}
		}

		// ORDER BY without LIMIT does not change which rows are written, but the server still evaluates it for every row,
		// so it gets the same call check as SET: a stored function there could write rows that are not recorded.
		if ( self::is_keyword( $masked, $token, 'ORDER' ) ) {
			$token = self::token( $masked, $token[2], $end );
			if ( ! self::is_keyword( $masked, $token, 'BY' ) ) {
				return self::other();
			}
			$token = self::skip_expression( $sql, $masked, $end, $token[2], array( 'LIMIT', 'OFFSET', 'FETCH' ), false, self::MODE_SET );
			if ( false === $token ) {
				return self::other();
			}
		}

		// MariaDB also limits rows with OFFSET n ROWS and FETCH FIRST|NEXT n ROWS ONLY.
		if ( self::is_keyword( $masked, $token, 'LIMIT' ) || self::is_keyword( $masked, $token, 'OFFSET' ) || self::is_keyword( $masked, $token, 'FETCH' ) ) {
			$reasons = array( self::REASON_LIMIT );
			$token   = self::skip_expression( $sql, $masked, $end, $token[2], array() );
			if ( false === $token ) {
				return self::other();
			}
		}

		if ( null !== $token ) {
			return self::other();
		}

		return new self( $statement_class, $reasons, $table, $where, $set_columns );
	}

	/**
	 * Skips an expression up to a keyword or comma at parenthesis depth 0.
	 *
	 * A word directly after a `.` is a qualified name, never a keyword.
	 * Depending on $mode, the expression is also refused (false):
	 *
	 * - MODE_SET, for `SET`, `ON DUPLICATE KEY UPDATE` and `ORDER BY`: a call of anything
	 *   but the built-ins in ALLOWED_BEFORE_PARENTHESIS and
	 *   ALLOWED_BEFORE_PARENTHESIS_IN_SET, `:=`, `NEXT VALUE FOR` and
	 *   sequence columns such as `seq.nextval`. They may write rows or advance
	 *   a sequence without being recorded.
	 * - MODE_WHERE, for a condition that is run again for the before-image:
	 *   the same, with only ALLOWED_BEFORE_PARENTHESIS, and also variables,
	 *   clock words and the clauses of a `SELECT` at depth 0. A `LIMIT`,
	 *   `OFFSET` or `FETCH` inside parentheses sets $nested_limit.
	 *
	 * Runs of whitespace, digits, string literals and (inside parentheses)
	 * commas are passed over in one strspn() call, and words and punctuation
	 * are read in place, so that statements with millions of tokens stay
	 * within seconds.
	 *
	 * @param string   $sql           Original statement, to unquote a backticked name.
	 * @param string   $masked        Masked statement.
	 * @param int      $end           End of the statement body.
	 * @param int      $offset        Where the expression starts.
	 * @param string[] $stop_words    Upper-case keywords that end the expression.
	 * @param bool     $stop_at_comma Whether a comma at depth 0 ends the expression.
	 * @param int      $mode          MODE_PLAIN, MODE_SET or MODE_WHERE.
	 * @param bool     $nested_limit  Set to true when a WHERE has a `LIMIT`, `OFFSET` or `FETCH` inside parentheses.
	 * @return array|null|false The stop token, null at the end of the body, false when the expression is refused.
	 */
	private static function skip_expression( string $sql, string $masked, int $end, int $offset, array $stop_words, bool $stop_at_comma = false, int $mode = self::MODE_PLAIN, bool &$nested_limit = false ) {
		$checks_calls = self::MODE_PLAIN !== $mode;
		$is_where     = self::MODE_WHERE === $mode;
		$depth        = 0;
		// What stands before the current token: '' at the start or after punctuation, 'word', 'qualified' (a word after `.`), or 'value'.
		// The text of a previous word is only upper-cased when a `(` or `VALUE` needs it.
		$previous_kind  = '';
		$previous_start = 0;
		$previous_end   = 0;
		$after_dot      = false;
		// End of the last word, quoted identifier or variable; a `.` right there is a qualifier separator.
		$name_end = -1;

		while ( true ) {
			$skipped = $offset < $end ? strspn( $masked, ( $stop_at_comma && 0 === $depth ) ? self::SKIPPABLE : self::SKIPPABLE_OR_COMMA, $offset, $end - $offset ) : 0;
			if ( $skipped > 0 ) {
				$landing = $offset + $skipped;
				if ( false !== strpos( self::DIGITS, $masked[ $landing - 1 ] ) ) {
					$landing = self::skip_landing( $masked, $offset, $landing, $end );
				}
				if ( 1 === $landing - $offset ) {
					$byte         = $masked[ $offset ];
					$skipped_kind = ',' === $byte ? '' : ( false !== strpos( self::WHITESPACE, $byte ) ? null : 'value' );
				} else {
					$skipped_kind = self::kind_of_skipped_bytes( $masked, $offset, $landing );
				}
				if ( null !== $skipped_kind ) {
					$previous_kind = $skipped_kind;
					$after_dot     = false;
				}
				$offset = $landing;
			}
			if ( $offset >= $end ) {
				return 0 === $depth ? null : false;
			}

			$char  = $masked[ $offset ];
			$class = self::$token_classes[ $char ] ?? self::TOKEN_PUNCT;

			if ( self::TOKEN_WORD === $class ) {
				$start   = $offset;
				$length  = strspn( $masked, self::$word_characters, $offset, $end - $offset );
				$offset += $length;
				// No keyword checked here is shorter than 3 or longer than 17 bytes.
				$word = ( $length >= 3 && $length <= 17 ) ? strtoupper( substr( $masked, $start, $length ) ) : '';

				if ( $after_dot ) {
					if ( $checks_calls && isset( self::SEQUENCE_COLUMNS[ $word ] ) ) {
						return false;
					}
					$previous_kind = 'qualified';
				} else {
					if ( $checks_calls && 'VALUE' === $word && 'word' === $previous_kind && in_array( self::upper_text( $masked, $previous_start, $previous_end ), array( 'NEXT', 'PREVIOUS' ), true ) ) {
						return false;
					}
					if ( $is_where && isset( self::CLOCK_WORDS[ $word ] ) ) {
						return false;
					}
					if ( 0 === $depth ) {
						// MariaDB returns rows with RETURNING; it would otherwise end up in the WHERE text.
						if ( 'RETURNING' === $word || ( $is_where && isset( self::CLAUSES_NOT_IN_WHERE[ $word ] ) ) ) {
							return false;
						}
						if ( '' !== $word && in_array( $word, $stop_words, true ) ) {
							return array( self::TOKEN_WORD, $start, $offset );
						}
					} elseif ( $is_where && ( 'LIMIT' === $word || 'OFFSET' === $word || 'FETCH' === $word ) ) {
						$nested_limit = true;
					}
					$previous_kind = 'word';
				}//end if
				$previous_start = $start;
				$previous_end   = $offset;
				$name_end       = $offset;
				$after_dot      = false;
				continue;
			}//end if

			// As in MySQL, a `.` directly after a name separates a qualifier, and the identifier after it may start with
			// digits: x.1CONCAT is one name, not x, the number .1 and CONCAT.
			if ( '.' === $char && $name_end === $offset && $offset + 1 < $end && self::span( $masked, self::$word_characters, $offset + 1, $end ) > 0 ) {
				$start  = $offset + 1;
				$offset = $start + self::span( $masked, self::$word_characters, $start, $end );
				if ( $checks_calls && isset( self::SEQUENCE_COLUMNS[ self::upper_text( $masked, $start, $offset ) ] ) ) {
					return false;
				}
				$previous_kind = 'qualified';
				$name_end      = $offset;
				$after_dot     = false;
				continue;
			}

			$is_dot = '.' === $char && ( $offset + 1 >= $end || false === strpos( self::DIGITS, $masked[ $offset + 1 ] ) );
			if ( self::TOKEN_PUNCT === $class || $is_dot ) {
				++$offset;
				if ( '(' === $char || ')' === $char ) {
					if ( '(' === $char && $checks_calls && ! self::may_precede_parenthesis( $mode, $previous_kind, 'word' === $previous_kind ? self::upper_text( $masked, $previous_start, $previous_end ) : '' ) ) {
						return false;
					}
					// A run of the same parenthesis is counted at once: deeply nested input would otherwise cost one step each.
					$run     = self::span( $masked, $char, $offset, $end );
					$offset += $run;
					$depth  += '(' === $char ? 1 + $run : -1 - $run;
					if ( $depth < 0 ) {
						return false;
					}
				} elseif ( ',' === $char && 0 === $depth && $stop_at_comma ) {
					return array( self::TOKEN_PUNCT, $offset - 1, $offset );
				} elseif ( ':' === $char && $checks_calls ) {
					return false;
				}
				$previous_kind = '';
				$name_end      = -1;
				$after_dot     = $is_dot;
				continue;
			}//end if

			// Quoted identifiers, numbers glued to a letter or `.`, and variables.
			$token  = self::token( $masked, $offset, $end );
			$offset = $token[2];
			if ( self::TOKEN_USER_VARIABLE === $token[0] || self::TOKEN_SYSTEM_VARIABLE === $token[0] ) {
				$sigil_length = self::TOKEN_USER_VARIABLE === $token[0] ? 1 : 2;
				$empty_name   = $sigil_length === $token[2] - $token[1];
				if ( $is_where || $empty_name ) {
					return false;
				}
			}
			// MySQL unquotes a backticked name before it checks for a sequence column: s.`nextval`.
			if ( $after_dot && $checks_calls && self::TOKEN_IDENT === $token[0] ) {
				$name = str_replace( '``', '`', substr( $sql, $token[1] + 1, $token[2] - $token[1] - 2 ) );
				if ( strlen( $name ) <= 20 && isset( self::SEQUENCE_COLUMNS[ strtoupper( $name ) ] ) ) {
					return false;
				}
			}
			$is_name       = self::TOKEN_IDENT === $token[0] || self::TOKEN_USER_VARIABLE === $token[0] || self::TOKEN_SYSTEM_VARIABLE === $token[0];
			$name_end      = $is_name ? $offset : -1;
			$previous_kind = $after_dot ? 'qualified' : 'value';
			$after_dot     = false;
		}//end while
	}

	/**
	 * Upper-cased text of a word, at most 20 bytes: longer words are no keyword or function on any list.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $start  Start of the word.
	 * @param int    $end    End of the word.
	 * @return string
	 */
	private static function upper_text( string $masked, int $start, int $end ): string {
		return $end - $start > 20 ? '' : strtoupper( substr( $masked, $start, $end - $start ) );
	}

	/**
	 * Where to continue after a run of skippable bytes.
	 *
	 * Digits directly followed by a letter or `.` are left to token(), which
	 * knows where MySQL ends a number (`1.5WHERE`, `1E0WHERE`) and when digits
	 * start an identifier.
	 *
	 * @param string $masked  Masked statement.
	 * @param int    $offset  Start of the run.
	 * @param int    $landing End of the run.
	 * @param int    $end     End of the statement body.
	 * @return int
	 */
	private static function skip_landing( string $masked, int $offset, int $landing, int $end ): int {
		if ( $landing >= $end || false === strpos( self::DIGITS, $masked[ $landing - 1 ] ) ) {
			return $landing;
		}
		$next = $masked[ $landing ];
		if ( '.' !== $next && self::TOKEN_WORD !== ( self::$token_classes[ $next ] ?? self::TOKEN_PUNCT ) ) {
			return $landing;
		}
		while ( $landing > $offset && false !== strpos( self::DIGITS, $masked[ $landing - 1 ] ) ) {
			--$landing;
		}
		return $landing;
	}

	/**
	 * What a run of skipped bytes leaves before the next token.
	 *
	 * @param string $masked  Masked statement.
	 * @param int    $offset  Start of the run.
	 * @param int    $landing End of the run.
	 * @return string|null '' after a comma, 'value' after a number or string, null when the run was only whitespace.
	 */
	private static function kind_of_skipped_bytes( string $masked, int $offset, int $landing ) {
		$last = $landing - 1;
		while ( $last >= $offset && false !== strpos( self::WHITESPACE, $masked[ $last ] ) ) {
			--$last;
		}
		if ( $last < $offset ) {
			return null;
		}
		return ',' === $masked[ $last ] ? '' : 'value';
	}

	/**
	 * Checks whether what stands before a `(` opens a subquery or a list, or calls an accepted built-in.
	 *
	 * @param int    $mode          MODE_SET or MODE_WHERE.
	 * @param string $previous_kind '', 'word', 'qualified' or 'value'.
	 * @param string $previous_word The word, upper case, when $previous_kind is 'word'.
	 * @return bool
	 */
	private static function may_precede_parenthesis( int $mode, string $previous_kind, string $previous_word ): bool {
		if ( '' === $previous_kind ) {
			return true;
		}
		if ( 'word' !== $previous_kind ) {
			return false;
		}
		return isset( self::ALLOWED_BEFORE_PARENTHESIS[ $previous_word ] )
			|| ( self::MODE_SET === $mode && isset( self::ALLOWED_BEFORE_PARENTHESIS_IN_SET[ $previous_word ] ) );
	}

	/**
	 * Cuts a range from the original statement, without whitespace and comments at either end.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement, in which comments are spaces.
	 * @param int    $start  Start offset.
	 * @param int    $end    End offset.
	 * @return string
	 */
	private static function trimmed_slice( string $sql, string $masked, int $start, int $end ): string {
		$start += self::span( $masked, self::WHITESPACE, $start, $end );

		// PHP has no reverse strspn(); trimming in chunks keeps a long trailing comment from costing one step per byte.
		while ( $end > $start ) {
			$chunk_start = max( $start, $end - 8192 );
			$trimmed     = rtrim( substr( $masked, $chunk_start, $end - $chunk_start ), self::WHITESPACE );
			if ( '' !== $trimmed ) {
				$end = $chunk_start + strlen( $trimmed );
				break;
			}
			$end = $chunk_start;
		}
		return substr( $sql, $start, $end - $start );
	}

	/**
	 * Parses `column = expression, ...` after `SET` or `ON DUPLICATE KEY UPDATE`.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after the keyword.
	 * @param string $table  Table name; the only qualifier allowed on a column.
	 * @return array|null The distinct columns, the token after the list and the columns assigned only
	 *                    `VALUES()` of themselves, or null when the list is not understood.
	 */
	private static function parse_assignments( string $sql, string $masked, int $end, int $offset, string $table ) {
		$columns     = array();
		$seen        = array();
		$from_values = array();
		while ( true ) {
			$token  = self::token( $masked, $offset, $end );
			$column = self::identifier( $sql, $token );
			if ( null === $column ) {
				return null;
			}

			$token = self::token( $masked, $token[2], $end );
			if ( self::is_punctuation( $masked, $token, '.' ) ) {
				if ( $column !== $table ) {
					return null;
				}
				$token  = self::token( $masked, $token[2], $end );
				$column = self::identifier( $sql, $token );
				if ( null === $column ) {
					return null;
				}
				$token = self::token( $masked, $token[2], $end );
			}

			if ( ! self::is_punctuation( $masked, $token, '=' ) ) {
				return null;
			}
			$is_values_of_itself = self::is_values_of( $sql, $masked, $end, $token[2], $column );
			if ( ! isset( $seen[ $column ] ) ) {
				$seen[ $column ]        = true;
				$columns[]              = $column;
				$from_values[ $column ] = $is_values_of_itself;
			} elseif ( ! $is_values_of_itself ) {
				$from_values[ $column ] = false;
			}

			$token = self::skip_expression( $sql, $masked, $end, $token[2], array( 'WHERE', 'ORDER', 'LIMIT' ), true, self::MODE_SET );
			if ( false === $token ) {
				return null;
			}
			if ( ! self::is_punctuation( $masked, $token, ',' ) ) {
				return array( $columns, $token, array_keys( array_filter( $from_values ) ) );
			}
			$offset = $token[2];
		}//end while
	}

	/**
	 * Checks whether the expression at $offset is exactly `VALUES(<column>)`, ending at a `,` or the end.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after the `=`.
	 * @param string $column The assigned column, unquoted.
	 * @return bool
	 */
	private static function is_values_of( string $sql, string $masked, int $end, int $offset, string $column ): bool {
		$token = self::token( $masked, $offset, $end );
		if ( ! self::is_keyword( $masked, $token, 'VALUES' ) ) {
			return false;
		}
		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_punctuation( $masked, $token, '(' ) ) {
			return false;
		}
		$token = self::token( $masked, $token[2], $end );
		$name  = self::identifier( $sql, $token );
		if ( null === $name || 0 !== strcasecmp( $name, $column ) ) {
			return false;
		}
		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_punctuation( $masked, $token, ')' ) ) {
			return false;
		}
		$token = self::token( $masked, $token[2], $end );
		return null === $token || self::is_punctuation( $masked, $token, ',' );
	}

	/**
	 * Parses `INSERT [LOW_PRIORITY | HIGH_PRIORITY] INTO table (columns) VALUES (one row) [ON DUPLICATE KEY UPDATE ...]`.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after `INSERT`.
	 * @return Statement
	 */
	private static function parse_insert( string $sql, string $masked, int $end, int $offset ): Statement {
		$token = self::token( $masked, $offset, $end );
		if ( self::is_keyword( $masked, $token, 'LOW_PRIORITY' ) || self::is_keyword( $masked, $token, 'HIGH_PRIORITY' ) ) {
			$token = self::token( $masked, $token[2], $end );
		}
		// IGNORE and DELAYED end up here too: INSERT IGNORE may silently skip the row.
		if ( ! self::is_keyword( $masked, $token, 'INTO' ) ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		$table = self::identifier( $sql, $token );
		if ( null === $table ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_punctuation( $masked, $token, '(' ) ) {
			return self::other();
		}

		$columns = array();
		do {
			$token  = self::token( $masked, $token[2], $end );
			$column = self::identifier( $sql, $token );
			if ( null === $column ) {
				return self::other();
			}
			$columns[] = $column;
			$token     = self::token( $masked, $token[2], $end );
		} while ( self::is_punctuation( $masked, $token, ',' ) );

		if ( ! self::is_punctuation( $masked, $token, ')' ) ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_keyword( $masked, $token, 'VALUES' ) ) {
			return self::other();
		}
		$token = self::token( $masked, $token[2], $end );
		if ( ! self::is_punctuation( $masked, $token, '(' ) ) {
			return self::other();
		}

		$values = array();
		do {
			$value = self::parse_value( $sql, $masked, $end, $token[2] );
			if ( null === $value ) {
				return self::other();
			}
			$values[] = $value[0];
			$token    = self::token( $masked, $value[1], $end );
		} while ( self::is_punctuation( $masked, $token, ',' ) );

		if ( ! self::is_punctuation( $masked, $token, ')' ) || count( $values ) !== count( $columns ) ) {
			return self::other();
		}

		$token = self::token( $masked, $token[2], $end );
		if ( null === $token ) {
			return new self( self::INSERT, array(), $table, null, array(), $columns, $values );
		}

		// A comma here starts a second row; AS starts a row alias.
		foreach ( array( 'ON', 'DUPLICATE', 'KEY', 'UPDATE' ) as $keyword ) {
			if ( ! self::is_keyword( $masked, $token, $keyword ) ) {
				return self::other();
			}
			$offset = $token[2];
			$token  = self::token( $masked, $offset, $end );
		}

		$assignments = self::parse_assignments( $sql, $masked, $end, $offset, $table );
		if ( null === $assignments || null !== $assignments[1] ) {
			return self::other();
		}

		return new self( self::UPSERT, array(), $table, null, $assignments[0], $columns, $values, null, false, $assignments[2] );
	}

	/**
	 * Parses one plain literal of a `VALUES` list.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Where the value starts.
	 * @return array|null The value (string or null) and the offset after it, or null for anything but a quoted string, a number or `NULL`.
	 */
	private static function parse_value( string $sql, string $masked, int $end, int $offset ) {
		$token = self::token( $masked, $offset, $end );
		if ( null === $token ) {
			return null;
		}

		if ( self::TOKEN_STRING === $token[0] ) {
			$quote = $sql[ $token[1] ];
			$body  = substr( $sql, $token[1] + 1, $token[2] - $token[1] - 2 );
			return array( self::unescape( $body, $quote ), $token[2] );
		}

		if ( self::is_keyword( $masked, $token, 'NULL' ) ) {
			return array( null, $token[2] );
		}

		$number = $token;
		if ( self::is_punctuation( $masked, $token, '-' ) || self::is_punctuation( $masked, $token, '+' ) ) {
			// Only a sign written directly before the digits; anything else is an expression.
			$number = self::token( $masked, $token[2], $end );
			if ( null === $number || $number[1] !== $token[2] ) {
				return null;
			}
		}
		if ( self::TOKEN_NUMBER !== $number[0] ) {
			return null;
		}
		return array( substr( $sql, $token[1], $number[2] - $token[1] ), $number[2] );
	}

	/**
	 * Finds the end of an unsigned decimal number: `digits[.digits][e[+-]digits]` or `.digits[e[+-]digits]`.
	 *
	 * Digits followed by a letter other than an exponent are not a number but
	 * an identifier, as in MySQL; that also covers hex (`0x41`) and bit
	 * (`0b1`) literals, which are not plain values.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $offset Where the number would start.
	 * @param int    $end    End of the statement body.
	 * @return int|null Offset after the number, or null when no number starts here.
	 */
	private static function number_end( string $masked, int $offset, int $end ) {
		$integer_digits = self::span( $masked, self::DIGITS, $offset, $end );
		$position       = $offset + $integer_digits;
		if ( $integer_digits > 0 && ( $position >= $end || self::TOKEN_PUNCT === ( self::$token_classes[ $masked[ $position ] ] ?? self::TOKEN_PUNCT ) ) ) {
			return $position;
		}
		$has_dot  = $position < $end && '.' === $masked[ $position ];
		$fraction = $has_dot ? self::span( $masked, self::DIGITS, $position + 1, $end ) : 0;

		if ( 0 === $integer_digits && 0 === $fraction ) {
			return null;
		}
		if ( $has_dot ) {
			$position += 1 + $fraction;
		}

		$exponent_end = self::exponent_end( $masked, $position, $end );
		if ( null !== $exponent_end ) {
			return $exponent_end;
		}
		if ( ! $has_dot && self::span( $masked, self::word_characters(), $position, $end ) > 0 ) {
			return null;
		}
		return $position;
	}

	/**
	 * Finds the end of an exponent `e[+-]digits` at an offset.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $offset Where the `e` would be.
	 * @param int    $end    End of the statement body.
	 * @return int|null Offset after the exponent, or null when there is none.
	 */
	private static function exponent_end( string $masked, int $offset, int $end ) {
		if ( $offset >= $end || ( 'e' !== $masked[ $offset ] && 'E' !== $masked[ $offset ] ) ) {
			return null;
		}
		$digits_start = $offset + 1;
		if ( $digits_start < $end && ( '+' === $masked[ $digits_start ] || '-' === $masked[ $digits_start ] ) ) {
			++$digits_start;
		}
		$digits = self::span( $masked, self::DIGITS, $digits_start, $end );
		return 0 === $digits ? null : $digits_start + $digits;
	}

	/**
	 * Length of the run of the given bytes at an offset, never past the body end.
	 *
	 * @param string $subject    Text.
	 * @param string $characters Allowed bytes.
	 * @param int    $offset     Start.
	 * @param int    $end        End of the statement body.
	 * @return int
	 */
	private static function span( string $subject, string $characters, int $offset, int $end ): int {
		return $offset < $end ? strspn( $subject, $characters, $offset, $end - $offset ) : 0;
	}

	/**
	 * Turns the body of a quoted literal into its value, with MySQL's escape rules.
	 *
	 * @param string $body  Text between the quotes, as written.
	 * @param string $quote The quote character.
	 * @return string
	 */
	private static function unescape( string $body, string $quote ): string {
		$stops  = '\\' . $quote;
		$length = strlen( $body );
		$offset = strcspn( $body, $stops );
		if ( $offset === $length ) {
			return $body;
		}

		$value = substr( $body, 0, $offset );
		while ( $offset < $length ) {
			// The scanner guarantees that a backslash or quote here is followed by the byte it pairs with.
			$escaped = $body[ $offset + 1 ];
			if ( '\\' === $body[ $offset ] ) {
				$value .= isset( self::BACKSLASH_ESCAPES[ $escaped ] ) ? self::BACKSLASH_ESCAPES[ $escaped ] : $escaped;
			} else {
				$value .= $quote;
			}
			$offset += 2;

			$run = $offset < $length ? strcspn( $body, $stops, $offset ) : 0;
			if ( $run > 0 ) {
				$value  .= substr( $body, $offset, $run );
				$offset += $run;
			}
		}
		return $value;
	}

	/**
	 * Classifies `START TRANSACTION`, `BEGIN`, `COMMIT`, `ROLLBACK`, `SAVEPOINT`, `RELEASE SAVEPOINT` and `XA`.
	 *
	 * When the effect on an open transaction is unclear, the answer is
	 * TRANSACTION_OPEN: journal writes then wait, which is safe.
	 *
	 * @param string $keyword First keyword, upper case.
	 * @param string $masked  Masked statement.
	 * @param int    $end     End of the statement body.
	 * @param int    $offset  Offset after the keyword.
	 * @return Statement
	 */
	private static function parse_transaction_control( string $keyword, string $masked, int $end, int $offset ): Statement {
		$words = self::remaining_words( $masked, $offset, $end );

		switch ( $keyword ) {
			case 'START':
				if ( array( 'TRANSACTION' ) !== array_slice( $words, 0, 1 ) ) {
					return self::other();
				}
				return self::transaction( self::TRANSACTION_OPEN );

			case 'BEGIN':
				// BEGIN NOT ATOMIC starts a MariaDB compound statement that runs its own writes.
				if ( array() !== $words && array( 'WORK' ) !== $words ) {
					return self::other();
				}
				return self::transaction( self::TRANSACTION_OPEN );

			case 'XA':
				return self::transaction( self::TRANSACTION_OPEN );

			case 'SAVEPOINT':
				return self::transaction( null );

			case 'RELEASE':
				if ( array( 'SAVEPOINT' ) !== array_slice( $words, 0, 1 ) ) {
					return self::other();
				}
				return self::transaction( null );
		}//end switch

		// COMMIT or ROLLBACK [WORK] [AND [NO] CHAIN] [[NO] RELEASE], or ROLLBACK [WORK] TO [SAVEPOINT] name.
		if ( array( 'WORK' ) === array_slice( $words, 0, 1 ) ) {
			array_shift( $words );
		}
		if ( 'ROLLBACK' === $keyword && array( 'TO' ) === array_slice( $words, 0, 1 ) ) {
			return self::transaction( null );
		}

		$closing_forms = array(
			array(),
			array( 'AND', 'NO', 'CHAIN' ),
			array( 'RELEASE' ),
			array( 'NO', 'RELEASE' ),
			array( 'AND', 'NO', 'CHAIN', 'RELEASE' ),
			array( 'AND', 'NO', 'CHAIN', 'NO', 'RELEASE' ),
		);
		return self::transaction( in_array( $words, $closing_forms, true ) ? self::TRANSACTION_CLOSE : self::TRANSACTION_OPEN );
	}

	/**
	 * A transaction control statement.
	 *
	 * @param string|null $effect TRANSACTION_OPEN, TRANSACTION_CLOSE or null.
	 * @return Statement
	 */
	private static function transaction( $effect ): Statement {
		return new self( self::TRANSACTION, array( self::REASON_TRANSACTION ), null, null, array(), array(), array(), $effect );
	}

	/**
	 * Upper-cased text of the first tokens up to the end of the body; non-word tokens are kept as written.
	 *
	 * Transaction control statements are short. After eight tokens the list
	 * ends with `...`, so that no known form matches a longer statement and
	 * a large one costs no memory.
	 *
	 * @param string $masked Masked statement.
	 * @param int    $offset Where to start.
	 * @param int    $end    End of the statement body.
	 * @return string[]
	 */
	private static function remaining_words( string $masked, int $offset, int $end ): array {
		$words = array();
		$token = self::token( $masked, $offset, $end );
		while ( null !== $token ) {
			if ( 8 === count( $words ) ) {
				$words[] = '...';
				break;
			}
			$words[] = strtoupper( self::text( $masked, $token ) );
			$token   = self::token( $masked, $token[2], $end );
		}
		return $words;
	}

	/**
	 * Classifies a `SET` statement: transaction control when it names `autocommit`, other otherwise.
	 *
	 * An assignment closes the transaction only in one of the plain session
	 * spellings (`autocommit`, `SESSION autocommit`, `LOCAL autocommit`,
	 * `@@autocommit`, `@@session.autocommit`, `@@local.autocommit`) with the
	 * value 1 or `ON`. Every other `SET` that names `autocommit` opens it:
	 * `SET GLOBAL` and `SET PERSIST` change only the default for new
	 * sessions, and a spelling this code does not know is treated the safe
	 * way. If one assignment opens, the statement opens.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param int    $end    End of the statement body.
	 * @param int    $offset Offset after `SET`.
	 * @return Statement
	 */
	private static function parse_set( string $sql, string $masked, int $end, int $offset ): Statement {
		$names_autocommit = false;
		$opens            = false;

		while ( true ) {
			// A plain session spelling has at most two tokens; a third only shows that it is something else.
			$target   = array();
			$mentions = false;
			$token    = self::token( $masked, $offset, $end );
			while ( null !== $token && ! self::is_punctuation( $masked, $token, '=' ) && ! self::is_punctuation( $masked, $token, ',' ) && ! self::is_punctuation( $masked, $token, ':' ) ) {
				$mentions = $mentions || self::names_autocommit( $sql, $masked, $token );
				if ( count( $target ) < 3 ) {
					$target[] = $token;
				}
				$token = self::token( $masked, $token[2], $end );
			}
			$names_autocommit = $names_autocommit || $mentions;

			if ( self::is_punctuation( $masked, $token, ':' ) ) {
				$token = self::token( $masked, $token[2], $end );
				if ( ! self::is_punctuation( $masked, $token, '=' ) ) {
					$opens = true;
					break;
				}
			}

			$closes = false;
			if ( self::is_punctuation( $masked, $token, '=' ) ) {
				$value_start = $token[2];
				$token       = self::skip_expression( $sql, $masked, $end, $value_start, array(), true );
				if ( false === $token ) {
					$opens = true;
					break;
				}
				if ( $mentions && self::is_plain_session_autocommit( $masked, $target ) ) {
					$value  = strtoupper( self::trimmed_slice( $sql, $masked, $value_start, null === $token ? $end : $token[1] ) );
					$closes = '1' === $value || 'ON' === $value;
				}
			}
			if ( $mentions && ! $closes ) {
				$opens = true;
			}

			if ( null === $token ) {
				break;
			}
			$offset = $token[2];
		}//end while

		if ( ! $names_autocommit ) {
			return self::other();
		}
		return new self( self::TRANSACTION, array( self::REASON_TRANSACTION ), null, null, array(), array(), array(), $opens ? self::TRANSACTION_OPEN : self::TRANSACTION_CLOSE, true );
	}

	/**
	 * Checks whether a token of a `SET` target names the system variable `autocommit`, in any spelling.
	 *
	 * Matches the word, the quoted identifier, a string literal (MariaDB
	 * accepts `@@session.'autocommit'`) and any part of a system variable
	 * (`@@autocommit`, `@@x.autocommit`, @@`autocommit`). A user variable
	 * (`@autocommit`) is not the system variable.
	 *
	 * @param string $sql    Original statement.
	 * @param string $masked Masked statement.
	 * @param array  $token  Token.
	 * @return bool
	 */
	private static function names_autocommit( string $sql, string $masked, array $token ): bool {
		if ( self::TOKEN_SYSTEM_VARIABLE === $token[0] ) {
			$name = substr( $sql, $token[1] + 2, $token[2] - $token[1] - 2 );
			$name = str_replace( '`', '', $name );
			return in_array( 'AUTOCOMMIT', explode( '.', strtoupper( $name ) ), true );
		}
		if ( self::TOKEN_STRING === $token[0] ) {
			// MariaDB accepts a quoted string as the name: @@session.'autocommit'.
			$name = self::unescape( substr( $sql, $token[1] + 1, $token[2] - $token[1] - 2 ), $sql[ $token[1] ] );
		} else {
			$name = self::identifier( $sql, $token );
		}
		return null !== $name && 'AUTOCOMMIT' === strtoupper( $name );
	}

	/**
	 * Checks whether a `SET` target is one of the plain session spellings of `autocommit`.
	 *
	 * @param string $masked Masked statement.
	 * @param array  $target The first tokens of the target, at most three.
	 * @return bool
	 */
	private static function is_plain_session_autocommit( string $masked, array $target ): bool {
		$texts = array();
		foreach ( $target as $token ) {
			if ( self::TOKEN_IDENT === $token[0] || self::TOKEN_STRING === $token[0] ) {
				return false;
			}
			$texts[] = strtoupper( self::text( $masked, $token ) );
		}
		return in_array(
			implode( ' ', $texts ),
			array( 'AUTOCOMMIT', 'SESSION AUTOCOMMIT', 'LOCAL AUTOCOMMIT', '@@AUTOCOMMIT', '@@SESSION.AUTOCOMMIT', '@@LOCAL.AUTOCOMMIT' ),
			true
		);
	}
}
