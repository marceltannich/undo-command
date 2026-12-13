<?php
/**
 * Stand-ins for database classes, so that Undo_Command::refusal_reason() can be
 * tested without WordPress, a database server or the SQLite drop-in.
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.NamingConventions.PrefixAllGlobals, Universal.Namespaces.DisallowCurlyBraceSyntax, Universal.Namespaces.DisallowDeclarationWithoutName, Universal.Namespaces.OneDeclarationPerFile, WordPress.DB.RestrictedClasses

namespace {
	if ( ! class_exists( 'WP_SQLite_DB' ) ) {
		/**
		 * The class name the SQLite Database Integration drop-in gives its $wpdb.
		 */
		class WP_SQLite_DB {
			/**
			 * The connection. The drop-in extends wpdb, which has this property.
			 *
			 * @var object|null
			 */
			public $dbh;
		}
	}
}

namespace Tannich\Undo_Command\Tests\Unit {
	/**
	 * A mysqli subclass, as a database drop-in might use. Never connects.
	 */
	final class Mysqli_Subclass_Stub extends \mysqli {
		public function __construct() {
		}
	}
}
