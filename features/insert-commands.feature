Feature: Commands that insert rows are recorded row by row

  Scenario: wp post create as a draft, wp option add and wp option update on a new and an existing name are ready
    Given a WP install

    When I try `wp undo enable`
    And I run `wp post create --post_title=Example --post_status=draft --porcelain`
    Then save STDOUT as {POST_ID}

    When I run `wp option add undo_example_new first`
    And I run `wp option update undo_example_fresh created`
    And I run `wp option update undo_example_new second`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      post create --post_title=Example --post_status=draft --porcelain	ready	none	3
      option add undo_example_new first	ready	none	1
      option update undo_example_fresh created	ready	none	1
      option update undo_example_new second	ready	none	1
      """

  Scenario: The journal of wp option add holds the new row with operation I
    Given a WP install
    And a decode.php file:
      """
      <?php
      global $wpdb;
      $entry_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}undo_entries" );
      $option   = $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name = 'undo_example_new'" );
      foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT table_name, pk_json, operation, before_data, after_hash FROM {$wpdb->prefix}undo_rows WHERE entry_id = %d ORDER BY seq", $entry_id ), ARRAY_A ) as $row ) {
        echo $row['table_name'], ' ', $row['pk_json'] === '{"option_id":"' . $option . '"}' ? 'new-option' : $row['pk_json'], ' ', $row['operation'], ' ', null === $row['before_data'] ? 'no-before' : 'before', ' ', null === $row['after_hash'] ? 'no-hash' : 'hash', "\n";
      }
      """

    When I try `wp undo enable`
    And I run `wp option add undo_example_new first`
    And I run `wp eval-file decode.php`
    Then STDOUT should be:
      """
      wp_options new-option I no-before hash
      """

  # Observed in one run on MySQL 8.0 with WP-CLI 2 and on MariaDB 10.6 with the WP-CLI 3.0.1 Phar, with the same result.
  # The statuses are the same on every WordPress version; the row counts of three commands depend on it:
  # wp user update writes one usermeta row fewer from WordPress 6.7, wp post update one row fewer from 6.9,
  # and wp user create one usermeta row more from 7.1 (each found by running the scenario on 6.0, 6.6 to 7.2).
  @less-than-wp-6.7
  Scenario: wp term create, wp user create, wp post update, wp user update, wp term update and wp post delete --force are ready, WordPress before 6.7
    Given a WP install

    When I run `wp post create --post_title=Example --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}
    When I run `wp user create alice alice@example.com --porcelain`
    Then save STDOUT as {USER_ID}
    When I run `wp term create category Existing --porcelain`
    Then save STDOUT as {TERM_ID}

    When I try `wp undo enable`
    And I run `wp term create category Example --porcelain`
    And I run `wp user create bob bob@example.com --porcelain`
    And I run `wp post update {POST_ID} --post_title=Changed`
    And I run `wp user update {USER_ID} --display_name=Alice`
    And I run `wp term update category {TERM_ID} --name=Renamed`
    And I run `wp post delete {POST_ID} --force`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      term create category Example --porcelain	ready	none	4
      user create bob bob@example.com --porcelain	ready	none	16
      post update {POST_ID} --post_title=Changed	ready	none	3
      user update {USER_ID} --display_name=Alice	ready	none	2
      term update category {TERM_ID} --name=Renamed	ready	none	4
      post delete {POST_ID} --force	ready	none	7
      """

  @require-wp-6.7 @less-than-wp-6.9
  Scenario: wp term create, wp user create, wp post update, wp user update, wp term update and wp post delete --force are ready, WordPress 6.7 and 6.8
    Given a WP install

    When I run `wp post create --post_title=Example --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}
    When I run `wp user create alice alice@example.com --porcelain`
    Then save STDOUT as {USER_ID}
    When I run `wp term create category Existing --porcelain`
    Then save STDOUT as {TERM_ID}

    When I try `wp undo enable`
    And I run `wp term create category Example --porcelain`
    And I run `wp user create bob bob@example.com --porcelain`
    And I run `wp post update {POST_ID} --post_title=Changed`
    And I run `wp user update {USER_ID} --display_name=Alice`
    And I run `wp term update category {TERM_ID} --name=Renamed`
    And I run `wp post delete {POST_ID} --force`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      term create category Example --porcelain	ready	none	4
      user create bob bob@example.com --porcelain	ready	none	16
      post update {POST_ID} --post_title=Changed	ready	none	3
      user update {USER_ID} --display_name=Alice	ready	none	1
      term update category {TERM_ID} --name=Renamed	ready	none	4
      post delete {POST_ID} --force	ready	none	7
      """

  @require-wp-6.9 @less-than-wp-7.1
  Scenario: wp term create, wp user create, wp post update, wp user update, wp term update and wp post delete --force are ready, WordPress 6.9 and 7.0
    Given a WP install

    When I run `wp post create --post_title=Example --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}
    When I run `wp user create alice alice@example.com --porcelain`
    Then save STDOUT as {USER_ID}
    When I run `wp term create category Existing --porcelain`
    Then save STDOUT as {TERM_ID}

    When I try `wp undo enable`
    And I run `wp term create category Example --porcelain`
    And I run `wp user create bob bob@example.com --porcelain`
    And I run `wp post update {POST_ID} --post_title=Changed`
    And I run `wp user update {USER_ID} --display_name=Alice`
    And I run `wp term update category {TERM_ID} --name=Renamed`
    And I run `wp post delete {POST_ID} --force`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      term create category Example --porcelain	ready	none	4
      user create bob bob@example.com --porcelain	ready	none	16
      post update {POST_ID} --post_title=Changed	ready	none	2
      user update {USER_ID} --display_name=Alice	ready	none	1
      term update category {TERM_ID} --name=Renamed	ready	none	4
      post delete {POST_ID} --force	ready	none	7
      """

  @require-wp-7.1
  Scenario: wp term create, wp user create, wp post update, wp user update, wp term update and wp post delete --force are ready, WordPress 7.1 and newer
    Given a WP install

    When I run `wp post create --post_title=Example --post_status=publish --porcelain`
    Then save STDOUT as {POST_ID}
    When I run `wp user create alice alice@example.com --porcelain`
    Then save STDOUT as {USER_ID}
    When I run `wp term create category Existing --porcelain`
    Then save STDOUT as {TERM_ID}

    When I try `wp undo enable`
    And I run `wp term create category Example --porcelain`
    And I run `wp user create bob bob@example.com --porcelain`
    And I run `wp post update {POST_ID} --post_title=Changed`
    And I run `wp user update {USER_ID} --display_name=Alice`
    And I run `wp term update category {TERM_ID} --name=Renamed`
    And I run `wp post delete {POST_ID} --force`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      term create category Example --porcelain	ready	none	4
      user create bob bob@example.com --porcelain	ready	none	17
      post update {POST_ID} --post_title=Changed	ready	none	2
      user update {USER_ID} --display_name=Alice	ready	none	1
      term update category {TERM_ID} --name=Renamed	ready	none	4
      post delete {POST_ID} --force	ready	none	7
      """
