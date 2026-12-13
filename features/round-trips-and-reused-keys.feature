Feature: Round trips of more commands, and deleted rows whose keys a later write took again

  # The checksums.php of round-trips.feature: one checksum per table, journal
  # tables and transient rows left out.
  Background:
    Given a WP install
    And a checksums.php file:
      """
      <?php
      global $wpdb;
      $journal_tables = array( $wpdb->prefix . 'undo_entries', $wpdb->prefix . 'undo_rows' );
      foreach ( $wpdb->get_col( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" ) as $table ) {
        if ( in_array( $table, $journal_tables, true ) ) {
          continue;
        }
        $keys = array();
        foreach ( $wpdb->get_results( "SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'", ARRAY_A ) as $key ) {
          $keys[ (int) $key['Seq_in_index'] ] = '`' . $key['Column_name'] . '`';
        }
        ksort( $keys );
        $order = array() === $keys ? '' : ' ORDER BY ' . implode( ', ', $keys );
        $hash  = hash_init( 'sha1' );
        $count = 0;
        foreach ( $wpdb->get_results( "SELECT * FROM `$table`$order", ARRAY_A ) as $row ) {
          if ( $table === $wpdb->options && ( 0 === strpos( $row['option_name'], '_transient_' ) || 0 === strpos( $row['option_name'], '_site_transient_' ) ) ) {
            continue;
          }
          hash_update( $hash, serialize( $row ) );
          ++$count;
        }
        echo $table, ' ', $count, ' ', hash_final( $hash ), "\n";
      }
      """
    And I try `wp undo enable`


  Scenario Outline: wp <command> is undone and every table checksum is as before the command
    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp <command>`
    And I run `wp db query "SELECT status FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should not contain:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp undo last --yes`
    Then STDOUT should contain:
      """
      Success: Restored
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    Examples:
      | command                                                   |
      | option add undo_new_option 'a value'                      |
      | option delete blogdescription                             |
      | option update undo_serialised '{"a":[1,2]}' --format=json |
      | user meta update 1 undo_key 'a value'                     |
      | post update 1 --post_status=draft                         |
      | comment update 1 --comment_content=Changed                |
      | comment delete 1 --force                                  |
      | term create post_tag 'Undo tag' --description=Example     |
      | post term remove 1 category uncategorized                 |
      | search-replace uncategorized unsorted                     |

  # WordPress reads a single-valued meta field from the row with the lowest
  # meta_id. Re-inserting the deleted row puts the old value in front of the
  # one an editor set after the command.
  Scenario: A post meta field deleted by the command and set again later is not hidden behind the old value
    When I run `env WP_CLI_UNDO=0 wp post meta add 1 undo_colour red`
    And I run `wp post meta delete 1 undo_colour`
    And I run `env WP_CLI_UNDO=0 wp post meta add 1 undo_colour blue`
    And I try `wp undo last --yes`
    And I run `wp post meta get 1 undo_colour`
    Then STDOUT should be:
      """
      blue
      """

  Scenario: An option deleted by the command and added again later is not overwritten
    When I run `wp option delete blogdescription`
    And I run `env WP_CLI_UNDO=0 wp option add blogdescription 'Added later'`
    And I try `wp undo last --yes`
    Then the return code should not be 0

    When I run `wp option get blogdescription`
    Then STDOUT should be:
      """
      Added later
      """

  # The new account is added with SQL so that no option row changes; that
  # would block the undo with a conflict before the users table is reached.
  Scenario: A user deleted by the command whose login was registered again later does not come back as a second account with that login
    When I run `env WP_CLI_UNDO=0 wp user create bob bob@example.com --user_pass=old-password`
    And I run `wp user delete bob --yes`
    And I run `wp db query "INSERT INTO wp_users (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES ('bob', 'new-hash', 'bob', 'bob@example.org', UTC_TIMESTAMP(), 'bob')"`
    And I try `wp undo last --yes`
    And I run `wp db query "SELECT COUNT(*) FROM wp_users WHERE user_login = 'bob'" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp user get bob --field=user_email`
    Then STDOUT should be:
      """
      bob@example.org
      """
