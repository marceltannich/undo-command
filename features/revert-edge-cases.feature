Feature: wp undo revert under interruption, lost connections, locks and server differences

  # Each scenario works on its own table, so that the writes WordPress makes
  # on every run (transients, cron) cannot hide a change. The mu-plugins act
  # only when their environment variable is set, so the commands that build
  # the state and check it afterwards run normally.
  Background:
    Given a WP install
    And I try `wp undo enable`
    And a wp-content/mu-plugins/undo-test-faults.php file:
      """
      <?php
      // Matches the restore's statements by a piece of their text, after every
      // other filter, and acts before wpdb sends the statement.
      add_filter(
        'query',
        function ( $query ) {
          global $wpdb;
          static $done = array();

          $kill_at = getenv( 'UNDO_TEST_KILL_AT' );
          if ( $kill_at && false !== strpos( $query, $kill_at ) ) {
            // The process dies as on a power cut or an OOM kill: no shutdown, no ROLLBACK.
            posix_kill( getmypid(), SIGKILL );
          }

          $drop_at = getenv( 'UNDO_TEST_DROP_AT' );
          if ( $drop_at && empty( $done['drop'] ) && false !== strpos( $query, $drop_at ) ) {
            $done['drop'] = true;
            list( $host, $port ) = array_pad( explode( ':', DB_HOST, 2 ), 2, '3306' );
            $other = mysqli_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
            mysqli_query( $other, 'KILL CONNECTION ' . (int) mysqli_thread_id( $wpdb->dbh ) );
            mysqli_close( $other );
            usleep( 200000 );
          }

          $lock_at = getenv( 'UNDO_TEST_LOCK_AT' );
          if ( $lock_at && empty( $done['lock'] ) && false !== strpos( $query, $lock_at ) ) {
            $done['lock'] = true;
            list( $host, $port ) = array_pad( explode( ':', DB_HOST, 2 ), 2, '3306' );
            // Held until the process ends: another client that keeps a row locked.
            $GLOBALS['undo_test_locker'] = mysqli_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
            mysqli_query( $GLOBALS['undo_test_locker'], 'START TRANSACTION' );
            mysqli_query( $GLOBALS['undo_test_locker'], 'SELECT * FROM wp_undo_example WHERE id = 1 FOR UPDATE' );
            mysqli_query( $wpdb->dbh, 'SET SESSION innodb_lock_wait_timeout = 1' );
          }
          return $query;
        },
        PHP_INT_MAX
      );
      """
    And I run `wp db query "CREATE TABLE wp_undo_example (id int unsigned NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)) ENGINE=InnoDB"`
    And I run `wp db query "INSERT INTO wp_undo_example VALUES (1, 'a'), (2, 'b'), (3, 'c')"`

  Scenario Outline: A revert killed inside its transaction leaves the entry ready and the table unchanged
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"x\" WHERE id = 1" ); $wpdb->query( "DELETE FROM wp_undo_example WHERE id = 2" ); $wpdb->query( "INSERT INTO wp_undo_example (id, v) VALUES (4, \"d\")" );'`
    And I run `wp db query "CHECKSUM TABLE wp_undo_example" --skip-column-names`
    Then save STDOUT as {CHECKSUM_AFTER_COMMAND}

    When I try `env UNDO_TEST_KILL_AT='<statement>' wp undo last --yes`
    Then STDOUT should not contain:
      """
      Success
      """

    When I run `wp db query "CHECKSUM TABLE wp_undo_example" --skip-column-names`
    Then STDOUT should be:
      """
      {CHECKSUM_AFTER_COMMAND}
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    When I run `wp undo last --yes`
    And I run `wp db query "SELECT id, v FROM wp_undo_example ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	a
      2	b
      3	c
      """

    Examples:
      | statement            |
      | DELETE FROM          |
      | USING utf8mb4))      |
      | USING utf8mb4) WHERE |
      | SET status           |
      | COMMIT               |

  Scenario Outline: A connection lost inside the transaction stops the revert with exit code 1 and changes nothing
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"x\" WHERE id = 1" ); $wpdb->query( "DELETE FROM wp_undo_example WHERE id = 2" );'`
    And I run `wp db query "CHECKSUM TABLE wp_undo_example" --skip-column-names`
    Then save STDOUT as {CHECKSUM_AFTER_COMMAND}

    When I try `env UNDO_TEST_DROP_AT='<statement>' wp undo last --yes`
    Then the return code should be 1
    And STDOUT should not contain:
      """
      Success
      """

    When I run `wp db query "CHECKSUM TABLE wp_undo_example" --skip-column-names`
    Then STDOUT should be:
      """
      {CHECKSUM_AFTER_COMMAND}
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    Examples:
      | statement            |
      | START TRANSACTION    |
      | FOR UPDATE           |
      | USING utf8mb4))      |
      | USING utf8mb4) WHERE |
      | SET status           |
      | COMMIT               |

  Scenario: A row locked by another client makes the locking read time out, and nothing is changed
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"x\" WHERE id = 1" );'`
    And I try `env UNDO_TEST_LOCK_AT='START TRANSACTION' wp undo last --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      Nothing was changed.
      """

    When I run `wp db query "SELECT v FROM wp_undo_example WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      x
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

  # Exit code 0 is documented as "Restored" (docs/commands.md). A script that
  # runs wp undo last without --yes and without a terminal gets the prompt,
  # no answer, nothing restored, and exit code 0: it cannot tell this apart
  # from a successful undo.
  Scenario: A declined prompt and a prompt without a terminal do not exit with the code of a restore
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"x\" WHERE id = 1" );'`
    And I try `wp undo last < /dev/null`
    Then STDOUT should contain:
      """
      Undo this command? [y/n]
      """
    And the return code should not be 0

    When I try `echo n | wp undo last`
    Then the return code should not be 0

    When I run `wp db query "SELECT v FROM wp_undo_example WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      x
      """

  # A table dumped by mysqldump keeps a row with the AUTO_INCREMENT key 0
  # (the dump sets NO_AUTO_VALUE_ON_ZERO). The restore's INSERT of that row
  # without the mode gives it a new key instead, so the verification fails
  # and the undo of a supported, recorded delete is impossible.
  Scenario: A deleted row whose AUTO_INCREMENT key is 0 is put back with key 0
    When I run `wp db query "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'; CREATE TABLE wp_undo_zero (id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(20) NOT NULL DEFAULT '', PRIMARY KEY (id)) ENGINE=InnoDB; INSERT INTO wp_undo_zero VALUES (0, 'zero'), (1, 'one');"`
    And I run `wp eval 'global $wpdb; $wpdb->query( "DELETE FROM wp_undo_zero WHERE id = 0" );'`
    And I run `wp db query "SELECT status FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    When I try `wp undo last --yes`
    Then the return code should be 0

    When I run `wp db query "SELECT id, v FROM wp_undo_zero ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      0	zero
      1	one
      """

  # Order of checks step 2 names a later entry to undo first. A partial
  # entry can never be undone, so the advice sends the user in a circle.
  Scenario: A later partial entry on the same row is not named as one to undo first
    When I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"first\" WHERE id = 1" );'`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_example SET v = \"second\" WHERE id = 1" ); $wpdb->query( "UPDATE wp_undo_example SET v = \"limited\" WHERE id = 3 LIMIT 1" );'`
    And I run `wp db query "SELECT id, status FROM wp_undo_entries ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	ready
      2	partial
      """

    When I try `wp undo revert 1 --yes`
    Then the return code should be 2
    And STDERR should not contain:
      """
      Undo entry 2 first
      """

  @require-mariadb
  Scenario: MariaDB EMPTY_STRING_IS_NULL: the undo is refused before anything is written
    Given a wp-content/mu-plugins/undo-test-empty-string-is-null.php file:
      """
      <?php
      if ( getenv( 'UNDO_TEST_ESIN' ) ) {
        global $wpdb;
        $wpdb->query( "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',EMPTY_STRING_IS_NULL')" );
      }
      """
    When I run `env WP_CLI_UNDO=0 wp post meta add 1 undo_empty ''`
    And I run `env UNDO_TEST_ESIN=1 wp post meta delete 1 undo_empty`
    And I run `wp db query "SELECT status FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    When I try `env UNDO_TEST_ESIN=1 wp undo last --yes`
    Then the return code should be 1
    And STDERR should contain:
      """
      EMPTY_STRING_IS_NULL
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key = 'undo_empty'" --skip-column-names`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

  @require-mariadb
  Scenario: MariaDB system-versioned table: the current rows are put back
    When I run `wp db query "CREATE TABLE wp_undo_versioned (id int unsigned NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)) ENGINE=InnoDB WITH SYSTEM VERSIONING"`
    And I run `wp db query "INSERT INTO wp_undo_versioned VALUES (1, 'a'), (2, 'b')"`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_versioned SET v = \"x\" WHERE id = 1" ); $wpdb->query( "DELETE FROM wp_undo_versioned WHERE id = 2" ); $wpdb->query( "INSERT INTO wp_undo_versioned (id, v) VALUES (3, \"c\")" );'`
    And I run `wp db query "SELECT status FROM wp_undo_entries ORDER BY id DESC LIMIT 1" --skip-column-names`
    Then STDOUT should be:
      """
      ready
      """

    When I run `wp undo last --yes`
    And I run `wp db query "SELECT id, v FROM wp_undo_versioned ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1	a
      2	b
      """

  @require-mariadb
  Scenario: MariaDB Aria table: the undo is refused with exit code 1 and nothing is changed
    When I run `wp db query "CREATE TABLE wp_undo_aria (id int unsigned NOT NULL, v varchar(20) NULL, PRIMARY KEY (id)) ENGINE=Aria"`
    And I run `wp db query "INSERT INTO wp_undo_aria VALUES (1, 'a')"`
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE wp_undo_aria SET v = \"x\" WHERE id = 1" );'`
    And I try `wp undo last --yes`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Table wp_undo_aria cannot be restored: it uses the storage engine Aria; only InnoDB tables are restored, because only they can roll back. Nothing was changed.
      """

    When I run `wp db query "SELECT v FROM wp_undo_aria WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      x
      """
