<?php
/**
 * The few WordPress functions class-wpdb.php calls while it builds a query.
 *
 * Loaded only by generate-wpdb-statements.php, so that the generator runs wpdb
 * without the rest of WordPress.
 *
 * @package Tannich\Undo_Command
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- these replace WordPress's own functions.
// phpcs:disable WordPress.WP.AlternativeFunctions -- no WordPress is loaded.
// phpcs:disable WordPress.Security.EscapeOutput -- writes to the terminal, not to a page.

function __( $text ) {
	return $text;
}
function _doing_it_wrong( $function_name, $message ) {
	fwrite( STDERR, "wpdb: $function_name: $message\n" );
}
function wp_load_translations_early() {
}
function apply_filters( $hook_name, $value ) {
	return $value;
}
function has_filter() {
	return true;
}
function add_filter() {
	return true;
}
