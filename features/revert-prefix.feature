Feature: wp undo revert on a site with a custom table prefix

  Scenario: An update, a delete and an insert are undone on a site whose tables start with alt_
    Given an empty directory
    And WP files
    And a database
    When I run `wp config create --dbname={DB_NAME} --dbuser={DB_USER} --dbpass={DB_PASSWORD} --dbhost={DB_HOST} --dbprefix=alt_ --skip-check`
    And I run `wp core install --url=example.com --title=Prefixed --admin_user=admin --admin_email=admin@example.com --admin_password=password --skip-email`
    And I run `wp undo enable`
    And I run `wp option update blogname Changed`
    And I run `wp undo last --yes`
    And I run `wp option get blogname`
    Then STDOUT should be:
      """
      Prefixed
      """

    When I run `wp post delete 1 --force`
    And I run `wp undo last --yes`
    And I run `wp post get 1 --field=post_title`
    Then STDOUT should be:
      """
      Hello world!
      """

    When I run `wp db query "SELECT COUNT(*) FROM alt_undo_entries WHERE status = 'undone'" --skip-column-names`
    Then STDOUT should be:
      """
      2
      """
