Feature: Before-images of real commands on WP-CLI 3 and MariaDB

  Background:
    Given a WP install
    And a decode.php file:
      """
      <?php
      global $wpdb;
      $entry_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}undo_entries" );
      foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT table_name, pk_json, operation, before_data, after_hash FROM {$wpdb->prefix}undo_rows WHERE entry_id = %d ORDER BY seq", $entry_id ), ARRAY_A ) as $row ) {
        echo $row['table_name'], ' ', $row['pk_json'], ' ', $row['operation'], ' ', null === $row['after_hash'] ? 'no-hash' : 'hash', "\n";
      }
      """

  Scenario: A second process that writes cron during a recorded command makes it partial
    Given a schedule.php file:
      """
      <?php
      wp_schedule_single_event( time() + 3600, 'undo_test_first_hook' );
      // Another WP-CLI process, as a cron run or a second terminal would be.
      passthru( 'wp cron event schedule undo_test_other_hook now hourly', $exit_code );
      if ( 0 !== $exit_code ) {
        WP_CLI::error( 'The second process failed.' );
      }
      """

    When I try `wp undo enable`
    And I run `wp eval-file schedule.php`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none') FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      eval-file schedule.php	partial	["cron_changed_during_command"]
      cron event schedule undo_test_other_hook now hourly	ready	none
      """

  Scenario: wp cron event run of a single event is recorded with the cron row
    When I run `wp cron event schedule undo_test_single_hook now`
    And I try `wp undo enable`
    And I run `wp cron event run undo_test_single_hook`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      cron event run undo_test_single_hook	ready	none	1
      """
    When I run `wp eval-file decode.php`
    Then STDOUT should match /^wp_options \{"option_id":"\d+"\} U hash$/

  Scenario: --debug=undo prints no value of a row the command changes
    When I run `wp option add undo_test_api_key SECRETBEFORE`
    And I try `wp undo enable`
    And I try `wp option update undo_test_api_key SECRETAFTER --debug=undo`
    Then STDERR should contain:
      """
      Debug: update on wp_options: 1 row read, 1 recorded
      """
    And STDERR should not contain:
      """
      SECRET
      """

  Scenario: A recorded command that fails halfway exits as without recording
    Given a fail.php file:
      """
      <?php
      update_option( 'blogname', 'Changed' );
      WP_CLI::error( 'Stopped halfway.' );
      """
    When I try `wp undo enable`
    And I try `wp eval-file fail.php`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Stopped halfway.
      """
    When I run `wp db query "SELECT status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      ready	none	1
      """

  Scenario: A command that locks the options table runs as without recording and leaves a closed entry
    Given a lock.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "LOCK TABLES {$wpdb->options} WRITE" );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Locked' WHERE option_name = 'blogname'" );
      $wpdb->query( 'UNLOCK TABLES' );
      echo $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" ), "\n";
      """

    When I try `wp undo enable`
    And I try `env WP_CLI_UNDO=0 wp eval-file lock.php`
    Then the return code should be 0
    And STDOUT should be:
      """
      Locked
      """
    And STDERR should be empty

    When I run `wp option update blogname Before`
    And I try `wp eval-file lock.php`
    Then the return code should be 0
    And STDOUT should be:
      """
      Locked
      """
    When I run `wp db query "SELECT command, status FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      option update blogname Before	ready
      eval-file lock.php	partial
      """
