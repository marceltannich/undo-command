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

  # WordPress schedules its own events while it loads, so the command
  # deletes cron itself first; scheduling then adds it with add_option(), an
  # upsert, under a new option_id.
  Scenario: Scheduling an event after the cron option was deleted records the deleted row and the inserted one as ready
    Given a WP install

    When I try `wp undo enable`
    And I run `wp eval 'delete_option( "cron" ); wp_schedule_single_event( time() + 3600, "undo_example_hook" );'`
    And I run `wp db query "SELECT e.command, e.status, IFNULL(e.partial_reasons, 'none'), e.row_count, GROUP_CONCAT(r.operation ORDER BY r.seq SEPARATOR ' ') FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id GROUP BY e.id" --skip-column-names`
    Then STDOUT should be:
      """
      eval ***	ready	none	2	D I
      """
