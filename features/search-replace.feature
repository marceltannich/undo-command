Feature: search-replace on WP-CLI 3 records the rows it changes

  # Needs the search-replace command: bundled in the WP-CLI Phar, and in
  # require-dev only if wp-cli/search-replace-command is added there.

  Scenario: search-replace in PHP and SQL mode records the rows it changes, with the values from before
    Given a WP install
    And a seed.php file:
      """
      <?php
      wp_insert_post( array( 'post_title' => 'One', 'post_content' => 'Visit http://example.com/a', 'post_status' => 'publish' ) );
      update_option( 'undo_test_serialized', array( 'url' => 'http://example.com/b' ) );
      """
    And a before.php file:
      """
      <?php
      global $wpdb;
      $entry_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}undo_entries" );
      foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT table_name, pk_json, operation, before_data, after_hash FROM {$wpdb->prefix}undo_rows WHERE entry_id = %d ORDER BY seq", $entry_id ), ARRAY_A ) as $row ) {
        $row['before'] = null === $row['before_data'] ? null : Tannich\Undo_Command\Row_Image::decode_before_data( $row['before_data'] );
        if ( isset( $row['before']['option_name'] ) && 'undo_test_serialized' === $row['before']['option_name'] ) {
          echo $row['before']['option_value'], "\n";
        }
        if ( isset( $row['before']['post_title'] ) && 'One' === $row['before']['post_title'] ) {
          echo $row['before']['post_content'], "\n";
        }
      }
      """
    When I run `wp eval-file seed.php`
    And I try `wp undo enable`
    And I run `wp search-replace http://example.com http://example.org`
    And I run `wp db query "SELECT status, IFNULL(partial_reasons, 'none') FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      ready	none
      """
    When I run `wp eval-file before.php`
    Then STDOUT should be:
      """
      a:1:{s:3:"url";s:20:"http://example.com/b";}
      Visit http://example.com/a
      """

  Scenario: --debug=undo on search-replace prints no value of a row it changes, on every WP-CLI version
    Given a WP install
    When I run `wp option add example_api_key SECRETBEFORE`
    And I try `wp undo enable`
    And I try `wp search-replace SECRETBEFORE SECRETAFTER wp_options --debug=undo`
    Then STDERR should contain:
      """
      Debug: update on wp_options:
      """
    And STDERR should not contain:
      """
      SECRET
      """

  # search-replace on WP-CLI 2 (v2.1.11) updates every row of a column in SQL mode; v3 skips columns without matches.
  @require-wp-cli-3
  Scenario: --debug=undo on search-replace prints no value of a row it changes
    Given a WP install
    When I run `wp option add undo_test_api_key SECRETBEFORE`
    And I try `wp undo enable`
    And I try `wp search-replace SECRETBEFORE SECRETAFTER wp_options --debug=undo`
    Then STDERR should contain:
      """
      Debug: update on wp_options: 1 row read, 1 recorded
      """
    And STDERR should not contain:
      """
      SECRET
      """
