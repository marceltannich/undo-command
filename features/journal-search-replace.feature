Feature: search-replace leaves the journal as it was

  # wp search-replace rewrites only columns whose type contains `text` or
  # `varchar`. The text of the entries table is stored in binary columns, so
  # a replace never reaches a stored command line or a status.

  Scenario: search-replace with --all-tables changes no command line and no status in the journal
    Given a WP install
    When I try `wp undo enable`
    And I run `wp post create --post_title='Marmalade undo' --porcelain`
    And I run `wp search-replace Marmalade Jam --all-tables`
    Then STDOUT should contain:
      """
      wp_posts
      """
    And STDOUT should not contain:
      """
      wp_undo_
      """

    When I run `wp search-replace ready waiting --all-tables`
    Then STDOUT should not contain:
      """
      wp_undo_
      """

    When I run `wp undo list --format=json --fields=id,command,status`
    Then STDOUT should contain:
      """
      {"id":2,"command":"search-replace Marmalade Jam --all-tables","status":"ready"},{"id":1,"command":"post create --post_title='Marmalade undo' --porcelain","status":"ready"}]
      """

    When I run `wp undo show 1 --format=json`
    Then STDOUT should be JSON containing:
      """
      {"id":1,"command":"post create --post_title='Marmalade undo' --porcelain","status":"ready","partial_reasons":"none"}
      """
