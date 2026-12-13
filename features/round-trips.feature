Feature: wp undo last puts back exactly what a command changed

  # checksums.php prints one checksum per table of the site: every row in
  # primary key order, the journal tables left out. Transients are excluded
  # from recording by design, and WordPress writes the doing_cron transient
  # on every run, so transient rows are left out of the checksum of the
  # options table. Each scenario first proves that the command changed a
  # checksum, then that the undo brought every checksum back.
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
    And I run `env WP_CLI_UNDO=0 wp post meta add 1 undo_existing_key first`
    And I run `env WP_CLI_UNDO=0 wp option get blogname`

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
    And STDERR should be empty

    When I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp db query "SELECT status, IFNULL(undone_by, 'none') FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      undone	none
      """

    Examples:
      | command                                                   |
      | option update blogname Changed                            |
      | post update 1 --post_title=Changed --post_content=Other   |
      | post delete 1 --force                                     |
      | post meta update 1 undo_new_key inserted                  |
      | post meta update 1 undo_existing_key updated              |
      | user update 1 --display_name=Changed                      |
      | term update category 1 --name=Changed                     |
      | search-replace 'Hello world' 'Goodbye world'              |
      | search-replace example.com example.org --precise          |

  Scenario: Bytes that are not UTF-8 and text with percent signs, quotes and backslashes are restored byte for byte
    When I run `wp db query "CREATE TABLE wp_undo_example (id int unsigned NOT NULL, data blob NULL, note varchar(100) NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"`
    And I run `wp db query "INSERT INTO wp_undo_example (id, data, note) VALUES (1, UNHEX('FF00FE27255C80'), CONCAT('100% ', CHAR(39), 'quoted', CHAR(39), ' ', CHAR(92), ' back')), (2, UNHEX('C328'), NULL)"`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET data = UNHEX(\"00\"), note = \"plain\" WHERE id = 1" ); $wpdb->query( "DELETE FROM wp_undo_example WHERE id = 2" );'`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should not contain:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp undo last --yes`
    And I run `env WP_CLI_UNDO=0 wp eval-file checksums.php`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp db query "SELECT id, HEX(data), HEX(note) FROM wp_undo_example ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	FF00FE27255C80	31303025202771756F74656427205C206261636B
      2	C328	NULL
      """
