Feature: Entries older than 30 days are deleted when a recorded command ends

  Background:
    Given a WP install
    And I try `wp undo enable`
    And I run `wp db query "INSERT INTO wp_undo_entries (command, started_at, status) VALUES ('ready 31', UTC_TIMESTAMP() - INTERVAL 31 DAY, 'ready'), ('partial 31', UTC_TIMESTAMP() - INTERVAL 31 DAY, 'partial'), ('recording 31', UTC_TIMESTAMP() - INTERVAL 31 DAY, 'recording'), ('ready 29', UTC_TIMESTAMP() - INTERVAL 29 DAY, 'ready')"`
    And I run `wp db query "INSERT INTO wp_undo_rows (entry_id, seq, table_name, pk_json, operation) SELECT id, 1, 'wp_options', '{\"option_id\":\"1\"}', 'U' FROM wp_undo_entries"`

  Scenario: A recorded command deletes the entries older than 30 days and their rows, and keeps the rest
    When I run `wp option update blogname Changed`
    Then STDOUT should be:
      """
      Success: Updated 'blogname' option.
      """
    And STDERR should be empty

    When I run `wp db query "SELECT command, status FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      ready 29	ready
      option update blogname Changed	ready
      """

    When I run `wp db query "SELECT e.command, COUNT(*) FROM wp_undo_rows r LEFT JOIN wp_undo_entries e ON e.id = r.entry_id GROUP BY r.entry_id, e.command ORDER BY r.entry_id" --skip-column-names`
    Then STDOUT should be:
      """
      ready 29	1
      option update blogname Changed	1
      """

  Scenario: A command that records nothing deletes nothing
    When I run `wp option get blogname`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      4
      """

  Scenario: A command that is not recorded deletes nothing
    When I run `env WP_CLI_UNDO=0 wp option update blogname Changed`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      4
      """

  Scenario: While recording is off, old entries stay; once it is on again, a recorded command deletes them
    When I run `wp undo disable --yes`
    And I run `wp option update blogname Changed`
    And I run `wp db query "SELECT command FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      ready 31
      partial 31
      recording 31
      ready 29
      """

    # enable warns on STDERR that nothing can be undone yet.
    When I try `wp undo enable`
    And I run `wp option update blogname Again`
    And I run `wp db query "SELECT command FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      ready 29
      option update blogname Again
      """

  # Entry ids follow the first write, not started_at: a command that starts
  # first and writes last gets the larger id. Pruning goes by started_at.
  Scenario: An old entry with a larger id than a younger entry is deleted with all its rows
    When I run `wp db query "INSERT INTO wp_undo_entries (id, command, started_at, status) VALUES (1000, 'ready 40 larger id', UTC_TIMESTAMP() - INTERVAL 40 DAY, 'ready')"`
    And I run `wp db query "INSERT INTO wp_undo_rows (entry_id, seq, table_name, pk_json, operation) VALUES (1000, 1, 'wp_options', '{\"option_id\":\"1\"}', 'U'), (1000, 2, 'wp_options', '{\"option_id\":\"2\"}', 'U')"`
    And I run `wp option update blogname Changed`
    And I run `wp db query "SELECT command FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      ready 29
      option update blogname Changed
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_rows WHERE entry_id = 1000 OR entry_id NOT IN (SELECT id FROM wp_undo_entries)" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """
