Feature: FOUND_ROWS() of a SELECT that starts with WITH is kept for the command

  Background:
    Given a WP install
    And a found.php file:
      """
      <?php
      global $wpdb;
      foreach ( array( 'a', 'b', 'c' ) as $name ) {
        add_option( 'undo_test_cte_' . $name, 'x', '', false );
      }
      $wpdb->get_results( "WITH listed AS (SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE 'undo\_test\_cte\_%') SELECT SQL_CALC_FOUND_ROWS option_id FROM listed ORDER BY option_id LIMIT 1" );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'y' WHERE option_name = 'undo_test_cte_a'" );
      echo $wpdb->get_var( 'SELECT FOUND_ROWS()' ), "\n";
      """

  # MySQL resets FOUND_ROWS() after an UPDATE by itself, without the package.
  @require-mariadb
  Scenario: FOUND_ROWS() after a SELECT with a common table expression and a recorded UPDATE
    When I run `env WP_CLI_UNDO=0 wp eval-file found.php`
    Then STDOUT should be:
      """
      3
      """
    When I run `wp option delete undo_test_cte_a undo_test_cte_b undo_test_cte_c`
    And I try `wp undo enable`
    And I run `wp eval-file found.php`
    Then STDOUT should be:
      """
      3
      """
