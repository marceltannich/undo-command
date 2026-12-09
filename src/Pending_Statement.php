<?php
/**
 * The statement that ran last and still has to be settled.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Keeps the last statement that was not a read until it is settled, and says whether wpdb has sent it yet.
 *
 * The `query` filter sees a statement before it runs. It is settled at the
 * next filter call or in the closer, once it has run (see docs/design.md
 * "Checking the result").
 *
 * @since 1.0.0
 */
final class Pending_Statement {

	/**
	 * Whether a statement waits to be settled.
	 *
	 * @var bool
	 */
	private $pending = false;

	/**
	 * The statement, until its effect on transactions and the session is applied.
	 *
	 * @var Statement|null
	 */
	private $statement = null;

	/**
	 * Whether it could open a transaction unseen, see Transaction_State::may_open_unseen().
	 *
	 * @var bool
	 */
	private $may_open_unseen = false;

	/**
	 * The reads wpdb sends itself while it checks its text, see Database_State::text_check_reads(); empty when wpdb does not check it.
	 *
	 * @var array[]
	 */
	private $check_reads = array();

	/**
	 * Its text as the filter saw it.
	 *
	 * @var string
	 */
	private $query = '';

	/**
	 * What wpdb's `last_query` held while the filter looked at it.
	 *
	 * @var string
	 */
	private $last_query_before = '';

	/**
	 * Notes a statement the filter looked at; it runs after the filter returns.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $statement         The statement.
	 * @param string    $query             Its text.
	 * @param string    $last_query_before What wpdb's `last_query` held while the filter looked at it.
	 * @param array     $check_reads       The reads wpdb sends while it checks its text, see
	 *                                     Database_State::text_check_reads(); empty when it does not check it.
	 */
	public function note( Statement $statement, string $query, string $last_query_before, array $check_reads = array() ) {
		$this->pending           = true;
		$this->statement         = $statement;
		$this->may_open_unseen   = Transaction_State::may_open_unseen( $query );
		$this->check_reads       = $check_reads;
		$this->query             = $query;
		$this->last_query_before = $last_query_before;
	}

	/**
	 * Whether a statement waits to be settled.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_pending(): bool {
		return $this->pending;
	}

	/**
	 * Whether wpdb has not sent the statement yet, as a read arrives.
	 *
	 * Its `last_query` is still the one from before, or wpdb checks the
	 * statement's text first and the read is exactly one of the reads that
	 * check sends for this statement. Otherwise an empty `last_query` means
	 * that the statement ran and the command called wpdb::flush(), and its
	 * counts are still the connection's.
	 *
	 * @since 1.0.0
	 *
	 * @param string $last_query    What wpdb's `last_query` holds now.
	 * @param string $incoming_read The read the filter looks at now.
	 * @return bool
	 */
	public function has_not_run( string $last_query, string $incoming_read ): bool {
		if ( ! $this->pending || $last_query === $this->query ) {
			return false;
		}
		if ( '' !== $last_query && $last_query === $this->last_query_before ) {
			return true;
		}
		if ( array() === $this->check_reads ) {
			return false;
		}
		if ( in_array( $incoming_read, $this->check_reads['exact'], true ) ) {
			return true;
		}
		foreach ( $this->check_reads['prefixes'] as $prefix ) {
			if ( 0 === strpos( $incoming_read, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether wpdb refused to send the statement after it checked its text: it never ran.
	 *
	 * @since 1.0.0
	 *
	 * @param string $last_query       What wpdb's `last_query` holds now.
	 * @param bool   $wpdb_refused_last Whether wpdb's `last_error` is its refusal of `last_query`, see
	 *                                  Database_State::last_query_was_refused().
	 * @return bool
	 */
	public function was_refused( string $last_query, bool $wpdb_refused_last ): bool {
		return $this->pending && array() !== $this->check_reads && $last_query === $this->query && $wpdb_refused_last;
	}

	/**
	 * Ends the wait and hands over the statement whose effect is still to be applied.
	 *
	 * @since 1.0.0
	 *
	 * @return array|null The statement and whether it could open a transaction unseen, or null.
	 */
	public function take() {
		$this->pending = false;
		if ( null === $this->statement ) {
			return null;
		}
		$taken           = array( $this->statement, $this->may_open_unseen );
		$this->statement = null;
		return $taken;
	}

	/**
	 * Forgets the statement: it did not run as the filter saw it.
	 *
	 * @since 1.0.0
	 */
	public function forget() {
		$this->pending   = false;
		$this->statement = null;
	}
}
