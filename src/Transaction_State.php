<?php
/**
 * What the recorder knows about the command's transactions.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Follows whether a transaction may be open on the shared connection.
 *
 * Three facts, each applied once a statement has run: a transaction opened
 * with START TRANSACTION or the like, autocommit turned off, and an unknown
 * state after a statement that could open a transaction unseen. While any
 * of them holds, a journal write would become part of the command's
 * transaction.
 *
 * @since 1.0.0
 */
final class Transaction_State {

	/**
	 * First keywords of statements of class `other` that cannot open a
	 * transaction: SET (every SET that names autocommit is transaction
	 * control) and statements that write rows.
	 */
	private const KEYWORDS_THAT_OPEN_NOTHING = array( 'SET', 'UPDATE', 'DELETE', 'INSERT', 'REPLACE', 'WITH', 'LOAD', 'DO' );

	/**
	 * START TRANSACTION, BEGIN, COMMIT AND CHAIN or XA ran, and no COMMIT or ROLLBACK since.
	 *
	 * @var bool
	 */
	private $explicitly_open = false;

	/**
	 * Autocommit is off. COMMIT and ROLLBACK do not turn it on again.
	 *
	 * @var bool
	 */
	private $autocommit_off = false;

	/**
	 * A statement ran whose effect on transactions is unknown. Stays until the package's own ROLLBACK at close.
	 *
	 * @var bool
	 */
	private $unknown = false;

	/**
	 * Applies the effect of a statement that has run.
	 *
	 * A statement of class `other` changes the state to unknown when
	 * may_open_unseen() says it could open a transaction or turn autocommit
	 * off without the recorder seeing it: when unsure it is open.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement       The statement.
	 * @param bool      $may_open_unseen What may_open_unseen() said about its text.
	 * @param bool      $failed          Whether the server reported an error for it.
	 */
	public function apply( Statement $statement, bool $may_open_unseen, bool $failed ) {
		$effect = $statement->get_transaction();
		// A COMMIT or ROLLBACK that failed may have left the transaction open.
		$closed = Statement::TRANSACTION_CLOSE === $effect && ! $failed;

		if ( $statement->sets_autocommit() ) {
			if ( Statement::TRANSACTION_OPEN === $effect ) {
				$this->autocommit_off = true;
			} elseif ( $closed ) {
				// Turning autocommit on also commits an open transaction.
				$this->autocommit_off  = false;
				$this->explicitly_open = false;
			}
		} elseif ( Statement::TRANSACTION_OPEN === $effect ) {
			$this->explicitly_open = true;
		} elseif ( $closed ) {
			$this->explicitly_open = false;
		}

		if ( Statement::OTHER === $statement->get_class() && $may_open_unseen ) {
			$this->unknown = true;
		}
	}

	/**
	 * Whether a transaction may be open once this statement has run, asked before it runs.
	 *
	 * True for the statements that apply() turns into an open transaction,
	 * autocommit off or an unknown state, so that rows held in memory can
	 * be written while their journal writes still commit on their own.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement The statement, not run yet.
	 * @param string    $query     Its text.
	 * @return bool
	 */
	public static function may_open( Statement $statement, string $query ): bool {
		return Statement::TRANSACTION_OPEN === $statement->get_transaction()
			|| ( Statement::OTHER === $statement->get_class() && self::may_open_unseen( $query ) );
	}

	/**
	 * Whether a statement of class `other` could open a transaction or turn autocommit off unseen.
	 *
	 * It cannot when it starts with UPDATE, DELETE, INSERT, REPLACE, WITH,
	 * LOAD or DO, or with SET (every SET that names autocommit is transaction
	 * control). Two SETs are exceptions: one that names `completion_type`,
	 * which makes every later COMMIT open a new transaction, and MariaDB's
	 * `SET STATEMENT ... FOR <statement>`, which counts by every statement
	 * that follows a `FOR`; any other SET whose text contains STATEMENT
	 * (for example behind a comment) counts as unknown. A statement behind a leading comment, CALL,
	 * PREPARE, EXECUTE, LOCK TABLES and anything else could.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The statement.
	 * @return bool
	 */
	public static function may_open_unseen( string $query ): bool {
		$keyword = self::first_keyword( $query );
		if ( ! in_array( $keyword, self::KEYWORDS_THAT_OPEN_NOTHING, true ) ) {
			return true;
		}
		if ( 'SET' !== $keyword ) {
			return false;
		}
		if ( false !== stripos( $query, 'completion_type' ) ) {
			return true;
		}
		if ( false === stripos( $query, 'STATEMENT' ) ) {
			return false;
		}
		if ( 'STATEMENT' !== self::first_keyword( substr( ltrim( $query ), 3 ) ) ) {
			// STATEMENT behind a comment, or inside a value: not read further, so unknown.
			return true;
		}

		// Text after any FOR, also one inside a literal: a false match only makes it unknown.
		if ( false === preg_match_all( '/\bFOR\s+([A-Za-z]+)/i', $query, $inner_keywords ) || array() === $inner_keywords[1] ) {
			return true;
		}
		foreach ( $inner_keywords[1] as $inner_keyword ) {
			$inner_keyword = strtoupper( $inner_keyword );
			if ( 'SET' === $inner_keyword || ! in_array( $inner_keyword, self::KEYWORDS_THAT_OPEN_NOTHING, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The upper-cased first word of a statement, or '' when it starts with anything but a letter.
	 *
	 * @param string $query The statement.
	 * @return string
	 */
	private static function first_keyword( string $query ): string {
		$trimmed = ltrim( $query );
		$length  = strspn( $trimmed, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ' );
		return strtoupper( substr( $trimmed, 0, min( $length, 16 ) ) );
	}

	/**
	 * Takes the server's @@SESSION.autocommit, read with the session check.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $autocommit_on Whether autocommit is on.
	 */
	public function note_server_autocommit( bool $autocommit_on ) {
		$this->autocommit_off = ! $autocommit_on;
	}

	/**
	 * Marks the state as unknown until the closer's own ROLLBACK.
	 *
	 * @since 1.0.0
	 */
	public function mark_unknown() {
		$this->unknown = true;
	}

	/**
	 * Takes the package's own ROLLBACK into account: no transaction is open
	 * afterwards, but autocommit stays as it was.
	 *
	 * @since 1.0.0
	 */
	public function note_rollback() {
		$this->explicitly_open = false;
		$this->unknown         = false;
	}

	/**
	 * Whether a statement whose effect on transactions is unknown ran.
	 *
	 * It stays for the rest of the command; only the closer's own ROLLBACK
	 * clears it (note_rollback()), because no transaction is open after it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_unknown(): bool {
		return $this->unknown;
	}

	/**
	 * Whether a transaction may be open, so that a journal write would become part of it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function may_be_open(): bool {
		return $this->explicitly_open || $this->autocommit_off || $this->unknown;
	}
}
