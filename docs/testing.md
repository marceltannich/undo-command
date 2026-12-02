# Testing

A package that promises to put data back has to prove it on every change. This is the plan for tests, coding standards and CI, written before the code so that the first commit already follows it.

## Principle: round trips

The central test is always the same:

1. Build a known site state.
2. Take a checksum of every table.
3. Run a command that changes the database.
4. Run `wp undo last --yes`.
5. Take the checksums again. They must equal step 2.

Every supported command and statement shape gets at least one round-trip scenario. A scenario that passes without the undo (because the command changed nothing) is a broken test, so each scenario also asserts that the checksums differ after step 3.

Checksums come from `CHECKSUM TABLE` for a quick comparison and from a sorted row dump for a readable diff when they do not match.

## Layers

| Layer | Tool | Needs a database | Covers |
| --- | --- | --- | --- |
| Unit | PHPUnit | No | Statement classification, literal masking, `WHERE` extraction, value parsing for upserts, secret masking in command lines, size accounting |
| Integration | PHPUnit with the WordPress test suite | MySQL | Recorder against real `$wpdb` calls, journal schema, conflict detection, restore per operation |
| End to end | Behat via `wp-cli/wp-cli-tests` | MySQL | Real WP-CLI commands, round trips, prompts, exit codes, output |
| Benchmark | Plain PHP script | MySQL | Overhead on read queries and on a 100,000-row search-replace |

Behat is the standard for WP-CLI packages (`wp scaffold package` generates it), and contributors who know WP-CLI will expect it.

## Unit tests: the SQL corpus

Statement handling is the riskiest code, so it is tested against a corpus, not a handful of examples:

- `tests/corpus/statements/*.sql`: one statement per file, collected from real sources: every query `wpdb::insert()`, `update()`, `delete()` and `replace()` produce, the queries of `search-replace` in both PHP and SQL mode, queries logged from WooCommerce, ACF, Yoast and WPML during typical WP-CLI commands, and hand-written edge cases.
- `tests/corpus/statements/*.expected.json`: the expected class, table, `WHERE` clause and `SET` columns.

Edge cases that must be in the corpus from day one:

- `WHERE`, `SET`, `LIMIT` and semicolons inside string literals
- escaped quotes in both styles (`\'` and `''`)
- backtick-quoted identifiers, including ones that contain spaces
- leading comments (`/* ... */`, `-- `, `#`) and comments between keywords
- lower-case and mixed-case keywords
- `UPDATE` with `JOIN`, `DELETE` with several tables, `INSERT ... SELECT` (must be classified as not undoable)
- `LOW_PRIORITY`, `IGNORE` and `QUICK` modifiers
- multi-row `VALUES` lists
- strings containing serialized PHP data and multibyte characters

A new bug report about a statement starts as a corpus file that fails.

## Integration and end-to-end scenarios

Grouped as features, one file per group:

| Feature | Scenarios |
| --- | --- |
| `options.feature` | `option update`, `option add` (upsert), `option delete`, `option patch` on nested serialized values |
| `posts.feature` | `post create`, `post update`, `post delete --force` with meta, terms and comments attached |
| `users.feature` | `user delete --reassign`, `user update`, `user meta` |
| `terms.feature` | `term create`, `term delete`, `term update` with hierarchy |
| `search-replace.feature` | PHP mode, SQL mode, `--precise`, serialized data, `--dry-run` creates no entry |
| `eval.feature` | `eval-file` scripts using `$wpdb->query()` directly |
| `conflicts.feature` | Every row of the conflict table in design.md; nothing is restored when one row conflicts |
| `partial.feature` | Schema change, `REPLACE`, multi-row insert, table without primary key, size limit; partial entries are not restored (exit code 3) |
| `chain.feature` | Undo the undo; undoing an older entry after a newer one touched the same rows ends in a conflict |
| `enable.feature` | Nothing recorded before `wp undo enable`; recorded after it; `disable`; `WP_CLI_UNDO=0`; refuses on multisite; the "Recorded as undo entry" line, hidden with `--quiet` and when piped |
| `retention.feature` | Entries older than 30 days are pruned, `prune <id>...`, `prune --all` |
| `lifecycle.feature` | A command that ends with `WP_CLI::error()` halfway still closes its entry; `WP_CLI::runcommand()` inside a command stays in the outer entry; `@when before_wp_load` commands create no entry |

## Coding standards

- WordPress Coding Standards (`WordPress`, `WordPress-Extra`, `WordPress-Docs`) and `PHPCompatibilityWP` for PHP 7.4 and newer, configured in `phpcs.xml.dist`.
- Namespace `Tannich\Undo_Command\`, PSR-4 from `src/`, one class per file named after the class.
- Every public method has a docblock with `@since`.
- No docblocks required in tests.
- `$wpdb->prepare()` for every query with a dynamic value. The few statements that cannot use it (identifiers such as table names) go through a single, tested identifier-quoting helper, and each such line carries a `phpcs:ignore` with the reason.

## Composer scripts

| Command | What it does |
| --- | --- |
| `composer lint` | `php -l` on every PHP file |
| `composer phpcs` | Coding standards (`composer phpcbf` fixes what it can) |
| `composer phpunit` | Unit tests, no database |
| `composer integration` | PHPUnit with the WordPress test suite |
| `composer behat` | End-to-end scenarios (`composer behat -- features/options.feature` for one file) |
| `composer bench` | Prints "No benchmarks yet." and exits 0. Once the recorder exists: a benchmark that prints a table and fails if limits in `tests/bench/limits.json` are exceeded |
| `composer test` | All of the above except the benchmark |

## CI

GitHub Actions on every push and pull request:

- **lint, phpcs and actionlint** (the workflow files) on PHP 8.3.
- **phpunit** on PHP 7.4, 8.0, 8.1, 8.2, 8.3 and 8.4.
- **integration and behat** on PHP 7.4 and 8.3 with MySQL 8.0 and MariaDB 10.6, latest WordPress, plus WordPress 6.0 on PHP 7.4. More databases once 1.0.0 is out.
- **benchmark** on PHP 8.3, on pull requests only, posted as a job summary. It prints "No benchmarks yet." and has no database; MySQL 8.0 is added with the first benchmark.

All jobs must be green before a merge.

## Running the tests locally

### What the machine needs

- PHP 7.4 or newer and Composer 2.
- MySQL 8.0 or MariaDB 10.6. Docker is the quickest way:

  ```bash
  docker run -d --name undo-mysql80 -p 33080:3306 -e MYSQL_ROOT_PASSWORD=root mysql:8.0
  ```

- The `mysql` command-line client from MySQL 8.x on `PATH`. Behat uses it to drop and create its database before each scenario and to load a saved copy of the WordPress tables into it. A PHP extension is not enough.

  With the client from Homebrew's `mysql-client` formula (version 26.10.0), `source` is rejected as a disabled client command, so the second scenario that starts with `Given a WP install` fails and stops the run. Install the 8.4 client and put it first on `PATH`:

  ```bash
  brew install mysql-client@8.4
  export PATH="$(brew --prefix mysql-client@8.4)/bin:$PATH"
  ```
- `curl` and `jq`. The Behat runner uses them to look up the latest WordPress version.
- Network access. The first Behat run downloads WordPress (see below), and `composer install` fetches WordPress core and the WordPress test library for the integration suite.

### Database variables

Both database suites read the same variables. The defaults are those of `wp-cli/wp-cli-tests`.

| Variable | Default | Used by |
| --- | --- | --- |
| `WP_CLI_TEST_DBHOST` | `localhost` | Integration and Behat |
| `WP_CLI_TEST_DBUSER` | `wp_cli_test` | Integration and Behat |
| `WP_CLI_TEST_DBPASS` | `password1` | Integration and Behat |
| `WP_CLI_TEST_DBNAME` | `wp_cli_test` | Behat. Dropped and created again for every scenario |
| `WP_CLI_TEST_DBROOTUSER`, `WP_CLI_TEST_DBROOTPASS` | not set | Behat. Available to scenarios as `{DB_ROOT_USER}` and `{DB_ROOT_PASSWORD}`; no scenario uses them yet |
| `WP_TESTS_DB_NAME` | `undo_command_tests` | Integration. Created if missing, emptied by the WordPress test library on every run |
| `WP_VERSION` | `latest` | Behat. The WordPress version to download |

The two suites use different databases, so they never share tables. Do not point either of them at a database you care about.

Run one Behat suite at a time per machine, or per `TMPDIR`. Every scenario drops and recreates `WP_CLI_TEST_DBNAME`, and all runs share the WordPress install cache in the system temp directory, so a different database name alone does not keep two runs apart.

Write the host as `127.0.0.1:<port>`, not `localhost`. With `localhost`, both the `mysql` client and PHP connect through a Unix socket and never reach the port that Docker publishes.

The database user needs to create and drop databases, and full rights on the two databases above. The root user of a throwaway container has them.

### Running

```bash
export WP_CLI_TEST_DBHOST=127.0.0.1:33080
export WP_CLI_TEST_DBUSER=root
export WP_CLI_TEST_DBPASS=root
export WP_CLI_TEST_DBNAME=wp_cli_test
export WP_CLI_TEST_DBROOTUSER=root
export WP_CLI_TEST_DBROOTPASS=root
composer install
composer test
```

`composer phpunit` (unit tests), `composer lint` and `composer phpcs` need no database. `composer integration` and `composer behat` do. `composer bench` prints "No benchmarks yet." until the recorder exists.

### The first Behat run downloads WordPress

Before the first scenario, the Behat suite runs `wp cli info` and downloads WordPress (`WP_VERSION`, by default the latest release) into `wp-cli-test-core-download-cache-<version>` in the system temp directory. It does this on every run where that cache is missing, even when only scenarios that start with `Given an empty directory` run. The download itself needs no database.

The database is needed anyway: before every scenario, including those with `Given an empty directory`, `wp-cli/wp-cli-tests` runs `DROP DATABASE IF EXISTS` on `WP_CLI_TEST_DBNAME` through the `mysql` client with `WP_CLI_TEST_DBHOST`, `WP_CLI_TEST_DBUSER` and `WP_CLI_TEST_DBPASS`, and the suite stops if that fails. The root variables are not used at that point.

If the download fails with "Allowed memory size exhausted", the PHP memory limit (often 128 MB) is too small to unpack the archive. Raise it for the `wp` processes Behat starts:

```bash
export WP_CLI_PHP_ARGS='-d memory_limit=512M'
```

## Definition of done for a change

- A test that fails without the change.
- `composer test` passes locally.
- New statement shapes are in the corpus.
- Every new limitation is in the README under "What it cannot undo".
