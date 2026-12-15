Feature: Limitations that docs/limitations.md describes for wp theme activate and for commands that start WP-CLI in a new process

  # wp theme activate and wp rewrite come from WP-CLI packages that the
  # Composer setup of this repository does not install; the WP-CLI 3 Phar
  # bundles them.
  Background:
    Given a WP install
    And a wp-content/themes/qa-other/style.css file:
      """
      /*
      Theme Name: QA Other
      */
      """
    And a wp-content/themes/qa-other/index.php file:
      """
      <?php
      """
    And I try `wp undo enable`

  @require-wp-cli-3
  Scenario: wp undo itself finishes a theme switch, also with --dry-run, without recording it, and the entry of wp theme activate cannot be undone
    When I run `wp option get stylesheet`
    Then save STDOUT as {OLD_THEME}

    When I run `wp theme activate qa-other`
    # wp db query does not load WordPress, so it shows the option as wp theme activate left it.
    And I run `wp db query "SELECT option_value FROM wp_options WHERE option_name = 'theme_switched'" --skip-column-names`
    Then STDOUT should be:
      """
      {OLD_THEME}
      """

    When I try `wp undo last --dry-run`
    And I run `wp db query "SELECT CONCAT('[', option_value, ']') FROM wp_options WHERE option_name = 'theme_switched'" --skip-column-names`
    Then STDOUT should be:
      """
      []
      """

    When I run `wp db query "SELECT id, command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      1	theme activate qa-other
      """

    When I try `wp undo last --yes`
    Then the return code should be 2
    And STDERR should contain:
      """
      Error: Entry 1 was not restored
      """

    When I run `wp option get stylesheet`
    Then STDOUT should be:
      """
      qa-other
      """

  @require-wp-cli-3
  Scenario: wp rewrite structure creates two entries, and wp undo last names the flush
    When I run `wp rewrite structure '/%postname%/'`
    And I run `wp db query "SELECT id, command FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	rewrite structure /%postname%/
      2	rewrite flush
      """

    When I run `wp undo last --dry-run`
    Then STDOUT should contain:
      """
      Entry 2: rewrite flush
      """
