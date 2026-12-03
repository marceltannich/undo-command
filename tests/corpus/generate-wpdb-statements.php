<?php
/**
 * Writes the corpus statements that WordPress's own wpdb produces.
 *
 * Not needed by `composer phpunit`: the generated .sql files are committed.
 * Run it again after a WordPress update to see whether wpdb changed its SQL:
 *
 *     php tests/corpus/generate-wpdb-statements.php
 *
 * It loads class-wpdb.php from roots/wordpress-no-content and escapes values
 * through a real MySQL connection, as wpdb does on a site, so it needs the
 * database variables from docs/testing.md (WP_CLI_TEST_DBHOST and so on). No
 * query is sent to the server: query() only captures the SQL.
 *
 * Three statements are not built by a wpdb helper. Their SQL template is
 * copied from the source and escaped through wpdb::prepare():
 *
 * - add-option-upsert: SQL template copied from wp-includes/option.php
 *   add_option(), WordPress 7.1.5, escaped through wpdb::prepare().
 * - search-replace-2-sql-mode: SQL template copied from search-replace-command
 *   src/Search_Replace_Command.php sql_handle_col(), WP-CLI 2.11.0 Phar,
 *   escaped through wpdb::prepare().
 * - search-replace-3-sql-mode: SQL template copied from search-replace-command
 *   src/Search_Replace_Command.php sql_handle_col(), WP-CLI 3.0.1 Phar,
 *   escaped through wpdb::prepare().
 *
 * search-replace in PHP mode calls wpdb::update() per row and column in
 * php_handle_col(), in WP-CLI 2.11.0 and 3.0.1 alike; that one is built by
 * wpdb::update() here.
 *
 * @package Tannich\Undo_Command
 */

// phpcs:disable WordPress.Files.FileName -- a script that declares its helper class, not a class file.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- builds serialized option values as WordPress stores them.
// phpcs:disable WordPress.DB.SlowDBQuery -- column names in generated statements, no query runs.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- stand-alone script, not loaded by the package.
// phpcs:disable WordPress.WP.AlternativeFunctions -- writes plain files outside WordPress.
// phpcs:disable WordPress.DB.RestrictedClasses, WordPress.DB.RestrictedFunctions -- connects to MySQL without WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/vendor/roots/wordpress-no-content/' );
}
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

require __DIR__ . '/wpdb-stubs.php';
require ABSPATH . WPINC . '/version.php';
require ABSPATH . WPINC . '/class-wpdb.php';

/**
 * A wpdb that escapes through a real connection and records queries instead of running them.
 */
final class Corpus_Wpdb extends wpdb {

	/**
	 * Captured SQL, in the order wpdb built it.
	 *
	 * @var string[]
	 */
	public $captured = array();

	public function __construct( mysqli $connection ) {
		$this->dbh     = $connection;
		$this->ready   = true;
		$this->charset = 'utf8mb4';
		$this->prefix  = 'wp_';
		$this->options = 'wp_options';
		$this->posts   = 'wp_posts';
	}

	// Charset and length checks read the table definition; the corpus tables are not there.
	protected function process_fields( $table, $data, $format ) {
		return $this->process_field_formats( $data, $format );
	}

	public function query( $query ) {
		$this->captured[] = $this->remove_placeholder_escape( $query );
		return 1;
	}
}

$host = getenv( 'WP_CLI_TEST_DBHOST' ) ? getenv( 'WP_CLI_TEST_DBHOST' ) : 'localhost';
$port = null;
if ( false !== strpos( $host, ':' ) ) {
	list( $host, $port ) = explode( ':', $host, 2 );
	$port                = (int) $port;
}
// PHP 8.1 and newer throw on a failed connection by default; the result is checked below instead.
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect(
	$host,
	getenv( 'WP_CLI_TEST_DBUSER' ) ? getenv( 'WP_CLI_TEST_DBUSER' ) : 'wp_cli_test',
	getenv( 'WP_CLI_TEST_DBPASS' ) ? getenv( 'WP_CLI_TEST_DBPASS' ) : 'password1',
	'',
	$port
);
if ( false === $connection ) {
	fwrite( STDERR, 'Cannot connect to MySQL: ' . mysqli_connect_error() . "\nSet WP_CLI_TEST_DBHOST, WP_CLI_TEST_DBUSER and WP_CLI_TEST_DBPASS as described in docs/testing.md.\n" );
	exit( 1 );
}
mysqli_set_charset( $connection, 'utf8mb4' );

$corpus_wpdb = new Corpus_Wpdb( $connection );

$serialized = serialize(
	array(
		'title' => "It's \"quoted\"",
		'city'  => 'Zürich',
		'emoji' => "\u{1F600}",
		'path'  => 'C:\\temp',
	)
);

$statements = array();

$corpus_wpdb->insert(
	'wp_posts',
	array(
		'post_title'   => "Rock 'n' roll; WHERE 1=1 LIMIT 5",
		'post_status'  => 'draft',
		'post_author'  => 3,
		'post_parent'  => null,
		'menu_order'   => -2,
		'post_content' => "Line one\nLine two\r\n\tTabbed \\ backslash",
	),
	array( '%s', '%s', '%d', '%d', '%d', '%s' )
);
$statements['wpdb-insert'] = array_pop( $corpus_wpdb->captured );

$corpus_wpdb->insert(
	'wp_postmeta',
	array(
		'post_id'    => 12,
		'meta_key'   => '_price',
		'meta_value' => 19.95,
	),
	array( '%d', '%s', '%f' )
);
$statements['wpdb-insert-float'] = array_pop( $corpus_wpdb->captured );

$corpus_wpdb->update(
	'wp_posts',
	array(
		'post_title'  => 'Grüße aus München',
		'post_status' => 'publish',
	),
	array(
		'ID'          => 42,
		'post_parent' => null,
	),
	array( '%s', '%s' ),
	array( '%d', '%d' )
);
$statements['wpdb-update'] = array_pop( $corpus_wpdb->captured );

$corpus_wpdb->delete( 'wp_postmeta', array( 'meta_id' => 7 ), array( '%d' ) );
$statements['wpdb-delete'] = array_pop( $corpus_wpdb->captured );

$corpus_wpdb->delete(
	'wp_postmeta',
	array(
		'post_id'  => 12,
		'meta_key' => "_it's",
	),
	array( '%d', '%s' )
);
$statements['wpdb-delete-two-conditions'] = array_pop( $corpus_wpdb->captured );

$corpus_wpdb->replace(
	'wp_options',
	array(
		'option_name'  => 'blogname',
		'option_value' => 'Example',
	)
);
$statements['wpdb-replace'] = array_pop( $corpus_wpdb->captured );

// SQL template copied from wp-includes/option.php add_option(), WordPress 7.1.5.
$corpus_wpdb->query( $corpus_wpdb->prepare( "INSERT INTO `$corpus_wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", 'example_settings', $serialized, 'on' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$statements['add-option-upsert'] = array_pop( $corpus_wpdb->captured );

// wp-includes/option.php, update_option(), which calls wpdb::update() on the options table by option_name.
$corpus_wpdb->update(
	$corpus_wpdb->options,
	array(
		'option_value' => $serialized,
		'autoload'     => 'off',
	),
	array( 'option_name' => 'example_settings' )
);
$statements['update-option'] = array_pop( $corpus_wpdb->captured );

// SQL template copied from search-replace-command sql_handle_col(), WP-CLI 2.11.0: one prepared UPDATE with REPLACE() per column.
$corpus_wpdb->query( $corpus_wpdb->prepare( 'UPDATE `wp_posts` SET `post_content` = REPLACE(`post_content`, %s, %s);', 'http://example.com', 'https://example.com' ) );
$statements['search-replace-2-sql-mode'] = array_pop( $corpus_wpdb->captured );

// SQL template copied from search-replace-command sql_handle_col(), WP-CLI 3.0.1, when the JSON-escaped search string differs from the plain one.
$corpus_wpdb->query( $corpus_wpdb->prepare( 'UPDATE `wp_posts` SET `post_content` = REPLACE(REPLACE(`post_content`, %s, %s), %s, %s);', 'http://example.com', 'https://example.com', 'http:\\/\\/example.com', 'https:\\/\\/example.com' ) );
$statements['search-replace-3-sql-mode'] = array_pop( $corpus_wpdb->captured );

// search-replace PHP mode, WP-CLI 2.x and 3.0.1: one wpdb::update() per row and column.
$corpus_wpdb->update( 'wp_options', array( 'option_value' => str_replace( 'Zürich', 'Genève', $serialized ) ), array( 'option_id' => '150' ) );
$statements['search-replace-php-mode'] = array_pop( $corpus_wpdb->captured );

foreach ( $statements as $name => $sql ) {
	file_put_contents( __DIR__ . "/statements/$name.sql", $sql );
	fwrite( STDOUT, "$name.sql\n" );
}

fwrite( STDOUT, 'WordPress ' . $wp_version . "\n" );
