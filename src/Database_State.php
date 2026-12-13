<?php
/**
 * What wpdb tells the command about its last query.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use Closure;

/**
 * Saves and restores the wpdb properties a package query would change.
 *
 * The recorder sends its own queries inside the `query` filter of the
 * command's statements. Afterwards wpdb must look as the command's own
 * query left it.
 *
 * @since 0.1.0
 */
final class Database_State {

	/**
	 * Public properties that describe the last query.
	 */
	private const RESULT_PROPERTIES = array( 'last_error', 'last_query', 'insert_id', 'rows_affected', 'num_rows' );

	/**
	 * The properties a package query would change, including those that hold null.
	 *
	 * `check_current_query` is protected: wpdb::insert(), update() and
	 * delete() turn it off before they call query(), because they checked
	 * the values already. A package query inside the filter turns it on, and
	 * wpdb would then check and possibly strip the command's own statement.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @return array
	 */
	public static function save( $database ): array {
		$public_properties = get_object_vars( $database );
		$state             = array();
		foreach ( self::RESULT_PROPERTIES as $property ) {
			if ( array_key_exists( $property, $public_properties ) ) {
				$state[ $property ] = $public_properties[ $property ];
			}
		}

		if ( property_exists( $database, 'check_current_query' ) ) {
			$state['check_current_query'] = Closure::bind(
				function () {
					return $this->check_current_query;
				},
				$database,
				get_class( $database )
			)();
		}

		return $state;
	}

	/**
	 * Puts back what save() returned.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @param array  $state    What save() returned.
	 */
	public static function restore( $database, array $state ) {
		foreach ( self::RESULT_PROPERTIES as $property ) {
			if ( array_key_exists( $property, $state ) ) {
				$database->$property = $state[ $property ];
			}
		}

		if ( array_key_exists( 'check_current_query', $state ) ) {
			$check_current_query = $state['check_current_query'];
			Closure::bind(
				function () use ( $check_current_query ) {
					$this->check_current_query = $check_current_query;
				},
				$database,
				get_class( $database )
			)();
		}
	}

	/**
	 * Whether wpdb checks a statement's text before it sends it, and so may send reads of its own first.
	 *
	 * The method wpdb::query() checks a statement that is not ASCII unless
	 * insert(), update() or delete() turned the check off; the check can send
	 * `SHOW FULL COLUMNS` and refuse the statement. Called in the `query`
	 * filter, before any package query, which would turn the check on again.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @param string $query    The statement in the filter.
	 * @return bool
	 */
	public static function checks_text_before_sending( $database, string $query ): bool {
		$state = self::save( $database );
		if ( array_key_exists( 'check_current_query', $state ) && ! $state['check_current_query'] ) {
			return false;
		}
		return 1 === preg_match( '/[^\x00-\x7F]/', $query );
	}

	/**
	 * The reads wpdb sends itself while it checks this statement's text, before it sends it.
	 *
	 * The method strip_invalid_text_from_query() reads the character set of
	 * the statement's table with `SHOW FULL COLUMNS FROM` while wpdb has not
	 * cached it, and may convert the whole statement text with
	 * `SELECT CONVERT( CONVERT( '<text>' USING ...`. Only these exact texts
	 * count, so that a read of the command never passes for one of them.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @param string $query    The statement in the filter, whose text wpdb checks.
	 * @return array[] `exact` (whole texts) and `prefixes` (starts of texts).
	 */
	public static function text_check_reads( $database, string $query ): array {
		$reads = array(
			'exact'    => array(),
			'prefixes' => array(),
		);
		if ( method_exists( $database, 'prepare' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Builds the text wpdb builds, to compare with; nothing is sent.
			$quoted_text = (string) $database->prepare( '%s', $query );
			if ( method_exists( $database, 'remove_placeholder_escape' ) ) {
				$quoted_text = $database->remove_placeholder_escape( $quoted_text );
			}
			$reads['prefixes'][] = 'SELECT CONVERT( CONVERT( ' . $quoted_text . ' USING ';
		}
		if ( ! method_exists( $database, 'get_table_from_query' ) ) {
			return $reads;
		}
		$wpdb_view                         = Closure::bind(
			function () use ( $query ) {
				$table = $this->get_table_from_query( $query );
				return array( $table, is_string( $table ) && isset( $this->table_charset[ strtolower( $table ) ] ) );
			},
			$database,
			get_class( $database )
		)();
		list( $table, $charset_is_cached ) = $wpdb_view;
		if ( is_string( $table ) && '' !== $table && ! $charset_is_cached ) {
			$reads['exact'][] = 'SHOW FULL COLUMNS FROM `' . implode( '`.`', explode( '.', $table ) ) . '`';
		}
		return $reads;
	}

	/**
	 * Whether wpdb refused to send the statement it holds in `last_query`, after it checked its text.
	 *
	 * The wpdb class then sets `last_query` to the statement and `last_error`
	 * to its own fixed message, without sending anything; the next
	 * statement's filter still sees both.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @return bool
	 */
	public static function last_query_was_refused( $database ): bool {
		if ( ! function_exists( '__' ) || ! isset( $database->last_error ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- wpdb's own message, translated as wpdb translates it.
		return __( 'WordPress database error: Could not perform query because it contains invalid data.' ) === (string) $database->last_error;
	}

	/**
	 * The error number of the last statement on wpdb's connection, without a query; 0 without a mysqli connection.
	 *
	 * The recorder reads it when the next statement reaches the filter, by
	 * which time wpdb has cleared its own copy.
	 *
	 * @since 0.1.0
	 *
	 * @param object $database The wpdb object.
	 * @return int
	 */
	public static function last_error_number( $database ): int {
		$connection = isset( $database->dbh ) ? $database->dbh : null;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Reads the result of the command's own statement, opens no connection.
		if ( ! ( $connection instanceof \mysqli ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb has cleared its own copy by the time the next statement reaches the filter.
		return (int) mysqli_errno( $connection );
	}
}
