Feature: An entry holds only the rows its command changed, and an undo refuses a journal that lost or gained rows

  # In SQL mode wp search-replace sends one UPDATE per column without a
  # WHERE: every row of the table is read as a before-image. Rows the UPDATE
  # left as they were are dropped from the entry when it closes. Posts are
  # created with WP_CLI_UNDO=0, so that they belong to no entry.
  # checksums.php prints one checksum per table of the site, the journal
  # tables and transients left out, as in round-trips.feature.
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
    And a replace.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, 'NEEDLE', 'haystack')" );
      """
    And I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval 'for ( $i = 0; $i < 40; $i++ ) { wp_insert_post( array( "post_title" => "Plain $i", "post_content" => "plain text $i", "post_status" => "publish" ) ); }'`
    And I run `env WP_CLI_UNDO=0 wp post create --post_title='First needle' --post_content='a needle here' --post_status=publish --porcelain`
    And save STDOUT as {FIRST}
    And I run `env WP_CLI_UNDO=0 wp post create --post_title='Second' --post_content='another needle' --post_status=publish --porcelain`
    And save STDOUT as {SECOND}
    And I run `env WP_CLI_UNDO=0 wp post create --post_title='Untouched' --post_content='nothing to find' --post_status=publish --porcelain`
    And save STDOUT as {UNTOUCHED}

  Scenario: A search-replace that changes 2 of many posts records exactly those 2 rows, and its undo restores every table
    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp search-replace needle haystack`
    And I run `wp db query "SELECT e.status, e.row_count, r.table_name, r.operation, COUNT(*) FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id GROUP BY e.id, r.table_name, r.operation" --skip-column-names`
    Then STDOUT should be:
      """
      ready	2	wp_posts	U	2
      """

    When I run `wp undo show 1 --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":1,"rows":2,"status":"ready","tables":[{"table":"wp_posts","updated":2,"deleted":0,"inserted":0}]}
      """

    When I run `wp undo last --yes`
    Then STDOUT should contain:
      """
      Success: Restored 2 rows of entry 1.
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

  Scenario: An edit of a post the search-replace did not change does not block its undo
    When I run `wp search-replace needle haystack`
    And I run `wp post update {UNTOUCHED} --post_title=Edited`
    And I run `wp undo revert 1 --yes`
    Then STDOUT should contain:
      """
      Success: Restored 2 rows of entry 1.
      """

    When I run `wp post list --post__in={FIRST},{SECOND},{UNTOUCHED} --orderby=ID --order=ASC --field=post_content`
    Then STDOUT should be:
      """
      a needle here
      another needle
      nothing to find
      """

    When I run `wp post get {UNTOUCHED} --field=post_title`
    Then STDOUT should be:
      """
      Edited
      """

  # replace.php sends the UPDATE of a search-replace in SQL mode, with a
  # search text no post holds: every row is read, none changes. WP-CLI 2's
  # search-replace sends it for every text column; WP-CLI 3 first looks for
  # the text with LIKE BINARY and sends no UPDATE when it finds none.
  Scenario: An UPDATE without WHERE that replaced nothing leaves an entry without rows that blocks no older entry
    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp post update {FIRST} --post_title=Older`
    And I run `wp eval-file replace.php`
    And I run `wp db query "SELECT id, status, row_count > 0, row_count = (SELECT COUNT(*) FROM wp_undo_rows r WHERE r.entry_id = e.id) FROM wp_undo_entries e ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	ready	1	1
      2	ready	0	1
      """

    When I run `wp undo revert 1 --yes`
    Then STDOUT should match /^Success: Restored \d+ rows? of entry 1\.$/m

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

  Scenario: wp undo last right after an UPDATE without WHERE that replaced nothing names it and restores nothing of an older entry
    When I run `wp post update {FIRST} --post_title=Older`
    And I run `wp eval-file replace.php`
    And I run `wp undo last --yes`
    Then STDOUT should contain:
      """
      Entry 2: eval-file replace.php
      """
    And STDOUT should contain:
      """
      Success: Entry 2 had no rows to restore. It is marked undone.
      """

    When I run `wp post get {FIRST} --field=post_title`
    Then STDOUT should be:
      """
      Older
      """

    When I run `wp db query "SELECT id, status FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	ready
      2	undone
      """

  # WP-CLI 2's search-replace sends its UPDATE for every text column, also
  # when the text occurs nowhere; WP-CLI 3 first looks for it (scenario below).
  @less-than-wp-cli-3
  Scenario: A search-replace on WP-CLI 2 that replaces nothing creates an entry without rows, so wp undo last names it and restores nothing
    When I run `wp post update {FIRST} --post_title=Older`
    And I run `wp search-replace NEEDLE haystack wp_posts`
    And I run `wp db query "SELECT id, status, row_count, (SELECT COUNT(*) FROM wp_undo_rows r WHERE r.entry_id = e.id) FROM wp_undo_entries e WHERE id = 2" --skip-column-names`
    Then STDOUT should be:
      """
      2	ready	0	0
      """

    When I run `wp undo last --yes`
    Then STDOUT should contain:
      """
      Entry 2: search-replace NEEDLE haystack wp_posts
      """
    And STDOUT should contain:
      """
      Success: Entry 2 had no rows to restore. It is marked undone.
      """

    When I run `wp post get {FIRST} --field=post_title`
    Then STDOUT should be:
      """
      Older
      """

  @require-wp-cli-3
  Scenario: A search-replace on WP-CLI 3 that finds nothing creates no entry, so wp undo last names the command before it
    When I run `wp post update {FIRST} --post_title=Older`
    And I run `wp search-replace NEEDLE haystack wp_posts`
    And I run `wp undo last --dry-run`
    Then STDOUT should contain:
      """
      Entry 1: post update {FIRST} --post_title=Older
      """

  Scenario: An entry whose journal rows were deleted is refused by revert and last, also as a dry run, and nothing changes
    When I run `wp post update {FIRST} --post_title=Changed`
    And I run `wp db query "SELECT row_count FROM wp_undo_entries" --skip-column-names`
    Then save STDOUT as {ROW_COUNT}

    When I run `wp db query "DELETE FROM wp_undo_rows"`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_AFTER}

    When I try `wp undo revert 1 --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Entry 1 has 0 rows in the journal, but its row count is {ROW_COUNT}.
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The most recent entry, 1, has 0 rows in the journal, but its row count is {ROW_COUNT}.
      """

    When I try `wp undo last --dry-run`
    Then the return code should be 1
    And STDERR should contain:
      """
      but its row count is {ROW_COUNT}.
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_AFTER}
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

  Scenario: After wp undo last marked an entry without rows undone, a second wp undo last refuses and revert of the older entry restores every table
    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp post update {FIRST} --post_title=Older`
    And I run `wp eval-file replace.php`
    And I run `wp undo last --yes`
    Then STDOUT should contain:
      """
      Success: Entry 2 had no rows to restore. It is marked undone.
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The most recent entry, 2, was already undone. Nothing was changed.
      """

    When I run `wp undo revert 1 --yes`
    Then STDOUT should match /^Success: Restored \d+ rows? of entry 1\.$/m

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

  # WordPress turns strict mode off, so an invalid ENUM value is stored as
  # the error value '' (index 0). It reads back as the same text as a real
  # member '' (index 1), so the row looks unchanged at close.
  Scenario: An ENUM set to its error value is put back by the undo
    When I run `wp db query "CREATE TABLE wp_qa_enum (id int NOT NULL PRIMARY KEY, e enum('', 'a') NULL) ENGINE=InnoDB"`
    And I run `wp db query "INSERT INTO wp_qa_enum VALUES (1, '')"`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_qa_enum SET e = \"not a member\" WHERE id = 1" );'`
    And I run `wp db query "SELECT e + 0 FROM wp_qa_enum" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp undo last --yes`
    And I run `wp db query "SELECT e + 0 FROM wp_qa_enum" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """
