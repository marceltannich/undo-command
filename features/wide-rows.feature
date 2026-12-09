Feature: Before-images of wide rows, debug output of row values and exit codes

  # One UPDATE without a transaction changes a small column of 90 rows that
  # each hold 1 MB of random bytes. Without the package, the command reads
  # nothing and needs little memory. The before-image read must not take
  # the process past PHP's memory limit: the guard stops recording instead,
  # and the command exits as with WP_CLI_UNDO=0.
  Scenario: A single update of wide rows stops recording at the memory guard and exits as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_wide (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longblob NULL, PRIMARY KEY (id))" );
      for ( $id = 1; $id <= 90; ++$id ) {
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}undo_wide (id, v) VALUES (%d, UNHEX(%s))", $id, bin2hex( random_bytes( 1048576 ) ) ) );
      }
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '96M' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_wide SET flag = flag + 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I try `wp eval-file touch.php`
    Then the return code should be 0
    And STDOUT should be:
      """
      Done.
      """
    And STDERR should be:
      """
      Warning: PHP's memory limit is close. Recording stopped; the entry is marked partial.
      """

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["size_limit"]
      """

  Scenario: --debug=undo never prints the before-image of an option that wp option update replaces
    Given a WP install

    When I run `env WP_CLI_UNDO=0 wp option add undo_example_key old-value-sk-live-7777`
    And I try `wp undo enable`
    And I try `wp option update undo_example_key changed --debug=undo`
    Then the return code should be 0
    And STDERR should contain:
      """
      update on wp_options: 1 row read, 1 recorded
      """
    And STDERR should not contain:
      """
      old-value-sk-live-7777
      """
    And STDERR should not contain:
      """
      undo_example_key
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """
