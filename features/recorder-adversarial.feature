Feature: The recorder under attack: transactions it does not see, arguments it cannot store, secrets it must not keep

  # With autocommit off, every statement after a COMMIT starts a new
  # transaction. The recorder clears its flag at the COMMIT, so its closing
  # write lands in a transaction that nobody commits and is lost when the
  # connection closes. The user's committed update stays.
  Scenario: SET autocommit = 0, a COMMIT and one more write leave a closed entry
    Given a WP install
    And a autocommit-commit.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'SET autocommit = 0' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Committed' WHERE option_name = 'blogname'" );
      $wpdb->query( 'COMMIT' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Not committed' WHERE option_name = 'blogdescription'" );
      """

    When I try `wp undo enable`
    And I run `wp eval-file autocommit-commit.php`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Committed
      """

    When I run `wp db query "SELECT status, partial_reasons, finished_at IS NOT NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction","unsupported_statement"]	1
      """

  Scenario: SET autocommit = 0, a COMMIT, more writes and a ROLLBACK keep the entry of the committed write
    Given a WP install
    And a autocommit-rollback.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'SET autocommit = 0' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Committed' WHERE option_name = 'blogname'" );
      $wpdb->query( 'COMMIT' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Rolled back' WHERE option_name = 'blogdescription' LIMIT 1" );
      $wpdb->query( 'ROLLBACK' );
      """

    When I try `wp undo enable`
    And I run `wp eval-file autocommit-rollback.php`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Committed
      """

    When I run `wp db query "SELECT status, partial_reasons, finished_at IS NOT NULL FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["transaction","unsupported_statement","limit"]	1
      """

  # An argument that is not valid UTF-8 (a Latin-1 terminal, binary data)
  # is stored as typed. wpdb refuses invalid text for the utf8mb4 command
  # column when the write that creates the entry is sent with
  # $wpdb->query() (wpdb::update() turns that check off, and the package's
  # query inherits it), so the entry row is never written, while the
  # command's own write succeeds.
  Scenario: An argument that is not valid UTF-8 does not cost the command its entry
    Given a WP install
    And a write-argument.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'blogname'", bin2hex( $args[0] ) ) );
      """

    When I try `wp undo enable`
    And I try `wp eval-file write-argument.php caf$(printf '\351')`
    Then the return code should be 0
    And STDERR should not contain:
      """
      could not record
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      636166e9
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries WHERE status = 'partial'" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

  Scenario: No part of a URL password with an at sign reaches the journal
    Given a WP install

    When I try `wp undo enable`
    And I run `wp option update undo_qa_mirror 'mysql://wp:p@ssw0rd-QA@db.example.com/wp'`
    And I run `wp db query "SELECT command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should contain:
      """
      option update undo_qa_mirror
      """
    And STDOUT should not contain:
      """
      ssw0rd-QA
      """

  # WP-CLI reads `--user_pass s3cret` as the flag --user_pass and a
  # positional argument. WP-CLI warns, and the other fields are still written.
  Scenario: A secret flag typed without an equals sign does not leave its value in the journal
    Given a WP install

    When I try `wp undo enable`
    And I try `wp user update 1 --display_name=QA --user_pass s3cret-QA-4242`
    And I run `wp db query "SELECT command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should contain:
      """
      user update 1
      """
    And STDOUT should not contain:
      """
      s3cret-QA-4242
      """

  Scenario: --debug=undo prints no value on any decision path
    Given a WP install
    And a secrets.php file:
      """
      <?php
      global $wpdb;
      set_transient( 'undo_qa', 'transient-secret-4242' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'limit-secret-4242' WHERE option_name = 'blogdescription' LIMIT 1" );
      $wpdb->query( 'START TRANSACTION' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'transaction-secret-4242' WHERE option_name = 'blogname'" );
      $wpdb->query( 'COMMIT' );
      $wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('undo_qa_insert', 'insert-secret-4242', 'off')" );
      $wpdb->query( "SET @undo_qa = 'session-secret-4242'" );
      $wpdb->query( "SET SESSION sql_mode = 'ANSI_QUOTES'" );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'mode-secret-4242' WHERE option_name = 'blogname'" );
      $wpdb->query( "SELECT 'read-secret-4242'" );
      """

    When I try `wp undo enable`
    And I try `wp eval-file secrets.php --debug=undo`
    Then the return code should be 0
    And STDERR should contain:
      """
      partial (sql_mode)
      """
    And STDERR should contain:
      """
      excluded (transient)
      """
    And STDERR should not contain:
      """
      secret-4242
      """
    And STDERR should not contain:
      """
      undo_qa
      """

  Scenario: A read-only command prints and exits exactly as with WP_CLI_UNDO=0
    Given a WP install

    When I try `wp undo enable`
    And I run `sh -c 'WP_CLI_UNDO=0 wp option get blogname 2>&1; echo "exit $?"'`
    Then save STDOUT as {WITHOUT_RECORDING}

    When I run `sh -c 'wp option get blogname 2>&1; echo "exit $?"'`
    Then STDOUT should be:
      """
      {WITHOUT_RECORDING}
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

  # The closer moves itself to the end of the shutdown queue once. A shutdown
  # function registered while the queue runs (here from WordPress's shutdown
  # action) comes after it, and its write is neither recorded nor counted.
  Scenario: A write in a shutdown function registered during shutdown does not go unrecorded
    Given a WP install
    And a wp-content/mu-plugins/late-shutdown-write.php file:
      """
      <?php
      add_action(
        'shutdown',
        function () {
          if ( 'Late' !== getenv( 'UNDO_QA_LATE_WRITE' ) ) {
            return;
          }
          register_shutdown_function(
            function () {
              global $wpdb;
              $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Late' WHERE option_name = 'blogname'" );
            }
          );
        }
      );
      """

    When I try `wp undo enable`
    And I run `env UNDO_QA_LATE_WRITE=Late wp option get siteurl`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Late
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """

  # Regression: a shutdown function registered during shutdown runs after
  # the closer. When it commits, the command's work must be committed, as it
  # is without the package.
  Scenario: The closer's ROLLBACK does not take away work that a later shutdown function commits
    Given a WP install
    And a wp-content/mu-plugins/late-commit.php file:
      """
      <?php
      add_action(
        'shutdown',
        function () {
          if ( 'Commit' !== getenv( 'UNDO_QA_LATE_COMMIT' ) ) {
            return;
          }
          register_shutdown_function(
            function () {
              global $wpdb;
              $wpdb->query( 'COMMIT' );
            }
          );
        }
      );
      """
    And a open-transaction.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'SET autocommit = 0' );
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Kept' WHERE option_name = 'blogname'" );
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 UNDO_QA_LATE_COMMIT=Commit wp eval-file open-transaction.php`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Kept
      """

    When I run `wp option update blogname Before`
    And I run `env UNDO_QA_LATE_COMMIT=Commit wp eval-file open-transaction.php`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Kept
      """
