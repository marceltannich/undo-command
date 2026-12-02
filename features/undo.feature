Feature: The undo namespace exists, records nothing, undoes nothing and changes nothing

  Scenario: wp help says that this version records nothing and lists no subcommands
    Given an empty directory

    When I run `wp help`
    Then STDOUT should contain:
      """
      records nothing
      """

    When I run `wp help undo`
    Then STDOUT should contain:
      """
      wp undo
      """
    And STDOUT should contain:
      """
      This version records nothing and cannot undo anything
      """
    And STDOUT should not match /SUBCOMMANDS\s*\n {2}\S/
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
  # loaded (`--skip-packages` does not unload it). What this proves is that the
  # undo namespace and a read-only command write nothing.
  Scenario: wp help undo, wp undo and a read-only command change no table and create none
    Given a WP install

    When I run `wp db tables --all-tables --format=csv`
    Then save STDOUT as {TABLES}

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I run `wp help undo`
    And I try `wp undo`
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
