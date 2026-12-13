Feature: Inserts and upserts of plugin tables are recorded only when the key is known exactly

  Background:
    Given a WP install
    And I run `wp db query "CREATE TABLE wp_woocommerce_sessions (session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, session_key CHAR(32) NOT NULL, session_value LONGTEXT NOT NULL, session_expiry BIGINT UNSIGNED NOT NULL, PRIMARY KEY (session_id), UNIQUE KEY session_key (session_key)) DEFAULT CHARSET=utf8mb4"`
    And I run `wp db query "CREATE TABLE wp_undo_test_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NOT NULL, note VARCHAR(100) NOT NULL, PRIMARY KEY (id), UNIQUE KEY order_note (order_id, note)) DEFAULT CHARSET=utf8mb4"`
    And I run `wp db query "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('existing', 'old', 1)"`
    And I run `wp db query "INSERT INTO wp_undo_test_log (order_id, note) VALUES (7, 'existing')"`
    And I try `wp undo enable`

  # WooCommerce writes its sessions with this upsert. The unique key is CHAR,
  # which the upsert read does not accept (design.md "Upserts").
  Scenario: The WooCommerce session upsert on a CHAR unique key is partial and changes the session as without the package
    When I run `wp eval 'global $wpdb; $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}woocommerce_sessions (session_key, session_value, session_expiry) VALUES (%s, %s, %d) ON DUPLICATE KEY UPDATE session_value = VALUES(session_value), session_expiry = VALUES(session_expiry)", "existing", "new", 2 ) );'`
    And I run `wp db query "SELECT session_value FROM wp_woocommerce_sessions WHERE session_key = 'existing'" --skip-column-names`
    Then STDOUT should be:
      """
      new
      """
    When I run `wp db query "SELECT status, partial_reasons, row_count FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["unsupported_statement"]	0
      """

  Scenario: An upsert on an integer and VARCHAR unique key that updates is ready with the row as it was
    When I run `wp eval 'global $wpdb; $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_test_log (order_id, note) VALUES (7, \"EXISTING\") ON DUPLICATE KEY UPDATE note = VALUES(note)" );'`
    And I run `wp db query "SELECT id, note FROM wp_undo_test_log" --skip-column-names`
    Then STDOUT should be:
      """
      1	EXISTING
      """
    When I run `wp db query "SELECT e.status, IFNULL(e.partial_reasons, 'none'), r.pk_json, r.operation, r.after_hash IS NOT NULL FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id" --skip-column-names`
    Then STDOUT should be:
      """
      ready	none	{"id":"1"}	U	1
      """

  Scenario: A plain insert into a plugin table with a generated key is ready with the new key
    When I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->prefix . "undo_test_log", array( "order_id" => 8, "note" => "created" ) ); echo $wpdb->insert_id;'`
    Then save STDOUT as {NEW_ID}
    When I run `wp db query "SELECT e.status, IFNULL(e.partial_reasons, 'none'), r.pk_json, r.operation, r.before_data IS NULL FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id" --skip-column-names`
    Then STDOUT should be:
      """
      ready	none	{"id":"{NEW_ID}"}	I	1
      """

  Scenario: INSERT IGNORE that hits a duplicate is partial and leaves the row as it was
    When I run `wp eval 'global $wpdb; $wpdb->query( "INSERT IGNORE INTO {$wpdb->prefix}undo_test_log (id, order_id, note) VALUES (1, 9, \"ignored\")" ); $wpdb->query( "INSERT IGNORE INTO {$wpdb->prefix}undo_test_log (order_id, note) VALUES (9, \"inserted\")" );'`
    And I run `wp db query "SELECT order_id, note FROM wp_undo_test_log ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      7	existing
      9	inserted
      """
    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["unsupported_statement"]
      """

  @require-mariadb
  Scenario: MariaDB's INSERT ... RETURNING is partial
    When I run `wp eval 'global $wpdb; $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_test_log (order_id, note) VALUES (10, \"returned\") RETURNING id" );'`
    And I run `wp db query "SELECT COUNT(*) FROM wp_undo_test_log WHERE note = 'returned'" --skip-column-names`
    Then STDOUT should be:
      """
      1
      """
    When I run `wp db query "SELECT status, partial_reasons FROM wp_undo_entries" --skip-column-names`
    Then STDOUT should be:
      """
      partial	["unsupported_statement"]
      """

  # On a system-versioned table MariaDB reports 3 affected rows for an
  # upsert that updates (the history row counts), so the result check
  # cannot tell it from a race: partial, the safe direction. An insert is
  # recorded with its key.
  @require-mariadb
  Scenario: Inserts into a MariaDB system-versioned table are ready, upserts that update are partial
    When I run `wp db query "CREATE TABLE wp_undo_versioned (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL, value VARCHAR(20), UNIQUE KEY (name)) DEFAULT CHARSET=utf8mb4 WITH SYSTEM VERSIONING"`
    And I run `wp db query "INSERT INTO wp_undo_versioned (name, value) VALUES ('first', 'old')"`
    And I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->prefix . "undo_versioned", array( "name" => "second", "value" => "new" ) ); echo $wpdb->insert_id;'`
    Then save STDOUT as {NEW_ID}
    When I run `wp eval 'global $wpdb; $wpdb->query( "INSERT INTO {$wpdb->prefix}undo_versioned (name, value) VALUES (\"first\", \"changed\") ON DUPLICATE KEY UPDATE value = VALUES(value)" );'`
    And I run `wp db query "SELECT e.status, IFNULL(e.partial_reasons, 'none'), r.pk_json, r.operation FROM wp_undo_entries e JOIN wp_undo_rows r ON r.entry_id = e.id ORDER BY e.id" --skip-column-names`
    Then STDOUT should be:
      """
      ready	none	{"id":"{NEW_ID}"}	I
      partial	["rows_mismatch"]	{"id":"1"}	U
      """
