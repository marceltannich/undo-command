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
      | a committed transaction      | $wpdb->query( 'START TRANSACTION' ); $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'In' WHERE option_name = 'blogname'" ); $wpdb->query( 'COMMIT' );                            | ["transaction","unsupported_statement"]     |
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
      partial	["unsupported_statement"]	1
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
      update on wp_options: partial (unsupported_statement), not recorded by this version.
      """
    And STDERR should not contain:
      """
      sk-live-secret-4242
      """
    And STDERR should not contain:
      """
      blogname
      """
