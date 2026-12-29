Feature: List, show and revert entries

  Background:
    Given a WP install
    And I try `wp undo enable`

  Scenario: wp undo list shows entries newest first in UTC, in every format, and creates no entry
    When I run `wp option update blogname First`
    And I run `wp option update blogname Second`
    And I run `wp undo list --fields=id,command,rows,status --format=csv`
    Then STDOUT should be:
      """
      id,command,rows,status
      2,"option update blogname Second",1,ready
      1,"option update blogname First",1,ready
      """

    When I run `wp undo list --format=ids`
    Then STDOUT should be:
      """
      2 1
      """

    When I run `wp undo list --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp undo list --format=json`
    Then STDOUT should match /^\[\{"id":2,"time":"\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC","command":"option update blogname Second","rows":1,"status":"ready"\},\{"id":1,/

    When I run `wp undo list --format=yaml --fields=id,user`
    Then STDOUT should contain:
      """
      id: 2
      """

    When I run `wp undo list`
    Then STDOUT should be a table containing rows:
      | id | time | command | rows | status |
    And STDERR should be empty

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      2
      """

  Scenario: wp undo list shows the 50 newest entries unless --limit says otherwise, every entry as a count or ids, and cuts long command lines only in a table
    When I run `wp db query "INSERT INTO wp_undo_entries (blog_id, command, started_at, status) SELECT 1, CONCAT('option update undo_example ', tens.d * 10 + ones.d), UTC_TIMESTAMP(), 'ready' FROM (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) AS tens, (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) AS ones"`
    And I run `wp undo list --fields=id --format=csv`
    Then STDOUT should contain:
      """
      12
      11
      """
    And STDOUT should not contain:
      """
      10
      """

    When I run `wp undo list --format=count`
    Then STDOUT should be:
      """
      60
      """

    When I run `wp undo list --format=ids`
    Then STDOUT should contain:
      """
      12 11 10 9 8 7 6 5 4 3 2 1
      """

    When I run `wp undo list --limit=55 --format=count`
    Then STDOUT should be:
      """
      55
      """

    When I run `wp undo list --limit=3 --format=ids`
    Then STDOUT should be:
      """
      60 59 58
      """

    When I run `wp db query "INSERT INTO wp_undo_entries (blog_id, command, started_at, status) VALUES (1, 'option update undo_example_long abcdefghijabcdefghijabcdefghijabcdefghijabcdefghij', UTC_TIMESTAMP(), 'ready')"`
    And I run `wp undo list --limit=1 --fields=command`
    Then STDOUT should contain:
      """
      option update undo_example_long abcdefghijabcdefghijabcde...
      """
    And STDOUT should not contain:
      """
      option update undo_example_long abcdefghijabcdefghijabcdefghijabcdefghijabcdefghij
      """

    When I run `wp undo list --limit=1 --fields=command --format=csv`
    Then STDOUT should be:
      """
      command
      "option update undo_example_long abcdefghijabcdefghijabcdefghijabcdefghijabcdefghij"
      """

  Scenario Outline: wp undo list refuses a --limit that is not a whole number from 1 to 999999999 and lists nothing
    When I run `wp option update blogname First`
    And I try `wp undo list <option>`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: --limit must be a whole number from 1 to 999999999, not <shown>.
      """
    And STDOUT should be empty

    Examples:
      | option              | shown      |
      | --limit=0           | 0          |
      | '--limit=1;DROP'    | 1;DROP     |
      | --limit=1e3         | 1e3        |
      | --limit=-1          | -1         |
      | --limit=1000000000  | 1000000000 |

  Scenario: wp undo list refuses a --limit with a trailing newline
    Given a wp-cli.yml file:
      """
      undo list:
        limit: "1\n"
      """
    When I run `wp option update blogname First`
    And I try `wp undo list`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: --limit must be a whole number from 1 to 999999999, not 1?.
      """
    And STDOUT should be empty

  Scenario: wp undo show prints the rows per table, the status, the excluded writes and the reasons
    When I run `wp post update 1 --post_title=Changed`
    And I run `wp undo show last --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":1,"command":"post update 1 --post_title=Changed","status":"ready","operations":"final","partial_reasons":"none"}
      """
    And STDOUT should contain:
      """
      {"table":"wp_posts","updated":1,
      """

    When I run `wp undo show 1`
    Then STDOUT should contain:
      """
      operations
      """
    And STDOUT should contain:
      """
      wp_posts
      """

    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_options SET option_value = option_value WHERE option_name = \"blogname\" LIMIT 1" );'`
    And I run `wp undo show last --format=yaml`
    Then STDOUT should contain:
      """
      status: partial
      """
    And STDOUT should contain:
      """
      partial_reasons: limit
      """

    When I try `wp undo show 99`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Entry 99 does not exist.
      """

  Scenario: wp undo show labels the operations of an entry that is still recording as provisional
    When I run `wp db query "INSERT INTO wp_undo_entries (blog_id, command, started_at, status) VALUES (1, 'post delete 1', UTC_TIMESTAMP(), 'recording')"`
    And I run `wp undo show last --format=json`
    Then STDOUT should be JSON containing:
      """
      {"status":"recording","operations":"provisional, the entry is still recording"}
      """

  Scenario: wp undo show last and wp undo list on an empty journal
    When I try `wp undo show last`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: This site has no undo entries.
      """

    When I run `wp undo list --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario: A revert is not recorded, and an undone entry cannot be undone again
    When I run `wp option update blogname Changed`
    And I run `wp undo revert 1 --yes`
    Then STDOUT should be:
      """
      Entry 1: option update blogname Changed
      1 row to restore in 1 table, no conflicts:
        wp_options: 1 to update back
      Success: Restored 1 row of entry 1.
      """
    And STDERR should be empty

    When I run `wp db query "SELECT id, status, IFNULL(undone_by, 'none') FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      1	undone	none
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: The most recent entry, 1, was already undone. Nothing was changed.
      """

  Scenario: wp undo last names the next ready entry when the newest is already undone
    When I run `wp option update blogname First`
    And I run `wp option update blogname Second`
    And I run `wp undo revert 2 --yes`

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: The most recent entry, 2, was already undone. To undo entry 1, run: wp undo revert 1. Nothing was changed.
      """

  Scenario: --dry-run reports what would be restored and changes nothing, the journal included
    When I run `wp option update blogname Changed`
    And I run `wp db tables --all-tables --format=csv`
    Then save STDOUT as {TABLES}

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp undo last --dry-run`
    Then STDOUT should be:
      """
      Entry 1: option update blogname Changed
      1 row to restore in 1 table, no conflicts:
        wp_options: 1 to update back
      Success: Dry run: nothing was changed.
      """

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

  Scenario: Without --yes the undo asks, and a declined prompt changes nothing and exits with 1
    When I run `wp option update blogname Changed`
    And I try `echo n | wp undo last`
    Then the return code should be 1
    And STDOUT should contain:
      """
      Undo this command? [y/n]
      """
    And STDOUT should not contain:
      """
      Success
      """
    And STDERR should be:
      """
      Error: The undo was not confirmed. Nothing was changed.
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Changed
      """

    When I run `echo y | wp undo last`
    Then STDOUT should contain:
      """
      Success: Restored 1 row of entry 1.
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      WP CLI Site
      """

  Scenario: A row changed after the command stops the undo with exit code 2 and changes nothing
    When I run `wp option update blogname Changed`
    And I run `env WP_CLI_UNDO=0 wp option update blogname 'Edited later'`
    And I try `wp undo last --yes`
    Then the return code should be 2
    And STDERR should contain:
      """
      Warning: Conflict: wp_options {"option_id":"
      """
    And STDERR should contain:
      """
      Error: Entry 1 was not restored: 1 recorded row changed after the command. Nothing was changed.
      """

    When I try `wp undo last --dry-run`
    Then the return code should be 2

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Edited later
      """

  Scenario: A partial entry is refused with exit code 3, and wp undo last never skips to an older entry
    When I run `wp option update blogname Changed`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_options SET option_value = \"Limited\" WHERE option_name = \"blogdescription\" LIMIT 1" );'`
    And I try `wp undo last --yes`
    Then the return code should be 3
    And STDERR should be:
      """
      Error: The most recent entry, 2, is partial (limit): something the command did was not recorded, so it is never restored. Nothing was changed.
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Changed
      """

    When I try `wp undo revert 2 --yes`
    Then the return code should be 3

  Scenario: An entry still recording is refused with exit code 3
    When I run `wp db query "INSERT INTO wp_undo_entries (blog_id, command, started_at, status) VALUES (1, 'post delete 1', UTC_TIMESTAMP(), 'recording')"`
    And I try `wp undo revert 1 --yes`
    Then the return code should be 3
    And STDERR should contain:
      """
      Error: Entry 1 still has status recording
      """

  Scenario: An unknown entry and an id that is not a number are errors
    When I try `wp undo revert 42 --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Entry 42 does not exist. Nothing was changed.
      """

    When I try `wp undo revert abc --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: abc is not an entry id. Run wp undo list to see the ids.
      """

  Scenario: An older entry whose rows a later entry changed must wait until the later one is undone
    When I run `wp option update blogname First`
    And I run `wp option update blogname Second`
    And I try `wp undo revert 1 --yes`
    Then the return code should be 2
    And STDERR should be:
      """
      Error: Entry 1 was not restored: entry 2, which is not undone, changed some of the same rows later. Undo entry 2 first. Nothing was changed.
      """

    When I run `wp undo revert 2 --yes`
    And I run `wp undo revert 1 --yes`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      WP CLI Site
      """

  Scenario: A table that is not InnoDB refuses the undo with exit code 1
    When I run `wp db query "CREATE TABLE wp_undo_example (id int unsigned NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)) ENGINE=InnoDB"`
    And I run `wp db query "INSERT INTO wp_undo_example VALUES (1, 'a')"`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"b\" WHERE id = 1" );'`
    And I run `wp db query "ALTER TABLE wp_undo_example ENGINE=MyISAM"`
    And I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Table wp_undo_example cannot be restored: it uses the storage engine MyISAM; only InnoDB tables are restored, because only they can roll back. Nothing was changed.
      """

  Scenario: wp undo commands are not recorded even with recording on
    When I run `wp option update blogname Changed`
    And I run `wp undo list`
    And I run `wp undo show last`
    And I run `wp undo last --dry-run`
    And I run `wp undo last --yes`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

  Scenario: The commands refuse when a journal table is missing and name wp undo enable
    When I run `wp db query "DROP TABLE wp_undo_rows"`
    And I try `wp undo list`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: The journal table wp_undo_rows is missing. Run 'wp undo enable' to create it.
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: The journal table wp_undo_rows is missing. Run 'wp undo enable' to create it. Nothing was changed.
      """

  Scenario: A post meta field deleted by one command and added again by a later one is a logical key conflict
    When I run `env WP_CLI_UNDO=0 wp post meta add 1 undo_colour red`
    And I run `wp db query "SELECT meta_id FROM wp_postmeta WHERE post_id = 1 AND meta_key = 'undo_colour'" --skip-column-names`
    Then save STDOUT as {DELETED_META_ID}

    When I run `wp post meta delete 1 undo_colour`
    And I run `wp post meta add 1 undo_colour blue`
    And I run `wp db query "SELECT meta_id FROM wp_postmeta WHERE post_id = 1 AND meta_key = 'undo_colour'" --skip-column-names`
    Then save STDOUT as {NEWER_META_ID}

    When I try `wp undo revert 1 --yes`
    Then the return code should be 2
    And STDERR should contain:
      """
      Warning: Conflict: wp_postmeta {"meta_id":"{DELETED_META_ID}"}: logical key reused: row {"meta_id":"{NEWER_META_ID}"}, added after the command, has the same post_id, meta_key.
      """
    And STDERR should contain:
      """
      Error: Entry 1 was not restored: 1 recorded row changed after the command. Nothing was changed.
      """

    When I run `wp post meta get 1 undo_colour`
    Then STDOUT should be:
      """
      blue
      """

  Scenario: wp undo list and show print a status with control, bidirectional and zero-width characters replaced
    When I run `wp option update blogname Changed`
    And I run `env WP_CLI_UNDO=0 wp eval 'global $wpdb; $wpdb->query( $wpdb->prepare( "UPDATE wp_undo_entries SET status = %s", "ready\u{202E}\x1b[31m" ) );'`
    And I run `wp undo list --fields=id,status --format=csv`
    Then STDOUT should be:
      """
      id,status
      1,ready??[31m
      """

    When I run `wp undo show 1 --format=json`
    Then STDOUT should contain:
      """
      "status":"ready??[31m"
      """
