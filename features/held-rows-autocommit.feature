Feature: A ready entry holds the rows of committed writes when autocommit goes off past the filter

  Background:
    Given a WP install
    And I try `wp undo enable`

  Scenario: A committed update followed by mysqli_autocommit() off never leaves a ready entry without its row
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE {$wpdb->options} SET option_value = \"Changed\" WHERE option_name = \"blogname\"" ); $wpdb->get_var( "SELECT 1" ); mysqli_autocommit( $wpdb->dbh, false );'`
    Then STDERR should be empty

    When I run `wp db query "SELECT option_value FROM wp_options WHERE option_name = 'blogname'" --skip-column-names`
    Then STDOUT should be:
      """
      Changed
      """

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction"]
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries e WHERE e.status = 'ready' AND NOT EXISTS (SELECT 1 FROM wp_undo_rows r WHERE r.entry_id = e.id AND r.pk_json = CONCAT('{\"option_id\":\"', (SELECT option_id FROM wp_options WHERE option_name = 'blogname'), '\"}'))" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """
