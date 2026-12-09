<?php
/**
 * Which statement wpdb really sent.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * Compares what the recorder's filter saw with what `$wpdb` really sent.
 *
 * A `query` filter added later at the same priority runs after the
 * recorder's and can change a statement. wpdb keeps the statement it sent in
 * `last_query`, so at the next filter call the recorder asks here whether
 * the statement it saw ran as seen. Reads pass without a look at the call
 * stack, so a read is unconfirmed until the next call shows whether `$wpdb`
 * sent it (`last_query` holds it) or another wpdb object did (`last_query`
 * still holds the statement before it).
 *
 * @since 1.0.0
 */
final class Sent_Statements {

	/**
	 * The last statement `$wpdb` is known to have sent, or null.
	 *
	 * @var string|null
	 */
	private $last_seen_query = null;

	/**
	 * The classified form of $last_seen_query when the filter saw it as a statement that is not a read.
	 *
	 * @var Statement|null
	 */
	private $last_seen_statement = null;

	/**
	 * Whether the statement in $last_seen_query was excluded.
	 *
	 * @var bool
	 */
	private $last_seen_excluded = false;

	/**
	 * A read the filter let through, until the next call shows who sent it.
	 *
	 * @var string|null
	 */
	private $unconfirmed_read = null;

	/**
	 * Starts from what wpdb sent before recording started, which no later filter changed.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $last_query wpdb's `last_query` now.
	 */
	public function start( $last_query ) {
		$this->last_seen_query = is_string( $last_query ) ? $last_query : null;
	}

	/**
	 * Notes a read the filter let through.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query The read.
	 */
	public function note_read( string $query ) {
		$this->unconfirmed_read = $query;
	}

	/**
	 * Notes a statement of `$wpdb` that is not a read, as the filter saw it.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $query     The statement.
	 * @param Statement $statement Its classified form.
	 */
	public function note_statement( string $query, Statement $statement ) {
		$this->last_seen_query     = $query;
		$this->last_seen_statement = $statement;
		$this->last_seen_excluded  = false;
	}

	/**
	 * Notes that the last statement was excluded, so that the exclusion can be taken back.
	 *
	 * @since 1.0.0
	 */
	public function note_excluded() {
		$this->last_seen_excluded = true;
	}

	/**
	 * What `$wpdb` sent instead of the statement the filter saw, if anything.
	 *
	 * A statement counts as changed only when it classifies differently:
	 * another class, table, `WHERE`, `SET` columns and which of them keep
	 * `VALUES()`, insert columns or values, reasons or transaction effect.
	 * An appended comment is no change.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $last_query wpdb's `last_query` now.
	 * @return array|null Null when nothing changed; otherwise `statement` (what ran, classified) and
	 *                    `query` (its text), and `excluded` (whether an exclusion has to be taken back).
	 */
	public function changed( $last_query ) {
		$unconfirmed_read       = $this->unconfirmed_read;
		$this->unconfirmed_read = null;
		if ( null === $this->last_seen_query && null === $unconfirmed_read ) {
			return null;
		}
		// One property read per statement; the same string compares by identity first.
		if ( ! is_string( $last_query ) || $last_query === $this->last_seen_query ) {
			// $wpdb sent nothing since: a read in between was another object's.
			return null;
		}
		if ( $last_query === $unconfirmed_read ) {
			$this->note_confirmed( $last_query );
			return null;
		}

		// A read of $wpdb that a later filter changed, or the last statement the filter saw.
		$seen_statement = null === $unconfirmed_read ? $this->last_seen_statement : null;
		$seen_excluded  = null === $unconfirmed_read && $this->last_seen_excluded;
		$this->note_confirmed( $last_query );
		$statement = Statement::parse( $last_query );
		if ( null !== $seen_statement && self::same_shape( $seen_statement, $statement ) ) {
			return null;
		}

		return array(
			'statement' => $statement,
			'query'     => $last_query,
			'excluded'  => $seen_excluded,
		);
	}

	/**
	 * Whether two statements classify the same way.
	 *
	 * @since 1.0.0
	 *
	 * @param Statement $first  A statement.
	 * @param Statement $second Another statement.
	 * @return bool
	 */
	public static function same_shape( Statement $first, Statement $second ): bool {
		return $first->get_class() === $second->get_class()
			&& $first->get_table() === $second->get_table()
			&& $first->get_where() === $second->get_where()
			&& $first->get_set_columns() === $second->get_set_columns()
			&& $first->get_set_columns_from_values() === $second->get_set_columns_from_values()
			&& $first->get_columns() === $second->get_columns()
			&& $first->get_values() === $second->get_values()
			&& $first->get_reasons() === $second->get_reasons()
			&& $first->get_transaction() === $second->get_transaction();
	}

	/**
	 * Takes a statement as the last one `$wpdb` sent, with nothing seen about it.
	 *
	 * @param string $query The statement.
	 */
	private function note_confirmed( string $query ) {
		$this->last_seen_query     = $query;
		$this->last_seen_statement = null;
		$this->last_seen_excluded  = false;
	}
}
