Feature: Every recorded command gets one entry that is closed however the command ends

  # Each ending runs twice: once with WP_CLI_UNDO=0 and once recorded. Both
  # exit codes are printed by the same shell, so the comparison holds on
  # every WP-CLI version, although the codes themselves differ between
  # WP-CLI 2 and 3 for an uncaught exception and for memory exhaustion.
  # After a fatal error WordPress's handler usually turns the exit code into 1.
  # Behat runs without a terminal, so WP-CLI 3 asks nothing after a fatal error.
  Scenario Outline: The entry is closed and the exit code is unchanged when a command ends with <ending>
    Given a WP install
    And a ending.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Changed' WHERE option_name = 'blogname'" );
      <code>
      """

    When I try `wp undo enable`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file ending.php >/dev/null 2>&1; echo $?'`
    Then STDOUT should match /^<exit_code>\n$/
    And save STDOUT as {EXIT_CODE_WITHOUT_RECORDING}

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `sh -c 'wp eval-file ending.php >/dev/null 2>&1; echo $?'`
    Then STDOUT should be:
      """
      {EXIT_CODE_WITHOUT_RECORDING}
      """

    When I run `wp db query "SELECT command, status, partial_reasons, finished_at IS NOT NULL, finished_at >= started_at FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      eval-file ending.php	ready	NULL	1	1
      """

    Examples:
      | ending                      | code                                                                                                                         | exit_code |
      | a normal end                | echo 'Done.';                                                                                                                | 0         |
      | WP_CLI::error() halfway     | WP_CLI::error( 'Stopped halfway.' ); echo 'Not reached.';                                                                    | 1         |
      | exit(3)                     | exit( 3 );                                                                                                                   | 3         |
      | WP_CLI::halt(4)             | WP_CLI::halt( 4 );                                                                                                           | 4         |
      | wp_die()                    | wp_die( 'Stopped by wp_die.' );                                                                                              | 1         |
      | an undefined function       | undo_command_no_such_function();                                                                                             | (1\|255)  |
      | an uncaught exception       | throw new RuntimeException( 'Uncaught.' );                                                                                   | (1\|255)  |

    # PHP 7.4 as packaged by Ondřej Surý (Ubuntu and Debian, and setup-php in CI) runs no shutdown
    # function, destructor or output buffer callback after memory runs out, so nothing can close the
    # entry there; docs/limitations.md lists it. The official PHP 7.4 build and PHP 8.3 run them.
    @require-php-8.0
    Examples:
      | ending                      | code                                                                                                                         | exit_code |
      | memory exhaustion           | ini_set( 'memory_limit', '64M' ); $blocks = array(); while ( true ) { $blocks[] = str_repeat( 'x', 1048576 ); }            | (1\|255)  |

  Scenario: A write in WordPress's shutdown action is recorded in the entry of the command
    Given a WP install
    And a wp-content/mu-plugins/write-on-shutdown.php file:
      """
      <?php
      add_action(
        'shutdown',
        function () {
          if ( 'Shutdown' !== getenv( 'UNDO_TEST_WRITE_ON_SHUTDOWN' ) ) {
            return;
          }
          global $wpdb;
          $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Shutdown' WHERE option_name = 'blogname'" );
        }
      );
      """

    When I try `wp undo enable`
    And I run `env UNDO_TEST_WRITE_ON_SHUTDOWN=Shutdown wp option get siteurl`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Shutdown
      """

    When I run `wp db query "SELECT command, status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      option get siteurl	ready	NULL
      """

  Scenario: A PHP fatal error inside an open transaction leaves a closed entry and the rolled back write
    Given a WP install
    And a fatal-in-transaction.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'START TRANSACTION' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Inside' WHERE option_name = 'blogname'" );
      undo_command_no_such_function();
      """

    When I try `wp undo enable`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file fatal-in-transaction.php >/dev/null 2>&1; echo $?'`
    Then save STDOUT as {EXIT_CODE_WITHOUT_RECORDING}

    When I run `sh -c 'wp eval-file fatal-in-transaction.php >/dev/null 2>&1; echo $?'`
    Then STDOUT should be:
      """
      {EXIT_CODE_WITHOUT_RECORDING}
      """

    When I run `wp option get blogname`
    Then STDOUT should not contain:
      """
      Inside
      """

    When I run `wp db query "SELECT status, partial_reasons, finished_at IS NOT NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction"]	1
      """

  Scenario: SET autocommit = 0 without a COMMIT leaves a closed entry and the rolled back write
    Given a WP install
    And a autocommit-off.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'SET autocommit = 0' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Inside' WHERE option_name = 'blogname'" );
      """

    When I try `wp undo enable`
    And I run `wp eval-file autocommit-off.php`
    And I run `wp option get blogname`
    Then STDOUT should not contain:
      """
      Inside
      """

    When I run `wp db query "SELECT status, partial_reasons, finished_at IS NOT NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction"]	1
      """

  Scenario: A nested runcommand without a new process stays in the entry of the outer command
    Given a WP install
    And a nested.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Outer' WHERE option_name = 'blogname'" );
      WP_CLI::runcommand( 'option update blogdescription Nested', array( 'launch' => false ) );
      """

    When I try `wp undo enable`
    And I run `wp eval-file nested.php`
    Then STDOUT should contain:
      """
      Success: Updated 'blogdescription' option.
      """

    When I run `wp db query "SELECT command, status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      eval-file nested.php	ready
      """

  Scenario: wp db query on its own loads no WordPress and creates no entry
    Given a WP install

    When I try `wp undo enable`
    And I run `wp db query "UPDATE wp_options SET option_value = 'By db query' WHERE option_name = 'blogname'"`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

  Scenario: A command killed with SIGTERM after its first write leaves an entry with status recording
    Given a WP install
    And a killed.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Before the signal' WHERE option_name = 'blogname'" );
      // 15 is SIGTERM; the constant needs the pcntl extension.
      posix_kill( getmypid(), 15 );
      sleep( 10 );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Never reached' WHERE option_name = 'blogname'" );
      """

    When I try `wp undo enable`
    And I try `wp eval-file killed.php`
    Then the return code should not be 0

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Before the signal
      """

    When I run `wp db query "SELECT status, partial_reasons, finished_at IS NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      recording	NULL	1
      """

  # The other shutdown order: a shutdown function registered while the
  # command runs comes before the closer's second turn and is recorded
  # normally. One registered during shutdown comes after it; see
  # recorder-edge-cases.feature.
  Scenario: A write in a shutdown function registered while the command runs is recorded before the entry closes
    Given a WP install
    And a register-shutdown.php file:
      """
      <?php
      register_shutdown_function(
        function () {
          global $wpdb;
          $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Early' WHERE option_name = 'blogname' LIMIT 1" );
        }
      );
      """

    When I try `wp undo enable`
    And I run `wp eval-file register-shutdown.php`
    Then STDERR should be empty

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Early
      """

    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["limit"]
      """

  # wp db clean loads WordPress, so recording starts, marks the entry with
  # bypass_command, and then the client drops every table of the site,
  # the journal included.
  Scenario: wp db clean on its own exits as without recording and names the missing journal table
    Given a WP install

    When I try `wp undo enable`
    And I run `sh -c 'WP_CLI_UNDO=0 wp db clean --yes >/dev/null 2>&1; echo $?'`
    Then save STDOUT as {EXIT_CODE_WITHOUT_RECORDING}

    When I run `wp core install --url=https://example.com --title=Example --admin_user=admin --admin_password=example --admin_email=admin@example.com --skip-email`
    And I try `wp undo enable`
    # STDERR goes to STDOUT, STDOUT is discarded, and the exit code follows.
    And I run `sh -c 'wp db clean --yes 2>&1 >/dev/null; echo "exit $?"'`
    Then STDOUT should contain:
      """
      Warning: Recording is on, but the journal table wp_undo_entries is missing. This command is not recorded. Run 'wp undo enable' to recreate it.
      """
    And STDOUT should contain:
      """
      exit {EXIT_CODE_WITHOUT_RECORDING}
      """
    And STDOUT should not contain:
      """
      The entry is marked partial.
      """

    When I run `wp db query "SHOW TABLES LIKE 'wp_undo%'" --skip-column-names`
    Then STDOUT should be empty
