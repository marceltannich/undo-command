Feature: Scripts run with wp eval and wp eval-file are recorded

  Scenario: wp eval is recorded and its code is stored as eval ***
    Given a WP install

    When I try `wp undo enable`
    And I run `wp eval 'update_option( "blogname", "secret-key-in-code" );'`
    And I run `wp db query "SELECT command, status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      eval ***	ready	NULL
      """

  Scenario: wp eval-file is recorded, although it loads WordPress itself
    Given a WP install
    And a script.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'From a script' WHERE option_name = 'blogname'" );
      """

    When I try `wp undo enable`
    And I run `wp eval-file script.php`
    And I run `wp db query "SELECT command, status FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      eval-file script.php	ready
      """

  Scenario: A password in an associative argument is stored masked
    Given a WP install

    When I try `wp undo enable`
    And I run `wp user create bob bob@example.com --user_pass=correct-horse-battery --porcelain`
    And I run `wp db query "SELECT command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      user create bob bob@example.com --user_pass=*** --porcelain
      """

  Scenario: An argument that the command's synopsis marks sensitive is stored masked
    Given a WP install
    And a wp-content/mu-plugins/undo-test-code-command.php file:
      """
      <?php
      if ( defined( 'WP_CLI' ) && WP_CLI ) {
        class Undo_Test_Code_Command {
          /**
           * Stores a label.
           *
           * ## OPTIONS
           *
           * <label>
           * : A label.
           *
           * [--code=<code>]
           * : A one-time code.
           * ---
           * sensitive: true
           * ---
           *
           * [--note=<note>]
           * : A note.
           */
          public function __invoke( $args, $assoc_args ) {
            update_option( 'blogdescription', $args[0] );
            WP_CLI::success( 'Stored.' );
          }
        }
        WP_CLI::add_command( 'undo-test-code', 'Undo_Test_Code_Command' );
      }
      """

    When I try `wp undo enable`
    And I run `wp undo-test-code Example --code=4242-qa --note=visible`
    Then STDOUT should contain:
      """
      Success: Stored.
      """

    When I run `wp db query "SELECT command FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      undo-test-code Example --code=*** --note=visible
      """

  Scenario: wp eval that adds an option is recorded with the inserted row
    Given a WP install

    When I try `wp undo enable`
    And I run `wp eval 'add_option( "undo_example_added", "value", "", false );'`
    And I run `wp db query "SELECT e.command, e.status, IFNULL(e.partial_reasons, 'none'), e.row_count, r.operation, r.before_data IS NULL, r.after_hash IS NOT NULL FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id" --skip-column-names`
    Then STDOUT should be:
      """
      eval ***	ready	none	1	I	1	1
      """
