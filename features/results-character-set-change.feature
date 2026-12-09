Feature: A command that changes the results character set keeps every touched row

  Background:
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_test_keys (k varchar(20) NOT NULL, v varchar(20) NOT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=latin1" );
      // Two different keys: one character stored as 0xE9, two characters stored as 0xC3 0xA9.
      $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_test_keys (k, v) VALUES (CONVERT(X'E9' USING latin1), 'a'), (CONVERT(X'C3A9' USING latin1), 'b')" );
      """
    And a change.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_test_keys SET v = 'a2' WHERE v = 'a'" );
      $wpdb->get_var( 'SELECT 1' );
      $wpdb->set_charset( $wpdb->dbh, 'latin1' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_test_keys SET v = 'b2' WHERE v = 'b'" );
      $wpdb->get_var( 'SELECT 1' );
      $wpdb->set_charset( $wpdb->dbh, 'utf8mb4' );
      """

  Scenario: Two rows whose keys look alike in utf8mb4 and latin1 are both recorded, or the entry is partial
    When I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I try `wp undo enable`
    And I run `wp eval-file change.php`
    And I run `wp db query "SELECT IF(e.status = 'ready', COUNT(r.id), 'partial') FROM wp_undo_entries e LEFT JOIN wp_undo_rows r ON r.entry_id = e.id GROUP BY e.id" --skip-column-names`
    Then STDOUT should not contain:
      """
      1
      """
