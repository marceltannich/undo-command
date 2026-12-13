Feature: Turn recording on and off for a site

  Scenario: wp undo enable creates the journal tables and stores the option without autoload
    Given a WP install

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty

    When I try `wp undo enable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording is on for this site.
      """
    And STDERR should be:
      """
      Warning: This version cannot undo anything yet.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be:
      """
      wp_undo_entries
      wp_undo_rows
      """

    # WordPress 6.0 to 6.5 write `no`, 6.6 and later `off`.
    When I run `wp db query "SELECT option_value, autoload FROM wp_options WHERE option_name = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should match /^1\t(no|off)\n*$/

  Scenario: wp undo enable a second time says recording was already on and changes no table
    Given a WP install

    When I try `wp undo enable`
    And I run `wp db query "INSERT INTO wp_undo_entries (command, started_at, status) VALUES ('wp option update blogname Example', '2026-01-01 00:00:00', 'ready')"`
    And I run `wp db query "SHOW CREATE TABLE wp_undo_entries; SHOW CREATE TABLE wp_undo_rows; CHECKSUM TABLE wp_undo_entries, wp_undo_rows, wp_options" --skip-column-names`
    Then save STDOUT as {JOURNAL_BEFORE}

    When I try `wp undo enable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording was already on for this site.
      """

    When I run `wp db query "SHOW CREATE TABLE wp_undo_entries; SHOW CREATE TABLE wp_undo_rows; CHECKSUM TABLE wp_undo_entries, wp_undo_rows, wp_options" --skip-column-names`
    Then STDOUT should be:
      """
      {JOURNAL_BEFORE}
      """

  Scenario: wp undo enable recreates a journal table that is missing
    Given a WP install

    When I try `wp undo enable`
    And I run `wp db query "DROP TABLE wp_undo_rows"`
    And I try `wp undo enable`
    Then STDOUT should be:
      """
      Success: Recording was already on for this site.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be:
      """
      wp_undo_entries
      wp_undo_rows
      """

  Scenario: wp undo enable stores no option when a journal table cannot be created
    Given a WP install
    And a wp-content/mu-plugins/break-journal-table.php file:
      """
      <?php
      // Turns the CREATE TABLE of the rows table into invalid SQL.
      add_filter(
        'query',
        function ( $query ) {
          return str_replace( 'operation char(1)', 'operation no_such_type', $query );
        }
      );
      """

    When I try `wp undo enable`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Could not create the journal tables:
      """
    And STDERR should contain:
      """
      no_such_type
      """
    And STDERR should contain:
      """
      . The recording setting was left as it was.
      """
    And STDOUT should be empty

    When I try `wp option get undo_command_enabled`
    Then the return code should be 1

  Scenario: wp undo enable refuses a table with a journal name that differs from the design and creates nothing
    Given a WP install

    When I run `wp db query "CREATE TABLE wp_undo_rows (id bigint unsigned NOT NULL AUTO_INCREMENT, entry_id bigint unsigned NOT NULL, seq int unsigned NOT NULL, table_name varbinary(255) NOT NULL, pk_json varbinary(20) NOT NULL, operation char(1) NOT NULL, before_data longblob NULL, after_hash binary(20) NULL, PRIMARY KEY (id), KEY entry_seq (entry_id, seq)) ENGINE=InnoDB"`
    And I run `wp db query "SHOW CREATE TABLE wp_undo_rows" --skip-column-names`
    Then save STDOUT as {ROWS_TABLE_BEFORE}

    When I try `wp undo enable`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Table wp_undo_rows exists but does not match the journal definition: column pk_json is varbinary(20), expected varbinary(255). Nothing was changed. Rename the table, then run 'wp undo enable' again.
      """
    And STDOUT should be empty

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be:
      """
      wp_undo_rows
      """

    When I run `wp db query "SHOW CREATE TABLE wp_undo_rows" --skip-column-names`
    Then STDOUT should be:
      """
      {ROWS_TABLE_BEFORE}
      """

    When I try `wp option get undo_command_enabled`
    Then the return code should be 1

  Scenario: wp undo disable with --yes deletes the option and keeps the journal
    Given a WP install

    When I try `wp undo enable`
    And I run `wp db query "INSERT INTO wp_undo_entries (command, started_at, status) VALUES ('wp option update blogname Example', '2026-01-01 00:00:00', 'ready')"`
    And I run `wp db query "CHECKSUM TABLE wp_undo_entries, wp_undo_rows" --skip-column-names`
    Then save STDOUT as {JOURNAL_BEFORE}

    When I run `wp undo disable --yes`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording is off for this site. The journal was kept.
      """

    When I try `wp option get undo_command_enabled`
    Then the return code should be 1

    When I run `wp db query "CHECKSUM TABLE wp_undo_entries, wp_undo_rows" --skip-column-names`
    Then STDOUT should be:
      """
      {JOURNAL_BEFORE}
      """

  Scenario: wp undo disable asks first, and declining keeps recording on
    Given a WP install

    When I try `wp undo enable`
    And I run `echo n | wp undo disable`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Turn recording off for this site? [y/n]
      """
    And STDOUT should not contain:
      """
      Success
      """

    When I run `wp option get undo_command_enabled`
    Then STDOUT should be:
      """
      1
      """

    When I run `echo y | wp undo disable`
    Then STDOUT should contain:
      """
      Turn recording off for this site? [y/n] Success: Recording is off for this site. The journal was kept.
      """

    When I try `wp option get undo_command_enabled`
    Then the return code should be 1

  Scenario: wp undo disable when recording is off says so without asking
    Given a WP install

    When I run `echo n | wp undo disable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording was already off for this site.
      """
    And STDERR should be empty

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty

  Scenario: wp undo enable refuses on multisite and changes nothing; disable stays harmless
    Given a WP multisite install

    When I run `wp db tables --all-tables --format=csv`
    Then save STDOUT as {TABLES}

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then save STDOUT as {CHECKSUMS_BEFORE}

    When I try `wp undo enable`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: wp undo does not support multisite yet. Nothing was changed.
      """
    And STDOUT should be empty

    When I run `echo n | wp undo disable`
    Then STDOUT should be:
      """
      Success: Recording was already off for this site.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty

    When I run `wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_sitemeta WHERE meta_key = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp db query "CHECKSUM TABLE {TABLES}" --skip-column-names`
    Then STDOUT should be:
      """
      {CHECKSUMS_BEFORE}
      """

  Scenario: wp help shows the text of docs/commands.md for enable and disable
    Given an empty directory

    When I run `wp help undo enable`
    Then STDOUT should contain:
      """
      Turns recording on for the current site.
      """
    And STDOUT should contain:
      """
      Refuses, and changes nothing, on multisite, on databases other than
      """
    And STDOUT should contain:
      """
      alters, renames or drops an existing table.
      """
    And STDOUT should contain:
      """
      wp undo enable
      """
    And STDOUT should contain:
      """
      0: Recording is on, or was already on.
      """
    And STDOUT should contain:
      """
      1: Refused, or the journal tables could not be created or checked, or the
      """

    When I run `wp help undo disable`
    Then STDOUT should contain:
      """
      Turns recording off for the current site.
      """
    And STDOUT should contain:
      """
      The journal tables and their entries are kept.
      """
    And STDOUT should not contain:
      """
      prune
      """
    And STDOUT should contain:
      """
      wp undo disable [--yes]
      """
    And STDOUT should contain:
      """
      0: Recording is off, or was already off.
      """
    And STDOUT should contain:
      """
      1: The setting could not be deleted; recording is still on.
      """

  Scenario: wp undo enable with an upper-case prefix that contains digits creates both tables and is idempotent
    Given an empty directory
    And WP files
    And a database

    When I run `wp config create {CORE_CONFIG_SETTINGS} --dbprefix=WP_Site9_ --skip-check`
    And I run `wp core install --url=example.com --title=Example --admin_user=admin --admin_email=admin@example.com --admin_password=password1 --skip-email`
    And I try `wp undo enable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording is on for this site.
      """

    When I run `wp db query "SHOW TABLES LIKE 'WP\_Site9\_undo%'" --skip-column-names`
    Then STDOUT should be:
      """
      WP_Site9_undo_entries
      WP_Site9_undo_rows
      """

    When I run `wp db query "SHOW CREATE TABLE WP_Site9_undo_entries; SHOW CREATE TABLE WP_Site9_undo_rows" --skip-column-names`
    Then save STDOUT as {DEFINITIONS_BEFORE}

    When I try `wp undo enable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording was already on for this site.
      """
    And STDERR should be:
      """
      Warning: This version cannot undo anything yet.
      """

    When I run `wp db query "SHOW CREATE TABLE WP_Site9_undo_entries; SHOW CREATE TABLE WP_Site9_undo_rows" --skip-column-names`
    Then STDOUT should be:
      """
      {DEFINITIONS_BEFORE}
      """

  # A value of 1 set with `wp option update` (the case design.md names) is
  # autoloaded. enable reports "already on" and turns autoload off.
  Scenario: wp undo enable turns autoload off for a value of 1 set by hand
    Given a WP install

    When I run `wp option update undo_command_enabled 1`
    And I try `wp undo enable`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Recording was already on for this site.
      """

    When I run `wp db query "SELECT autoload FROM wp_options WHERE option_name = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should match /^(no|off)\n*$/

  # Regression: an existing table with the journal's name is never altered, so
  # a value longer than the design's column stays as it is.
  Scenario: wp undo enable never changes data in an existing table that has the journal's name
    Given a WP install

    When I run `wp db query "CREATE TABLE wp_undo_entries (id bigint unsigned NOT NULL AUTO_INCREMENT, command text NOT NULL, started_at datetime NOT NULL, status varchar(255) NOT NULL, PRIMARY KEY (id)); INSERT INTO wp_undo_entries (command, started_at, status) VALUES ('something else', '2026-01-01 00:00:00', 'waiting-for-approval-by-the-site-owner')"`
    And I try `wp undo enable`
    And I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      waiting-for-approval-by-the-site-owner
      """

  # Regression: an existing rows table with another primary key is refused,
  # and the option is not stored.
  Scenario: wp undo enable does not turn recording on when an existing journal table cannot be brought in line
    Given a WP install

    When I run `wp db query "CREATE TABLE wp_undo_rows (entry_id bigint unsigned NOT NULL, seq int unsigned NOT NULL, PRIMARY KEY (entry_id, seq))"`
    And I try `wp undo enable`
    Then the return code should be 1

    When I try `wp option get undo_command_enabled`
    Then the return code should be 1

  # Turning autoload off never removes the option, not even briefly, also on
  # WordPress before 6.4. Run with WP_VERSION=6.0 as well as latest.
  Scenario: wp undo enable never turns recording off while it turns autoload off
    Given a WP install

    When I try `wp undo enable`
    And I run `wp undo disable --yes`
    And I run `wp option update undo_command_enabled 1 --autoload=yes`
    And I run `wp db query "SELECT autoload FROM wp_options WHERE option_name = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should match /^(yes|on)\n*$/

    Given a wp-content/mu-plugins/fail-option-insert.php file:
      """
      <?php
      // Every INSERT of the option fails; UPDATE and DELETE still work.
      add_filter(
        'query',
        function ( $query ) {
          if ( 0 === stripos( ltrim( $query ), 'INSERT' ) && false !== strpos( $query, 'undo_command_enabled' ) ) {
            return 'INSERT INTO no_such_table_for_tests VALUES (1)';
          }
          return $query;
        }
      );
      """

    When I try `wp undo enable`
    And I run `wp db query "SELECT option_value FROM wp_options WHERE option_name = 'undo_command_enabled'" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Nothing is recorded before wp undo enable, and a write is recorded after it
    Given a WP install

    When I run `wp option update blogname Before`
    And I try `wp undo enable`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp option update blogname After`
    Then STDOUT should be:
      """
      Success: Updated 'blogname' option.
      """
    And STDERR should be empty

    When I run `wp db query "SELECT command, status, partial_reasons, excluded_count FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      option update blogname After	ready	NULL	0
      """

    When I run `wp db query "SELECT r.table_name, r.operation, r.before_data IS NOT NULL, r.after_hash IS NOT NULL FROM wp_undo_rows r JOIN wp_undo_entries e ON e.id = r.entry_id" --skip-column-names`
    Then STDOUT should be:
      """
      wp_options	U	1	1
      """

  Scenario: wp undo disable --yes and wp undo enable are not recorded
    Given a WP install

    When I try `wp undo enable`
    And I run `wp undo disable --yes`
    And I try `wp undo enable`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

  Scenario: WP_CLI_UNDO=0 in the environment or in wp-cli.yml skips recording
    Given a WP install

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp option update blogname Skipped`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    Given a wp-cli.yml file:
      """
      env:
        WP_CLI_UNDO: 0
      """

    When I run `wp option update blogname SkippedByConfig`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `env WP_CLI_UNDO=1 wp option update blogname RecordedDespiteConfig`
    And I run `wp db query "SELECT command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      option update blogname RecordedDespiteConfig
      """

  Scenario: The Recorded line is printed on a terminal, hidden by --quiet and left out when STDOUT is piped
    Given a WP install

    When I try `wp undo enable`
    And I run `env SHELL_PIPE=0 wp option update blogname OnTerminal --no-color`
    Then STDOUT should be:
      """
      Success: Updated 'blogname' option.
      Recorded as undo entry 1.
      """

    When I run `env SHELL_PIPE=0 wp option update blogname Quiet --quiet --no-color`
    Then STDOUT should be empty

    When I run `wp option update blogname Piped`
    Then STDOUT should be:
      """
      Success: Updated 'blogname' option.
      """

    When I run `env SHELL_PIPE=0 wp option get blogname --no-color`
    Then STDOUT should be:
      """
      Piped
      """

    When I run `wp db query "SELECT id, command FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	option update blogname OnTerminal
      2	option update blogname Quiet
      3	option update blogname Piped
      """

  # WordPress 6.9 and newer run WP-Cron on shutdown, which sets the doing_cron
  # transient. The test install turns WP-Cron off, so it is turned on here,
  # and the HTTP request that spawns cron is answered locally.
  Scenario: A read-only command whose only write is the doing_cron transient creates no entry and prints nothing
    Given a WP install
    And a wp-content/mu-plugins/no-cron-request.php file:
      """
      <?php
      add_filter(
        'pre_http_request',
        function () {
          return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
        }
      );
      """

    When I try `wp undo enable`
    And I run `wp db query "DELETE FROM wp_options WHERE option_name = '_transient_doing_cron'"`
    And I run `env SHELL_PIPE=0 wp --exec="define( 'DISABLE_WP_CRON', false );" option get siteurl`
    Then STDOUT should be:
      """
      https://example.com
      """
    And STDERR should be empty

    When I run `wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name = '_transient_doing_cron'" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

  Scenario: A value of 1 stored by hand on a multisite network prints a warning on every command and records nothing
    Given a WP multisite install

    When I run `wp db query "INSERT INTO wp_sitemeta (site_id, meta_key, meta_value) VALUES (1, 'undo_command_enabled', '1')"`
    And I try `wp option update blogname Network`
    Then the return code should be 0
    And STDERR should be:
      """
      Warning: wp undo does not support multisite yet. This command is not recorded.
      """

    When I try `wp option get blogname`
    Then STDERR should be:
      """
      Warning: wp undo does not support multisite yet. This command is not recorded.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty

  Scenario: A missing journal table prints a warning, records nothing and is not created
    Given a WP install

    When I try `wp undo enable`
    And I run `wp db query "DROP TABLE wp_undo_rows"`
    And I try `wp option update blogname Missing`
    Then the return code should be 0
    And STDOUT should be:
      """
      Success: Updated 'blogname' option.
      """
    And STDERR should be:
      """
      Warning: Recording is on, but the journal table wp_undo_rows is missing. This command is not recorded. Run 'wp undo enable' to recreate it.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be:
      """
      wp_undo_entries
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """
