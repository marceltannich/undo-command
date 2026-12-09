Feature: Before-image reads stay within PHP's memory limit whatever the rows hold

  # The command changes one small column. Without the package it reads
  # nothing and needs little memory. A before-image read must never take the
  # process past PHP's memory limit: the guard stops recording instead, and
  # the command exits as with WP_CLI_UNDO=0.

  # One row of 8,000,000 bytes, every byte a control character, as binary
  # data or serialized objects with protected properties hold them in a text
  # column. Its size on the server is under the fetch budget of 8 MB, but
  # each byte becomes six in JSON.
  Scenario: An update of one row of control characters exits as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_ctrl (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longtext NULL, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4" );
      $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_ctrl (id, v) VALUES (1, REPEAT(CHAR(1), 8000000))" );
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '128M' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_ctrl SET flag = flag + 1 WHERE id = 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should not contain:
      """
      recording
      """

  # 500 rows of a table with 1,000 columns that are all NULL. Each row is
  # 4 bytes on the server, so one group of 500 rows looks like 2 KB, but
  # PHP needs about 100 bytes for every value it receives.
  Scenario: An update of 500 rows with 1,000 NULL columns exits as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $columns = array();
      for ( $column = 1; $column <= 1000; ++$column ) {
        $columns[] = "c{$column} tinyint NULL";
      }
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_many (id int NOT NULL, flag int NOT NULL DEFAULT 0, " . implode( ', ', $columns ) . ', PRIMARY KEY (id)) ENGINE=InnoDB' );
      $values = array();
      for ( $id = 1; $id <= 500; ++$id ) {
        $values[] = "({$id})";
      }
      $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_many (id) VALUES " . implode( ', ', $values ) );
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '96M' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_many SET flag = flag + 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_many" --skip-column-names`
    Then STDOUT should be:
      """
      500
      """

    When I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should not contain:
      """
      recording
      """

  # Another process writes 9,000,000 bytes into the row between the key page,
  # which estimated the row at a few bytes, and the read of the whole row.
  Scenario: A row that grows between the size estimate and the row read does not stop the command
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_grow (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longtext NULL, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4" );
      $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_grow (id, v) VALUES (1, 'small')" );
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '160M' );
      add_filter(
        'query',
        function ( $query ) use ( $wpdb ) {
          static $done = false;
          if ( ! $done && 0 === strpos( $query, 'SELECT `id`, `flag`, `v` FROM' ) ) {
            $done = true;
            list( $host, $port ) = explode( ':', DB_HOST );
            $other = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
            $other->query( "UPDATE {$wpdb->prefix}undo_grow SET v = REPEAT(CHAR(1), 9000000) WHERE id = 1" );
            $other->close();
          }
          return $query;
        },
        PHP_INT_MAX
      );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_grow SET flag = flag + 1 WHERE id = 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `wp db query "UPDATE wp_undo_grow SET v = 'small'"`
    And I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

  # With SAVEQUERIES on, wpdb keeps the text of every query, the package's
  # journal writes included. 60 rows of 1 MB of random bytes are updated.
  Scenario: An update of wide rows with SAVEQUERIES on exits as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_saved (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longblob NULL, PRIMARY KEY (id))" );
      for ( $id = 1; $id <= 60; ++$id ) {
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}undo_saved (id, v) VALUES (%d, UNHEX(%s))", $id, bin2hex( random_bytes( 1048576 ) ) ) );
      }
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '256M' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_saved SET flag = flag + 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `wp config set SAVEQUERIES true --raw`
    And I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should not contain:
      """
      recording
      """

  # A latin1 row of 7,500,000 bytes 0x80. The server stores one byte for each,
  # but the connection returns each as the three UTF-8 bytes of the euro sign,
  # so the client receives 22,500,000 bytes, more than the fetch budget.
  Scenario: An update of a latin1 row that grows when the connection converts it exits as without the package
    Given a WP install
    And a setup.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "CREATE TABLE {$wpdb->prefix}undo_latin (id int NOT NULL, flag int NOT NULL DEFAULT 0, v longtext NULL, PRIMARY KEY (id)) DEFAULT CHARSET=latin1" );
      $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_latin (id, v) VALUES (1, CONVERT(REPEAT(UNHEX('80'), 7500000) USING latin1))" );
      """
    And a touch.php file:
      """
      <?php
      global $wpdb;
      ini_set( 'memory_limit', '64M' );
      $wpdb->query( "UPDATE {$wpdb->prefix}undo_latin SET flag = flag + 1 WHERE id = 1" );
      echo 'Done.';
      """

    When I try `wp undo enable`
    And I run `env WP_CLI_UNDO=0 wp eval-file setup.php`
    And I run `wp db query "SELECT LENGTH(v) FROM wp_undo_latin" --skip-column-names`
    Then STDOUT should be:
      """
      7500000
      """

    When I run `sh -c 'WP_CLI_UNDO=0 wp eval-file touch.php 2>&1; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `sh -c 'wp eval-file touch.php 2>/dev/null; echo " $?"'`
    Then STDOUT should be:
      """
      Done. 0
      """

    When I run `wp db query "SELECT status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should not contain:
      """
      recording
      """
