Feature: A ready entry holds every row a real command changed, with the values from before

  # snapshot.php writes every table of the site except the journal, keyed by
  # primary key. verify.php applies the journal of the newest entry that is
  # not a snapshot to the snapshot taken after the command, in memory, the
  # way an exact undo would: an I row is deleted, a U or D row is put back
  # from its before-image. The result must equal the snapshot taken before
  # the command. It also checks every after-hash against the row after the
  # command. Transients and the package's own option are excluded by design
  # and left out of both snapshots. The snapshots run with WP_CLI_UNDO=0.
  Background:
    Given a WP install
    And a snapshot.php file:
      """
      <?php
      global $wpdb;
      $journal_tables = array( $wpdb->prefix . 'undo_entries', $wpdb->prefix . 'undo_rows' );
      $data           = array();
      foreach ( $wpdb->get_col( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" ) as $table ) {
        if ( in_array( $table, $journal_tables, true ) ) {
          continue;
        }
        $keys = array();
        foreach ( $wpdb->get_results( "SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'", ARRAY_A ) as $key ) {
          $keys[ (int) $key['Seq_in_index'] ] = $key['Column_name'];
        }
        ksort( $keys );
        if ( array() === $keys ) {
          continue;
        }
        $rows = array();
        foreach ( $wpdb->get_results( "SELECT * FROM `$table`", ARRAY_A ) as $row ) {
          $name = $table === $wpdb->options ? $row['option_name'] : '';
          if ( 0 === strpos( $name, '_transient_' ) || 0 === strpos( $name, '_site_transient_' ) || 'undo_command_enabled' === $name ) {
            continue;
          }
          ksort( $row );
          $rows[ Tannich\Undo_Command\Row_Image::pk_json( $row, array_values( $keys ) ) ] = $row;
        }
        $data[ $table ] = $rows;
      }
      file_put_contents( $args[0], serialize( $data ) );
      """
    And a verify.php file:
      """
      <?php
      global $wpdb;
      $before  = unserialize( file_get_contents( $args[0] ) );
      $after   = unserialize( file_get_contents( $args[1] ) );
      $entry   = $wpdb->get_row( "SELECT id, command, status, partial_reasons, row_count FROM {$wpdb->prefix}undo_entries WHERE command NOT LIKE 'eval-file snapshot.php%' ORDER BY id DESC LIMIT 1", ARRAY_A );
      $rows    = $wpdb->get_results( $wpdb->prepare( "SELECT table_name, pk_json, operation, before_data, after_hash FROM {$wpdb->prefix}undo_rows WHERE entry_id = %d ORDER BY seq", (int) $entry['id'] ), ARRAY_A );
      $undone  = $after;
      $wrong   = 0;
      foreach ( $rows as $row ) {
        $table = $row['table_name'];
        $key   = $row['pk_json'];
        if ( $table === $wpdb->options && ! isset( $before[ $table ][ $key ] ) && ! isset( $after[ $table ][ $key ] ) ) {
          // A transient or the package's option, left out of both snapshots.
          continue;
        }
        $now = isset( $after[ $table ][ $key ] ) ? $after[ $table ][ $key ] : null;
        if ( 'D' === $row['operation'] ? null !== $row['after_hash'] : ( null === $now || $row['after_hash'] !== Tannich\Undo_Command\Row_Image::after_hash( $now ) ) ) {
          ++$wrong;
        }
        if ( 'I' === $row['operation'] ) {
          unset( $undone[ $table ][ $key ] );
        } else {
          $image = Tannich\Undo_Command\Row_Image::decode_before_data( $row['before_data'] );
          ksort( $image );
          $undone[ $table ][ $key ] = $image;
        }
      }
      $differences = array();
      foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $undone ) ) ) as $table ) {
        $was = isset( $before[ $table ] ) ? $before[ $table ] : array();
        $is  = isset( $undone[ $table ] ) ? $undone[ $table ] : array();
        foreach ( array_unique( array_merge( array_keys( $was ), array_keys( $is ) ) ) as $key ) {
          if ( ! isset( $was[ $key ] ) || ! isset( $is[ $key ] ) || $was[ $key ] !== $is[ $key ] ) {
            $differences[] = $table . ' ' . $key;
          }
        }
      }
      echo 'entry: ', $entry['command'], "\n";
      echo 'status: ', $entry['status'], ' ', null === $entry['partial_reasons'] ? 'none' : $entry['partial_reasons'], "\n";
      echo 'journal rows: ', $entry['row_count'] === (string) count( $rows ) ? 'as counted' : 'not as counted', "\n";
      echo 'wrong after-hashes: ', $wrong, "\n";
      echo 'differences after an exact undo: ', count( $differences ), "\n";
      foreach ( array_slice( $differences, 0, 5 ) as $difference ) {
        WP_CLI::warning( $difference );
      }
      """
    And I try `wp undo enable`

  Scenario Outline: wp <command> is ready and its journal undoes it exactly
    When I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php before.ser`
    And I run `wp <command>`
    And I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php after.ser`
    And I run `env WP_CLI_UNDO=0 wp eval-file verify.php before.ser after.ser`
    Then STDOUT should be:
      """
      entry: <command>
      status: ready none
      journal rows: as counted
      wrong after-hashes: 0
      differences after an exact undo: 0
      """

    Examples:
      | command                                                                                  |
      | post create --post_title=Published --post_status=publish                                 |
      | post create --post_title=Scheduled --post_status=future --post_date=2030-01-01T10:00:00  |
      | post create --post_title=Tagged --post_status=draft --tags_input=one,two --post_category=1 |
      | user create carol carol@example.com --role=editor                                        |
      | term create category Child --parent=1                                                    |
      | option add undo_plugin_settings first --autoload=no                                      |
      | option update undo_plugin_version 1.2.3 --autoload=yes                                   |
      | option update blogname Changed                                                           |
      | option delete blogdescription                                                            |
      | comment create --comment_post_ID=1 --comment_content=Hello                               |
      | menu create Main                                                                         |
      | post meta add 1 undo_meta undo_value                                                     |
      | user meta add 1 undo_meta undo_value                                                     |
      | post generate --count=600                                                                |
      | term generate post_tag --count=300                                                       |
      | comment generate --count=300                                                             |

  Scenario Outline: wp <command> on rows that exist is ready and its journal undoes it exactly
    When I run `env WP_CLI_UNDO=0 wp post create --post_title=Existing --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}
    When I run `env WP_CLI_UNDO=0 wp comment create --comment_post_ID={POST_ID} --comment_content=Attached`
    And I run `env WP_CLI_UNDO=0 wp post meta add {POST_ID} undo_key undo_value`
    And I run `env WP_CLI_UNDO=0 wp post term add {POST_ID} post_tag attached`
    And I run `env WP_CLI_UNDO=0 wp option add undo_plugin_settings '{"a":[1,2]}' --format=json`
    And I run `env WP_CLI_UNDO=0 wp user create dave dave@example.com --porcelain`
    Then save STDOUT as {USER_ID}

    When I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php before.ser`
    And I run `wp <command>`
    And I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php after.ser`
    And I run `env WP_CLI_UNDO=0 wp eval-file verify.php before.ser after.ser`
    Then STDOUT should be:
      """
      entry: <command>
      status: ready none
      journal rows: as counted
      wrong after-hashes: 0
      differences after an exact undo: 0
      """

    Examples:
      | command                                        |
      | post delete {POST_ID}                          |
      | post delete {POST_ID} --force                  |
      | option patch insert undo_plugin_settings b 3   |
      | option update undo_plugin_settings replaced    |
      | user delete {USER_ID} --reassign=1             |

  # More than 500 rows and more than 4 MB of compressed before-images, so
  # that journal rows are held across statements and written in several
  # batches. --precise sends one UPDATE per row (PHP mode); without it the
  # posts table, which holds no serialized data, gets one UPDATE per column.
  # With the WP-CLI Phar, which runs under PHP's default memory_limit of 128M,
  # the second example once stopped at the memory guard for about 6 MB of post
  # content: wpdb kept the rows of the package's own fetch in last_result next
  # to their before-images. The package now frees that result after its
  # queries, and the example is ready at 128M.
  Scenario Outline: wp search-replace <flags> over more than 500 rows and 4 MB is ready and its journal undoes it exactly
    When I run `env WP_CLI_UNDO=0 wp eval 'global $wpdb; for ( $i = 0; $i < 700; $i++ ) { $wpdb->insert( $wpdb->posts, array( "post_title" => "Row $i", "post_name" => "row-$i", "post_status" => "publish", "post_content" => "needle " . ( $i < 450 ? base64_encode( random_bytes( 10000 ) ) : "small $i" ) ) ); $wpdb->insert( $wpdb->postmeta, array( "post_id" => $wpdb->insert_id, "meta_key" => "undo_key", "meta_value" => serialize( array( "needle", $i ) ) ) ); }'`
    And I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php before.ser`
    And I run `wp search-replace needle haystack <flags>`
    And I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php after.ser`
    And I run `env WP_CLI_UNDO=0 wp eval-file verify.php before.ser after.ser`
    Then STDOUT should be:
      """
      entry: search-replace needle haystack <flags>
      status: ready none
      journal rows: as counted
      wrong after-hashes: 0
      differences after an exact undo: 0
      """

    When I run `wp db query "SELECT row_count >= 1400, byte_count > 4194304 FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      1	1
      """

    Examples:
      | flags               |
      | --precise           |
      | --skip-columns=guid |

  # A process that dies keeps the rows still held (up to 499) out of the
  # journal; its entry must stay `recording`, which is never restored.
  Scenario: A command killed after 700 single-row updates leaves an entry with status recording and its full batches
    Given a killed.php file:
      """
      <?php
      global $wpdb;
      for ( $i = 0; $i < 700; $i++ ) {
        $wpdb->insert( $wpdb->postmeta, array( 'post_id' => 1, 'meta_key' => 'undo_killed', 'meta_value' => (string) $i ) );
      }
      $wpdb->query( "UPDATE {$wpdb->posts} SET post_title = 'Before the signal' WHERE ID = 1" );
      $wpdb->get_var( 'SELECT 1' );
      // 15 is SIGTERM; the constant needs the pcntl extension.
      posix_kill( getmypid(), 15 );
      sleep( 10 );
      """

    When I try `wp eval-file killed.php`
    Then the return code should not be 0

    When I run `wp db query "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key = 'undo_killed'" --skip-column-names`
    Then STDOUT should be:
      """
      700
      """

    When I run `wp db query "SELECT e.status, e.finished_at IS NULL, COUNT(r.id) >= 500, COUNT(r.id) <= 701 FROM wp_undo_entries e LEFT JOIN wp_undo_rows r ON r.entry_id = e.id GROUP BY e.id" --skip-column-names`
    Then STDOUT should be:
      """
      recording	1	1	1
      """

  # Regression: the entry row is created only when the insert is settled,
  # at the next statement. A command killed before that leaves a committed
  # insert and no entry at all, so nothing shows that the command ran.
  Scenario: A command killed right after its only insert leaves an entry with status recording
    Given a killed-insert.php file:
      """
      <?php
      global $wpdb;
      $wpdb->insert( $wpdb->options, array( 'option_name' => 'undo_killed', 'option_value' => 'inserted', 'autoload' => 'off' ) );
      // 15 is SIGTERM; the constant needs the pcntl extension.
      posix_kill( getmypid(), 15 );
      sleep( 10 );
      """

    When I try `wp eval-file killed-insert.php`
    Then the return code should not be 0

    When I run `wp option get undo_killed`
    Then STDOUT should be:
      """
      inserted
      """

    When I run `wp db query "SELECT status, finished_at IS NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      recording	1
      """

  # Regression: rows are held across statements for a batch. When the
  # closer finds autocommit off although it saw no transaction (turned off
  # past the query filter), it drops the held rows, as design.md says, but
  # adds no reason: the entry closes `ready` without the rows of writes that
  # committed before autocommit was turned off. Writing them or a partial
  # entry are both acceptable; a ready entry without them is not.
  Scenario: Rows held for a batch are never dropped from an entry that closes ready
    Given a autocommit-off.php file:
      """
      <?php
      global $wpdb;
      foreach ( array( 'blogname', 'blogdescription', 'admin_email' ) as $name ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CONCAT( option_value, '-changed' ) WHERE option_name = %s", $name ) );
      }
      // Settles the last UPDATE before the connection is touched past the filter.
      $wpdb->get_var( 'SELECT 1' );
      // Past the query filter, as a plugin that handles its own transactions on $wpdb->dbh might do it.
      mysqli_autocommit( $wpdb->dbh, false );
      """

    When I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php before.ser`
    And I run `wp eval-file autocommit-off.php`
    And I run `wp option get blogdescription`
    Then STDOUT should match /-changed$/

    When I run `env WP_CLI_UNDO=0 wp eval-file snapshot.php after.ser`
    And I try `env WP_CLI_UNDO=0 wp eval-file verify.php before.ser after.ser`
    Then STDOUT should match /^status: (ready none\njournal rows: as counted\nwrong after-hashes: 0\ndifferences after an exact undo: 0|partial .*)$/m
