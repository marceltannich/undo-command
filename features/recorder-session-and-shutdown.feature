Feature: The recorder after session changes, without a terminal or a mysql client, and in shutdown functions

  # WordPress 7.2 and newer leave NO_BACKSLASH_ESCAPES out of wpdb::set_sql_mode().
  @less-than-wp-7.2
  Scenario: A session switched to NO_BACKSLASH_ESCAPES through wpdb after the first write still makes the entry partial
    Given a WP install
    And a disguised-write.php file:
      """
      <?php
      global $wpdb;
      // The first write is excluded and runs the session check in the default mode.
      set_transient( 'undo_test_first', 'x' );
      // A public wpdb method that sends SET SESSION sql_mode past the query filter.
      $wpdb->set_sql_mode( array( 'NO_BACKSLASH_ESCAPES' ) );
      // Under NO_BACKSLASH_ESCAPES this updates blogname; read with backslash escapes it is a transient write.
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Changed\\' WHERE option_name = \"blogname\" -- ' WHERE option_name = '_transient_undo_test_first'" );
      """

    When I try `wp undo enable`
    And I run `wp eval-file disguised-write.php`
    And I run `wp option get blogname`
    Then STDOUT should contain:
      """
      Changed
      """

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should contain:
      """
      sql_mode
      """

  # A raw SET switches the mode on every WordPress version.
  Scenario: A session switched to NO_BACKSLASH_ESCAPES with a SET after the first write makes the entry partial
    Given a WP install
    And a disguised-write.php file:
      """
      <?php
      global $wpdb;
      // The first write is excluded and runs the session check in the default mode.
      set_transient( 'undo_example_first', 'x' );
      $wpdb->query( "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')" );
      // Under NO_BACKSLASH_ESCAPES this updates blogname; read with backslash escapes it is a transient write.
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Changed\\' WHERE option_name = \"blogname\" -- ' WHERE option_name = '_transient_undo_example_first'" );
      """

    When I try `wp undo enable`
    And I run `wp eval-file disguised-write.php`
    And I run `wp option get blogname`
    Then STDOUT should contain:
      """
      Changed
      """

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should contain:
      """
      sql_mode
      """

  Scenario: The Recorded line stays out of captured output when PHP has no posix_isatty()
    Given a WP install

    When I try `wp undo enable`
    And I run `{INVOKE_WP_CLI_WITH_PHP_ARGS--d disable_functions=posix_isatty} post create --post_title=Example --porcelain`
    Then STDOUT should match /^\d+\n?$/

  Scenario: wp db clean does not claim that an entry it dropped is marked partial
    Given a WP install

    When I try `wp undo enable`
    And I run `sh -c 'WP_CLI_UNDO=0 wp db clean --yes >/dev/null 2>&1; echo $?'`
    Then save STDOUT as {EXIT_CODE_WITHOUT_RECORDING}

    When I run `wp core install --url=https://example.com --title=Example --admin_user=admin --admin_password=example --admin_email=admin@example.com --skip-email`
    And I try `wp undo enable`
    And I run `sh -c 'wp db clean --yes >/dev/null 2>&1; echo $?'`
    Then STDOUT should be:
      """
      {EXIT_CODE_WITHOUT_RECORDING}
      """

    When I run `wp core install --url=https://example.com --title=Example --admin_user=admin --admin_password=example --admin_email=admin@example.com --skip-email`
    And I try `wp undo enable`
    And I try `wp db clean --yes`
    Then STDERR should not contain:
      """
      The entry is marked partial.
      """

  Scenario: A nested wp db query without a mysql client is recorded through wpdb and marks the entry partial
    Given a WP install
    And a nested-query.php file:
      """
      <?php
      putenv( 'PATH=/nonexistent' );
      WP_CLI::runcommand( 'db query "UPDATE wp_options SET option_value = \'Nested\' WHERE option_name = \'blogname\'"', array( 'launch' => false, 'return' => true, 'exit_error' => false ) );
      """

    When I try `wp undo enable`
    And I try `wp eval-file nested-query.php`
    And I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should contain:
      """
      bypass_command
      """
    And STDOUT should not contain:
      """
      ready
      """

  Scenario: A write in a shutdown function that WordPress's shutdown action registers is not missed silently
    Given a WP install
    And a wp-content/mu-plugins/late-shutdown-write.php file:
      """
      <?php
      add_action(
        'shutdown',
        function () {
          if ( 'Late' !== getenv( 'UNDO_TEST_LATE_WRITE' ) ) {
            return;
          }
          register_shutdown_function(
            function () {
              global $wpdb;
              $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Late' WHERE option_name = 'blogname'" );
            }
          );
        }
      );
      """

    When I try `wp undo enable`
    And I run `env UNDO_TEST_LATE_WRITE=Late wp option get siteurl`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Late
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """
