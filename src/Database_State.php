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
 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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
}
