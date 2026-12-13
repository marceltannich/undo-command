Feature: The undo command lists, shows and reverts entries

  Scenario: wp help lists enable, disable, list, show, revert and last, and no longer says that nothing can be undone
    Given an empty directory

    # WP-CLI 3 wraps the summary in this list.
    When I run `wp help`
    Then STDOUT should contain:
      """
      Records what WP-CLI commands change in the database
      """
    And STDOUT should not contain:
      """
      cannot undo
      """

    When I run `wp help undo`
    Then STDOUT should contain:
      """
      Records what WP-CLI commands change in the database and undoes one command.
      """
    And STDOUT should match /SUBCOMMANDS\n\n  disable +Turns recording off for the current site\.\n  enable +Turns recording on for the current site\.\n  last +Same as `revert`, for the most recent entry\.\n  list +Lists entries, newest first\.\n  revert +Undoes one entry\.\n  show +Shows what one entry changed\.\n\n/
    And STDERR should be empty

    When I run `wp help undo revert`
    Then STDOUT should contain:
      """
      wp undo revert <id> [--dry-run] [--yes]
      """
    And STDOUT should contain:
      """
      An undo is not recorded and cannot itself be undone.
      """
    And STDOUT should contain:
      """
      3: Not restored because the entry is partial or still has status
      """

    When I run `wp help undo list`
    Then STDOUT should contain:
      """
      wp undo list [--limit=<number>] [--fields=<fields>] [--format=<format>]
      """

  Scenario: wp undo prune does not exist yet, fails and leaves the data alone
    Given a WP install

    When I run `wp option update blogname "Changed by the user"`
    And I try `wp undo prune 1 --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      'prune' is not a registered subcommand of 'undo'
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Changed by the user
      """

  # The package is part of the test install, so the baseline is taken with it
  # loaded (`--skip-packages` does not unload it). What this proves is that,
  # before `wp undo enable`, the undo commands and a read-only command write
  # nothing and create no journal table.
  Scenario: Before wp undo enable, wp undo commands and a read-only command change no table and create none
    Given a WP install

    When I run `wp db tables --all-tables --format=csv`
    Then save STDOUT as {TABLES}

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp help undo`
    And I try `wp undo`
    And I run `echo n | wp undo disable`
    And I try `wp undo list`
    Then the return code should be 1
    And STDERR should contain:
      """
      Run 'wp undo enable' to create it.
      """

    When I try `wp undo last --yes`
    Then the return code should be 1

    When I run `wp option get siteurl`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

    When I run `wp db tables --all-tables --format=csv`
    Then STDOUT should be:
      """
      {TABLES}
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty
