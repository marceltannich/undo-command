Feature: The undo command has only enable and disable and undoes nothing yet

  Scenario: wp help says that this version cannot undo anything yet and lists only enable and disable
    Given an empty directory

    # WP-CLI 3 wraps the summary after "cannot undo" in this list.
    When I run `wp help`
    Then STDOUT should contain:
      """
      Undoes WP-CLI commands. This version cannot undo
      """

    When I run `wp help undo`
    Then STDOUT should contain:
      """
      wp undo
      """
    And STDOUT should contain:
      """
      Undoes WP-CLI commands. This version cannot undo anything yet.
      """
    And STDOUT should match /SUBCOMMANDS\n\n  disable +Turns recording off for the current site\.\n  enable +Turns recording on for the current site\.\n\n/
    And STDERR should be empty

  Scenario: Undo subcommands from the docs do not exist, fail and leave the data alone
    Given a WP install

    When I run `wp option update blogname "Changed by the user"`
    Then STDOUT should contain:
      """
      Success:
      """

    When I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      'last' is not a registered subcommand of 'undo'
      """
    And STDOUT should not contain:
      """
      Success
      """

    When I try `wp undo revert 1 --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      'revert' is not a registered subcommand of 'undo'
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Changed by the user
      """

  # The package is part of the test install, so the baseline is taken with it
  # loaded (`--skip-packages` does not unload it). What this proves is that,
  # before `wp undo enable`, the undo command, `wp undo disable` and a
  # read-only command write nothing and create no journal table.
  Scenario: Before wp undo enable, wp undo commands and a read-only command change no table and create none
    Given a WP install

    When I run `wp db tables --all-tables --format=csv`
    Then save STDOUT as {TABLES}

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp help undo`
    And I try `wp undo`
    And I run `echo n | wp undo disable`
    And I run `wp option get siteurl`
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
