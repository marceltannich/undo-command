Feature: Statements this version does not record make the entry partial

  Scenario Outline: <statement> makes the entry partial with <reasons>
    Given a WP install
    And a statement.php file:
      """
      <?php
      global $wpdb;
      <code>
      """

    When I try `wp undo enable`
    And I run `wp eval-file statement.php`
    And I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	<reasons>
      """

    Examples:
      | statement                    | code                                                                                                                                                                                          | reasons                                     |
      | a schema change              | $wpdb->query( 'CREATE TABLE undo_scratch (id int PRIMARY KEY)' ); $wpdb->query( 'DROP TABLE undo_scratch' );                                                                                | ["schema"]                                  |
      | a committed transaction      | $wpdb->query( 'START TRANSACTION' ); $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'In' WHERE option_name = 'blogname'" ); $wpdb->query( 'COMMIT' );                            | ["transaction"]                             |
      | an UPDATE with LIMIT         | $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Limited' WHERE option_name = 'blogname' LIMIT 1" );                                                                               | ["limit"]                                   |
      | a SET statement              | $wpdb->query( 'SET NAMES utf8mb4' );                                                                                                                                                          | ["unsupported_statement"]                   |
      | an insert of this version    | $wpdb->insert( $wpdb->options, array( 'option_name' => 'undo_test', 'option_value' => 'x', 'autoload' => 'off' ) );                                                                          | ["unsupported_statement"]                   |
      | a session SQL mode it refuses | $wpdb->query( "SET SESSION sql_mode = 'ANSI_QUOTES'" ); set_transient( 'undo_test', 'x' );                                                                                                  | ["unsupported_statement","sql_mode"]        |

  Scenario: A transient write next to a recorded write is counted as excluded
    Given a WP install
    And a statement.php file:
      """
      <?php
      set_transient( 'undo_test', 'x' );
      update_option( 'blogname', 'Recorded' );
      """

    When I try `wp undo enable`
    And I run `wp eval-file statement.php`
    And I run `wp db query "SELECT status, partial_reasons, excluded_count FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      ready	NULL	1
      """

  # With a mysql client on PATH, as in this suite, db query sends its SQL
  # past $wpdb. The case without a client is covered by an integration test
  # that fires the same hook.
  Scenario: wp db query run inside a recorded command marks the entry partial with bypass_command and prints nothing more
    Given a WP install
    And a bypass.php file:
      """
      <?php
      WP_CLI::runcommand( 'db query "SELECT 1" --skip-column-names', array( 'launch' => false ) );
      """

    When I try `wp undo enable`
    And I run `env SHELL_PIPE=0 wp eval-file bypass.php`
    Then STDOUT should contain:
      """
      Recorded as undo entry 1 (partial: bypass_command).
      """
    And STDERR should be empty

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["bypass_command"]
      """

  Scenario: --debug=undo names the decisions but never a value of the statement
    Given a WP install
    And a secret.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'sk-live-secret-4242' WHERE option_name = 'blogname'" );
      """

    When I try `wp undo enable`
    And I try `wp eval-file secret.php --debug=undo`
    Then the return code should be 0
    And STDERR should contain:
      """
      update on wp_options: 1 row read, 1 recorded, 0 excluded, 0 recorded before.
      """
    And STDERR should not contain:
      """
      sk-live-secret-4242
      """
    And STDERR should not contain:
      """
      blogname
      """

  # Observed in one run. Inserts are not recorded yet: the meta row and the
  # revision that post update adds keep those entries partial.
  Scenario: wp post update is partial through its revision insert and wp post delete --force is ready
    Given a WP install

    When I run `wp post create --post_title=Example --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}

    When I try `wp undo enable`
    And I run `wp post meta add {POST_ID} undo_example_key example-value`
    And I run `wp post update {POST_ID} --post_title=Changed`
    And I run `wp post delete {POST_ID} --force`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count > 0 FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      post meta add {POST_ID} undo_example_key ***	partial	["unsupported_statement"]	0
      post update {POST_ID} --post_title=Changed	partial	["unsupported_statement"]	1
      post delete {POST_ID} --force	ready	none	1
      """

  # PHP's memory_limit is lowered to 96 MB inside the script, as `php -d
  # memory_limit=96M` would. Inside the open transaction no row is read, so
  # nothing grows in memory and the entry is partial with `transaction`. The
  # exit code is compared with a run without recording.
  Scenario: Updates of wide rows inside a transaction read no rows and the command finishes as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_big (id int NOT NULL, v longblob NULL, PRIMARY KEY (id))" );
      for ( $id = 1; $id <= 90; ++$id ) {
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}undo_big (id, v) VALUES (%d, UNHEX(%s))", $id, bin2hex( random_bytes( 1048576 ) ) ) );
      }
      """
    And a grow.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '96M' );
      $wpdb->query( 'START TRANSACTION' );
      for ( $id = 1; $id <= 90; ++$id ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}undo_big SET v = NULL WHERE id = %d", $id ) );
      }
      $wpdb->query( 'COMMIT' );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file grow.php >/dev/null 2>&1; echo $?'`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp db query "DROP TABLE wp_undo_big"`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I try `wp eval-file grow.php`
    Then the return code should be 0
    And STDOUT should be:
      """
      Done.
      """
    And STDERR should be empty

    When I run `wp db query "SELECT status, partial_reasons, row_count FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction"]	0
      """
