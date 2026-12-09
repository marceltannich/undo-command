Feature: Writes to the cron option are recorded

  # Observed in one run: each command writes the cron option once, with an UPDATE.
  Scenario: wp cron event schedule and unschedule are each recorded as a ready entry with one row
    Given a WP install

    When I try `wp undo enable`
    And I run `wp cron event schedule undo_example_hook now hourly`
    And I run `wp cron event unschedule undo_example_hook`
    And I run `wp db query "SELECT command, status, IFNULL(partial_reasons, 'none'), row_count FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      cron event schedule undo_example_hook now hourly	ready	none	1
      cron event unschedule undo_example_hook	ready	none	1
      """
