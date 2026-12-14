Feature: A working session on a site, as a person runs wp undo by hand

  # The checksums.php of round-trips.feature: one checksum per table, journal
  # tables and transient rows left out. Every scenario that says a command is
  # undone compares these checksums, or the values the command changed.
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

  Scenario: The site title changed by mistake is put back with wp undo last, and a second wp undo last is refused
    When I run `wp undo enable`
    Then STDOUT should contain:
      """
      Success:
      """

    When I run `wp option update blogname 'Example Shop'`
    And I run `wp undo list --fields=id,command,rows,status --format=csv`
    Then STDOUT should be:
      """
      id,command,rows,status
      1,"option update blogname 'Example Shop'",1,ready
      """

    When I run `wp undo last --yes`
    Then STDOUT should be:
      """
      Entry 1: option update blogname 'Example Shop'
      1 row to restore in 1 table, no conflicts:
        wp_options: 1 to update back
      Success: Restored 1 row of entry 1.
      """
    And STDERR should be empty

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      WP CLI Site
      """

    When I run `wp undo list --fields=id,status --format=csv`
    Then STDOUT should be:
      """
      id,status
      1,undone
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: The most recent entry, 1, was already undone. Nothing was changed.
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      WP CLI Site
      """

  Scenario: A search-replace over all tables is undone by id, then the post created before it
    When I run `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_START}

    When I run `wp post create --post_title='Hello from the shop' --post_content='Hello, visitor.' --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}

    When I run `wp undo list --format=ids`
    Then save STDOUT as {CREATE_ENTRY}

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp search-replace Hello Goodbye --all-tables`
    Then STDOUT should contain:
      """
      Success: Made
      """

    When I run `wp undo list --limit=1 --format=ids`
    Then save STDOUT as {REPLACE_ENTRY}

    When I run `wp post list --post_type=post --orderby=ID --order=ASC --field=post_title`
    Then STDOUT should be:
      """
      Goodbye world!
      Goodbye from the shop
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should not contain:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp undo show {REPLACE_ENTRY} --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":{REPLACE_ENTRY},"command":"search-replace Hello Goodbye --all-tables","status":"ready","operations":"final","partial_reasons":"none"}
      """
    And STDOUT should contain:
      """
      {"table":"wp_posts","updated":
      """

    When I run `wp undo show {REPLACE_ENTRY}`
    Then STDOUT should contain:
      """
      wp_posts
      """

    When I run `wp undo revert {REPLACE_ENTRY} --yes`
    Then STDOUT should contain:
      """
      Success: Restored
      """
    And STDERR should be empty

    When I run `wp post list --post_type=post --orderby=ID --order=ASC --field=post_title`
    Then STDOUT should be:
      """
      Hello world!
      Hello from the shop
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp undo revert {CREATE_ENTRY} --yes`
    Then STDOUT should contain:
      """
      Success: Restored
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_START}
      """

    When I run `wp undo list --fields=id,status --format=csv`
    Then STDOUT should be:
      """
      id,status
      {REPLACE_ENTRY},undone
      {CREATE_ENTRY},undone
      """

  Scenario: wp undo list and show describe several everyday commands, newest first
    When I run `wp undo enable`
    And I run `wp option update blogdescription 'Just another example'`
    And I run `wp post create --post_title=Example --post_status=draft --porcelain`
    Then save STDOUT as {POST_ID}

    When I run `wp term create category Example --porcelain`
    And I run `wp post meta add {POST_ID} undo_colour red`
    And I run `wp undo list --fields=id,command,status --format=csv`
    Then STDOUT should be:
      """
      id,command,status
      4,"post meta add {POST_ID} undo_colour red",ready
      3,"term create category Example --porcelain",ready
      2,"post create --post_title=Example --post_status=draft --porcelain",ready
      1,"option update blogdescription 'Just another example'",ready
      """

    When I run `wp undo list --format=count`
    Then STDOUT should be:
      """
      4
      """

    When I run `wp undo list --limit=2 --format=ids`
    Then STDOUT should be:
      """
      4 3
      """

    When I run `wp undo show 1 --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":1,"rows":1,"excluded":0,"tables":[{"table":"wp_options","updated":1,"deleted":0,"inserted":0}]}
      """

    When I run `wp undo show 4 --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":4,"rows":1,"tables":[{"table":"wp_postmeta","updated":0,"deleted":0,"inserted":1}]}
      """

    When I run `wp undo show 2 --format=json`
    Then STDOUT should contain:
      """
      {"table":"wp_posts","updated":0,"deleted":0,"inserted":1}
      """

    When I run `wp undo show 3`
    Then STDOUT should contain:
      """
      wp_terms
      """
    And STDOUT should contain:
      """
      wp_term_taxonomy
      """

    When I run `wp undo show last --format=yaml`
    Then STDOUT should contain:
      """
      command: post meta add {POST_ID} undo_colour red
      """

  Scenario: An entry another write made partial is refused by id with exit code 3 and changes nothing
    When I run `wp undo enable`
    And I run `wp option update blogname 'Example Shop'`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_options SET option_value = \"Limited\" WHERE option_name = \"blogdescription\" LIMIT 1" );'`
    And I run `wp undo show 2 --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":2,"status":"partial","partial_reasons":"limit"}
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I try `wp undo revert 2 --yes`
    Then the return code should be 3
    And STDERR should contain:
      """
      Nothing was changed.
      """
    And STDOUT should not contain:
      """
      Success
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp option get blogdescription`
    Then STDOUT should be:
      """
      Limited
      """

    When I run `wp undo revert 1 --yes`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      WP CLI Site
      """

  Scenario: A post an editor changed after the command stops the revert with exit code 2 and changes nothing
    When I run `wp undo enable`
    And I run `wp post update 1 --post_title='Bulk title'`
    And I run `env WP_CLI_UNDO=0 wp post update 1 --post_title='Edited by hand'`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I try `wp undo revert 1 --yes`
    Then the return code should be 2
    And STDERR should contain:
      """
      Warning: Conflict: wp_posts {"ID":"1"}
      """
    And STDERR should contain:
      """
      Error: Entry 1 was not restored:
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp post get 1 --field=post_title`
    Then STDOUT should be:
      """
      Edited by hand
      """

    When I run `wp undo list --fields=id,status --format=csv`
    Then STDOUT should be:
      """
      id,status
      1,ready
      """

  # Commands a person runs every day that no round trip in round-trips.feature
  # or round-trips-and-reused-keys.feature covers. <setup> runs before the
  # checksums are taken and is not recorded.
  Scenario Outline: wp <command> is undone and every table checksum is as before the command
    When I run `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp <setup>`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp <command>`
    And I run `wp undo show last --format=json`
    Then STDOUT should be JSON containing:
      """
      {"status":"ready","partial_reasons":"none"}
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
    And STDERR should be empty

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    Examples:
      | setup                                         | command                                                                        |
      | option get blogname                           | post create --post_title=Example --post_status=publish                         |
      | option get blogname                           | post delete 1                                                                  |
      | option get blogname                           | user create bob bob@example.com --role=editor                                  |
      | user create bob bob@example.com --role=editor | user update bob --user_email=bob@example.org --first_name=Bob                  |
      | user create bob bob@example.com --role=editor | user delete bob --yes                                                          |
      | user create bob bob@example.com --role=editor | user delete bob --reassign=1 --yes                                             |
      | option get blogname                           | user meta delete 1 nickname                                                    |
      | option get blogname                           | comment create --comment_post_ID=1 --comment_content=Nice --comment_author=Ann |
      | option get blogname                           | comment trash 1                                                                |
      | option get blogname                           | comment spam 1                                                                 |
      | term create category Example                  | term delete category example --by=slug                                         |
      | term create post_tag Example                  | post term add 1 post_tag Example                                               |
      | post meta add 1 undo_colour red               | post meta delete 1 undo_colour                                                 |
      | option get blogname                           | option patch insert sidebars_widgets undo_example '[]'                         |

  # The plugin command is not among the WP-CLI packages this suite installs,
  # so the scenario calls the functions wp plugin activate and deactivate use.
  Scenario Outline: <function>() of Hello Dolly in wp eval is undone and every table checksum is as before the command
    When I run `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval '<setup>'`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp eval '<function>( "hello.php" );'`
    And I run `wp eval 'echo implode( ",", (array) get_option( "active_plugins" ) );'`
    Then STDOUT should be:
      """
      <active>
      """

    When I run `wp undo show last --format=json`
    Then STDOUT should be JSON containing:
      """
      {"status":"ready","partial_reasons":"none"}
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
      | setup                            | function           | active    |
      | echo 1;                          | activate_plugin    | hello.php |
      | activate_plugin( "hello.php" );  | deactivate_plugins |           |
