Feature: Recording leaves the command the memory it has without the package, also with SAVEQUERIES

  # With SAVEQUERIES on, wpdb keeps the text of every query it sends until
  # the process ends, the package's own queries included. A journal write
  # of a wide row is a statement of about twice the row's compressed size.
  # The command below updates 40 rows of 1 MB that do not compress, one by
  # one, and then needs 60 MB for its own work. Without the package it ends
  # well below its memory limit of 160 MB.
  Background:
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_saved (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longblob NULL, PRIMARY KEY (id)) ENGINE=InnoDB" );
      for ( $id = 1; $id <= 40; ++$id ) {
        $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_saved (id, v) VALUES ({$id}, UNHEX('" . bin2hex( random_bytes( 1000000 ) ) . "'))" );
      }
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '160M' );
      for ( $id = 1; $id <= 40; ++$id ) {
        $wpdb->query( "UPDATE {$wpdb->prefix}undo_saved SET flag = flag + 1 WHERE id = {$id}" );
      }
      $work = str_repeat( 'w', 60 * 1024 * 1024 );
      echo 'Done ', strlen( $work ) > 0 ? 'with the work.' : '';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_saved WHERE LENGTH(v) = 1000000" --skip-column-names`
    Then STDOUT should be:
      """
      40
      """

  Scenario: Without SAVEQUERIES the command finishes its work as without the package
    When I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done with the work. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done with the work. 0
      """

  Scenario: With SAVEQUERIES the command finishes its work as without the package
    When I run `wp config set SAVEQUERIES true --raw`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done with the work. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done with the work. 0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should not contain:
      """
      recording
      """
