# wp undo

**Undo for WP-CLI.** Every WP-CLI command that changes the database is recorded, row by row. When a command did something you did not mean, `wp undo last` puts back exactly the rows it changed and nothing else.

> Status: 0.1.0, the first release. See [CHANGELOG.md](CHANGELOG.md). After `wp undo enable`, single-table `UPDATE` and `DELETE` statements, single-row inserts and single-row `INSERT ... ON DUPLICATE KEY UPDATE` are recorded row by row, inserts and upserts only when the package knows their keys exactly (see [What it cannot undo](#what-it-cannot-undo)). Entries older than 30 days are deleted when a later recorded command ends. `wp undo list` and `wp undo show` show the entries, and `wp undo revert` and `wp undo last` undo one entry with status `ready`. `wp undo prune` and the other items of [docs/roadmap.md](docs/roadmap.md) come later.

For years my WP-CLI talks had one goal: taking the fear out of the command line. One fear always stayed: "What if I break something?" This package is my answer to it. It is a first version, built with a team of AI agents and tested hard, and now it needs people who run WP-CLI on real sites. Issues and pull requests are very welcome.

## The problem

WP-CLI writes to the database the moment you press return. There is no preview unless you remembered `--dry-run`, and there is no undo.

- `wp search-replace 'http://example.com' 'https://example.com'` on the wrong site, or with a typo in the second argument.
- `wp post delete $(wp post list --post_type=page --format=ids)` when the list held more than you thought.
- `wp option update siteurl` on production instead of staging.
- `wp eval-file migrate.php` with a bug in line 40, after line 39 already changed 12,000 rows.

Today the only way back is a backup. Restoring one also throws away everything that happened after it: orders, comments, form entries, edits by other people. On a busy site that is often worse than the mistake.

`wp undo` reverts one command. Orders placed afterwards stay where they are.

## How it works

1. **Record.** While a command runs, every `UPDATE`, `DELETE` and `INSERT` that goes through `$wpdb` is seen first. Before it runs, the rows it is about to touch are read and stored. When the command ends, the state it left behind is stored too.
2. **Group.** Everything one command did is one entry in the journal: the command line, the user, the time, the tables and the number of rows. After the command, one line tells you so: `Recorded as undo entry 17.` It is hidden with `--quiet` and left out when the output is piped. Commands that only read leave no entry and print nothing.
3. **Check.** Before an undo, each row is compared with the state the command left. If any row has changed since (a new edit, a new order status), or a newer row has taken the key of a deleted one, that is a conflict, and nothing is restored.
4. **Restore.** Rows are put back in reverse order in one transaction. Before it is committed, every row is read back and compared with the state it had before the command; any difference rolls everything back. An undo is not recorded, so it cannot itself be undone.

The full design, including the parts that are hard, is in [docs/design.md](docs/design.md).

## Example

```console
$ wp search-replace 'staging.example.com' 'exmaple.com'
Success: Made 4212 replacements.

$ wp undo list
+----+-------------------------+------------------------------------------------+------+--------+
| id | time                    | command                                        | rows | status |
+----+-------------------------+------------------------------------------------+------+--------+
| 17 | 2026-11-29 10:42:13 UTC | search-replace staging.example.com exmaple.com | 3980 | ready  |
| 16 | 2026-11-29 10:40:02 UTC | option update blogname Example                 | 1    | ready  |
+----+-------------------------+------------------------------------------------+------+--------+

$ wp undo last
Entry 17: search-replace staging.example.com exmaple.com
3980 rows to restore in 3 tables, no conflicts:
  wp_posts: 3951 to update back
  wp_postmeta: 27 to update back
  wp_options: 2 to update back
Undo this command? [y/n] y
Success: Restored 3980 rows of entry 17.
```

`wp undo last --dry-run` shows the same summary and changes nothing.

## What it can undo

A test undoes each of these commands and compares the checksum of every table with its state before the command:

- `option update`, `option add` and `option delete`, including a serialised value
- `post update` and `post delete --force`
- `post meta update` (a new and an existing key) and `user meta update`
- `post term remove`
- `user update`
- `term update` and `term create`
- `comment update` and `comment delete --force`
- `search-replace`, also with `--precise`
- a `wp eval` script that updates and deletes rows of a plugin table holding bytes that are not UTF-8, and text with `%`, quotes and backslashes

The tests run on MySQL 8.0 and MariaDB 10.6. `option update` and `post delete --force` are also undone on a site with another table prefix than `wp_`.

Every other command that writes through `$wpdb` is recorded too: other core commands such as `menu`, `rewrite`, `role` and `cap`, commands from plugins and other packages, and your own scripts run with `wp eval` or `wp eval-file`. They are recorded; their ready entries go through the same checks and verification, but have no round-trip test yet.

What is recorded row by row: single-table updates and deletes without `LIMIT`, single-row inserts, and single-row `INSERT ... ON DUPLICATE KEY UPDATE`, which WordPress uses to save options. Inserts and upserts only when their keys can be known exactly; see below. Rows are restored byte for byte, so serialised data does not have to be unserialised or understood.

## What it cannot undo

Being clear about this matters more than any feature.

- **Commands that bypass WordPress.** `wp db query`, `wp db import`, `wp db reset`, `wp db drop`, `wp db clean` and `wp db cli` send SQL through the `mysql` client, or, on WP-CLI 3 without a client, before WordPress has loaded. They are not recorded. When one of them runs inside a recorded command, such as `WP_CLI::runcommand()` in a `wp eval` script, the entry of that command is marked partial, because it can miss their writes. `wp db clean` loads WordPress first and drops the journal tables with every other table, so its entry is lost with them; a warning names the missing journal table. A coarser, table-level undo for them is planned.
- **Files.** Plugin and theme installs, updates and deletions, uploads, `wp config` changes. File support is planned.
- **Things that left the site.** Emails that were sent, webhooks and API calls, payments. Undoing the database does not recall them.
- **Statements this version does not handle yet.** Schema changes (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`), `REPLACE`, multi-row inserts, multi-table updates and deletes, `INSERT ... SELECT`, `INSERT IGNORE`, inserts whose values are not plain values (such as `NOW()` or `DEFAULT`), `SET` statements other than `SET autocommit`, `UPDATE` or `DELETE` with `LIMIT`, and transactions a command opens itself. They mark the entry partial. The full list is in [docs/design.md](docs/design.md#shapes-that-are-anything-else-in-100). With `LIMIT`, MySQL and MariaDB do not reliably change the rows a preceding read returned, so the package cannot know which rows it should keep.
- **`UPDATE` or `DELETE` whose `WHERE` may pick other rows when it runs again.** The package reads the rows with the statement's own `WHERE`. If the `WHERE` uses variables, `NOW()`, `RAND()`, `UUID()`, sequences or stored functions, the entry is marked partial.
- **Writes made inside a read.** A `SELECT` that calls a stored function or reads a sequence (`NEXTVAL()`, `NEXT VALUE FOR`) can change rows. The package recognises a read by its first word and looks no further, so those writes are not recorded.
- **Connections that change how SQL is read.** With the SQL mode `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or `ORACLE`, or a character set other than `utf8mb4`, `utf8mb3`, `utf8`, `latin1` or `ascii`, the package cannot read statements safely. Every write then marks the entry partial, with the reason `sql_mode` or `charset`. The package reads rows only while the connection returns text as `utf8mb4`, WordPress's default, so that every text in an entry is UTF-8. A write while the connection returns another character set, `latin1` results for a `latin1` table included, makes the entry partial with `charset`. Columns in a character set other than `utf8mb4`, `utf8mb3`, `latin1`, `ascii` and `binary` (such as `cp932`, `sjis` or `swe7`) make the entry partial with `charset` too, because some of their characters do not convert to Unicode and back unchanged. When the connection is changed past `$wpdb` after the command's last write (`wpdb::set_charset()`, `$wpdb->select()`, a time zone change), the rows get no after-image, and the entry is partial: with `charset` when the connection no longer returns `utf8mb4`, with `other_connection` when it uses another database, and with `unsupported_statement` when a recorded table has a `TIMESTAMP` column and the time zone is no longer UTC. A change to the connection made with `mysqli` directly, past `$wpdb`, is not noticed while the command runs.
- **Tables without a primary key.** Rows in such tables cannot be identified safely, so writes to them make the entry partial.
- **Inserts the package cannot key exactly.** An insert is recorded only into a table whose primary key is made of integer columns, with each key value given as a plain integer that fits the column (such as `42` or `'42'`, not `'007'`, `4.0`, `1e3` or `''`), or left to `AUTO_INCREMENT`. The package never reads the inserted row back, so it has to know its key exactly from the statement. Any other insert, including one that leaves out a key column that is not `AUTO_INCREMENT` or one into a key column declared `ZEROFILL` (which the server prints with leading zeros), makes the entry partial with `unsupported_statement`. Every WordPress core table qualifies.
- **Upserts whose unique keys need other types.** For `INSERT ... ON DUPLICATE KEY UPDATE`, the package reads the row the statement may collide with before it runs. It does so only when every unique key the statement can hit uses integer or `VARCHAR` columns, with plain integers that fit the column and text that is no longer than the column. A key that uses another type (`CHAR`, `DECIMAL`, dates, binary strings and the rest) or a `ZEROFILL` integer, a value that is too long, a unique key with a column the statement does not name, a unique key on a column prefix, more than one colliding row, and an `ON DUPLICATE KEY UPDATE` that changes a primary key column make the entry partial with `unsupported_statement`. The options table, which `add_option()` and `update_option()` write this way, qualifies.
- **Primary keys of some types.** The package reads rows in key order and finds them again by key, so it needs keys that compare exactly as the server prints them: integers, `DECIMAL`, `DATE`, `DATETIME`, text and binary strings. A key column of another type (`FLOAT`, `DOUBLE`, `ENUM`, `SET`, `BIT`, `JSON`, `TIMESTAMP`, `YEAR`, `TIME`, spatial types), a generated key column, or one with `ON UPDATE` makes the entry partial. So does a date key with a zero year, month or day, such as `2020-00-00`, which the server cannot be asked for again.
- **Tables with an invisible column.** WordPress creates no invisible columns, and this version does not record them. A write to a table with one makes the entry partial with `unsupported_statement`.
- **Temporary tables.** A temporary table with the name of a real table hides the real one for the command. A write to it makes the entry partial, so that an undo can never write its rows into the real table.
- **Triggers and cascading foreign keys.** A trigger, or a foreign key of another table with `ON UPDATE` or `ON DELETE` set to `CASCADE`, `SET NULL` or `SET DEFAULT`, writes rows the package does not see. A write that fires one makes the entry partial. Triggers and foreign keys that the WordPress database user cannot see in `information_schema` are not detected.
- **Other database connections.** A plugin's own `wpdb` object, a second database, or a write after `$wpdb->select()` switched to another database: the package records only `$wpdb`'s own connection and database, and such a write makes the entry partial with the reason `other_connection`. A plugin that opens its own `mysqli` connection is not seen at all.
- **`TIMESTAMP` columns outside UTC.** A `TIMESTAMP` value prints in the session's time zone, and the entry keeps the printed value. Unless the session's time zone is UTC (`+00:00`, `UTC`, or `SYSTEM` on a server whose system time zone is `UTC`), a write to a table with a `TIMESTAMP` column makes the entry partial. A server that reports its system time zone as `GMT` does not count: it can be in a zone that moves to summer time.
- **Writes inside a transaction.** While a transaction the command opened may be open (also with autocommit off), the package reads no rows and records no inserts or upserts: a read inside the transaction could change which data the command's own reads see, and the transaction may still be rolled back. Those writes are missing from the entry, which is partial with `transaction`. Autocommit turned off past `$wpdb`, for example with `mysqli_autocommit()` on its connection, is only noticed when the command ends; the entry is then partial with `transaction` too.
- **Changes by other processes while the command runs.** The package reads a row just before the command writes it and again when the command ends. If a browser request, a cron run or another command changes that row in between, its change is counted as part of your command, and an undo removes it too. If such a change alters how many rows a statement hits, or deletes a row the command updated or added, the entry is marked partial. Three cases go unnoticed:
  - Between the package's read and a `DELETE`, another process deletes one matching row and makes another one match. An undo then brings back the row the other process deleted and does not restore the other one.
  - Between the package's read and an `UPDATE`, another process changes one matching row so that it no longer matches and makes another one match. An undo then removes the other process's change and does not restore the row the command changed.
  - Between the package's read and an `INSERT ... ON DUPLICATE KEY UPDATE`, another process changes the row the read found so that it no longer collides and makes another row collide. An undo then writes back the row the read found, removing the other process's change, and does not restore the row the upsert changed.

  The gap lasts from the package's read to the write, and is longer for statements that hit many rows. Run large commands when the site is quiet.
- **An option renamed to a transient and then deleted.** Transients are not recorded. If one command renames an option to a transient name and then deletes it, the entry is marked partial with `rows_mismatch`, although nothing was missed.
- **Scheduled events, after WP-Cron has run.** The `cron` option, which holds all scheduled events, is recorded. WP-Cron rewrites it every time it runs, often within minutes to an hour, and from then on an undo of an entry that changed scheduled events stops with a conflict. If WP-Cron ran while the command itself was running, the entry is marked partial straight away.
- **Commands that were killed.** If a command is stopped by Ctrl+C, `kill` or a timeout that sends a signal, the writes it made until then stay in the database and its entry is never closed. Recorded rows are written to the journal in batches of up to 500, so the entry can also lack the last rows recorded before the process ended. Such an entry cannot be undone. Commands that end with an error or a PHP fatal error are closed normally, except in the case below.
- **A PHP fatal error in a terminal, on WP-CLI 3.** WP-CLI 3 then asks whether to run the command again without plugins and themes. If you answer no, the process ends with exit code 0 and the entry is never closed, so it cannot be undone. If you answer yes, or `WP_CLI_ERROR_RERUN=yes` is set, the command runs a second time as an entry of its own and repeats the writes the first run made before the error. The first entry is never closed either. Scripts, cron jobs and CI runs without a terminal get no prompt.
- **Multisite.** This version supports single sites only; `wp undo enable` refuses on a network.
- **SQLite.** This version supports MySQL and MariaDB only; `wp undo enable` refuses on a site that uses SQLite, or any other database that WordPress does not reach through PHP's `mysqli` extension.
- **Very large commands.** Above the size limit (256 MB of recorded rows) recording stops, you get a warning, and the entry is marked partial. Recording also stops, with its own warning, before the package's work could take PHP past its `memory_limit`: when the process gets within 32 MB or a quarter of the limit, whichever is larger. The package checks this before it fetches rows, before it encodes a row for the journal and before each journal write. A single row larger than 8 MB before the command writes it, or larger than the database's `max_allowed_packet` allows in one write, stops recording the same way. A row the command makes larger than 8 MB does not: at the end it is only read to compute a checksum, which only the memory check can stop. The command itself always finishes. With `memory_limit` at `-1` the memory check never stops recording. An undo checks the same limit before it decodes each recorded row and before it writes the row back; when a row would take PHP too close to it, the transaction is rolled back, nothing is changed and the exit code is 1. For a full-site search-replace on a large database, take a `wp db export` as well. The warnings, one per command:
  - `Warning: The undo entry reached the size limit of 256 MB. Recording stopped; the entry is marked partial.`
  - `Warning: PHP's memory limit is close. Recording stopped; the entry is marked partial.`
  - `Warning: A row larger than 8 MB cannot be recorded. Recording stopped; the entry is marked partial.`
  - `Warning: A row does not fit into one journal write under the server's max_allowed_packet. Recording stopped; the entry is marked partial.`

- **An undo.** An undo is not recorded, so it cannot itself be undone. `wp undo last` after an undo names the undone entry and changes nothing.
- **Tables that are not InnoDB.** The restore runs in one transaction, and only InnoDB can roll it back. An entry that touched a MyISAM table, or one converted to another engine since, is refused before anything is written.
- **Tables that changed since the command.** A table that has gained or lost a column, or has a new primary key, refuses the undo. So does a table with a trigger, or one that another table's foreign key points at with `CASCADE`, `SET NULL` or `SET DEFAULT`, for the write the undo would make: an `UPDATE` to put back an updated row, an `INSERT` for a deleted row, a `DELETE` for an inserted row. Their effects could not be checked. Nothing is written in either case.
- **A deleted row in a plugin table without a unique key on its item.** Before a deleted row is put back, the undo looks for a newer row that took its place: the same primary key, the same values in any unique index, or for some core tables the same logical key (post, user, term and comment meta by object and meta key, users by login or email, terms by slug). Any such row stops the undo with a conflict. A plugin table that has none of these on its item, such as a meta table with only a plain index on item and name, is not protected: the deleted row comes back beside the newer one, and the plugin may then read the old value.
- **A command that swapped unique values between rows.** For example, two rows that exchanged their values of a unique column within one command. The entry is `ready`, but the database refuses the first write of the undo with a duplicate key. Everything is rolled back, nothing is changed, the entry stays `ready`, and the undo exits with 1.
- **Connections the undo cannot run in.** The undo refuses, with exit code 1 and before anything is written, a connection whose transaction isolation level is not `REPEATABLE-READ` or `SERIALIZABLE` (both servers default to `REPEATABLE-READ`), whose SQL mode contains `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`, `ORACLE` or MariaDB's `EMPTY_STRING_IS_NULL`, or whose character sets the recorder does not accept. Only these two isolation levels keep another process from adding a row with a deleted row's key before the undo commits, and `EMPTY_STRING_IS_NULL` would write every empty string back as `NULL`. A `SET TRANSACTION ISOLATION LEVEL` without `SESSION`, sent by code that runs inside the `wp undo` process itself right before the undo, is not noticed.
- **A journal that does not match its definition.** If one of the two journal tables has been altered (a missing index, another engine), the undo refuses with exit code 1 and changes nothing.

A partial entry can still be inspected with `wp undo show`, but it is never restored, so you never get half an undo by accident.

## Installation

Requires WP-CLI 2.8 or newer, PHP 7.4 or newer, WordPress 6.0 or newer, and MySQL 8.0.17 or newer or MariaDB 10.6 or newer. The tests run on MySQL 8.0 and MariaDB 10.6. MySQL needs 8.0.17 because the package reads `FLOAT` and `DOUBLE` columns with `CAST(... AS DOUBLE)`.

```bash
wp package install https://github.com/marceltannich/undo-command.git
```

Nothing is installed into WordPress itself: no plugin, no admin screen.

Recording is off until you turn it on for a site:

```bash
wp undo enable
```

This creates the two journal tables and stores the setting in the site's database. From then on every WP-CLI command on that site is recorded, whoever runs it and from whichever machine, as long as the package is installed there. `wp undo disable` stops recording and keeps the journal. While recording is off, old entries are not deleted; drop the two journal tables to remove them.

## Usage

```bash
wp undo list                      # the 50 newest entries (--limit for more or fewer)
wp undo show 17                   # what entry 17 changed, table by table
wp undo last                      # undo the most recent entry
wp undo revert 17                 # undo a specific entry
wp undo revert 17 --dry-run       # what would be restored, and any conflicts
```

The exit codes tell scripts what happened: 0 restored, 1 an error or a refusal (no such entry, already undone, a refused connection or table, a database error, a declined confirmation), 2 not restored because of a conflict or a later entry that changed the same rows, 3 not restored because the entry is partial or still recording. `wp undo prune` is planned.

All subcommands and their options are in [docs/commands.md](docs/commands.md). They use WP-CLI's usual parameters: `--format`, `--fields`, `--yes`, `--dry-run`, `--quiet` to hide the "Recorded as undo entry" line, and `--debug=undo` to see what is recorded and why.

### Conflicts

A conflict means a row changed after the command you want to undo, or a newer row took the primary key, a unique key or a core table's logical key of a row the command deleted. `wp undo` then lists the conflicting rows, restores nothing and exits with 2, so a changed row is never overwritten. Plugin tables without such a key are the exception; see [What it cannot undo](#what-it-cannot-undo). Options to skip or overwrite conflicting rows are planned for a later version.

### Skipping one command

```bash
WP_CLI_UNDO=0 wp post delete 42 --force
```


## Privacy

The journal keeps a copy of the rows a command changed or deleted. If you delete a user to honour an erasure request, their data stays in the journal until the entry is deleted. Within those 30 days, anyone who can run WP-CLI on the site can bring the deleted rows back with `wp undo revert`. Entries older than 30 days are deleted when a later recorded command ends. One command deletes at most 1,000 old entries and 50,000 recorded rows; the rest goes at the next recorded commands. An entry that is still `recording` after 30 days is deleted too. A site where no command is recorded keeps its old entries until the next recorded command. If the deletion fails, for example because another process holds a lock on them, the command prints `Warning: wp undo could not delete entries older than 30 days (MySQL error <n>).` and the entries stay. A later version adds `wp undo prune` to remove one entry right away.

Updated and deleted rows are kept whole, including the columns the command did not change: a password hash when only a display name changed, or the value of an option that holds an API key. This version has no `prune` command. To remove recorded data before the 30 days are over, drop the two journal tables, named after the site's table prefix (here `wp_`):

```bash
wp db query "DROP TABLE wp_undo_entries, wp_undo_rows"
```

`wp undo enable` creates them again, empty.

The `wp undo` commands themselves are not recorded, not even with recording on. An undo leaves no entry of its own, and nothing in the journal says who undid an entry: it only shows the status `undone`.

Backups and database dumps include the journal tables. A query logger that watches the `query` filter sees the package's own queries, and the journal writes among them carry the recorded rows (as hexadecimal text). With `SAVEQUERIES` on, the package takes its own queries out of `$wpdb->queries` again after each of its reads and writes. `get_num_queries()` does not count them either.

The journal also stores the command line of each entry, with secrets masked as `***`. A secret word is any of `pass`, `pwd`, `key`, `token`, `secret`, `salt`, `credential`, `auth`, `private`, `license`, `licence`, `dsn`, `cookie` and `session`, in any case. Masked are:

- the value of an argument whose name contains a secret word, or that the command marks as sensitive;
- every positional argument after one that contains a secret word, as in `wp config set DB_PASSWORD <value>`, and after a command name that contains one;
- the value typed after a flag with a secret name but without `=`, or with an empty `=`;
- the value of `name=value` or `name: value` with a secret name, also in query strings;
- the code of `wp eval`;
- the password in a URL such as `https://user:password@example.com`, or the whole user information when it has no colon.

The full rules are in [docs/design.md](docs/design.md#the-journal). A value that does not look like a secret by these rules is stored as typed, for example a JSON option value with a key inside it.

The journal lives in the same database as the data it copies, so it is not exposed to anyone who could not already read that data.

## Development

The package has Composer configuration, coding standards, unit, integration and Behat suites, a benchmark and a CI workflow. Its commands are `wp undo enable`, `disable`, `list`, `show`, `revert` and `last`.

After `wp undo enable`, every command that writes through `$wpdb` gets one journal entry with its masked command line, the reasons it is partial and the number of excluded writes. Single-table `UPDATE` and `DELETE` statements, single-row inserts and single-row `INSERT ... ON DUPLICATE KEY UPDATE` whose keys the package knows exactly are recorded row by row, with the rows from before, the keys of the rows the command added and a hash of the rows the command left; an entry whose writes are all such statements is `ready`, and the terminal shows `Recorded as undo entry N.` Other statements make the entry partial (`Recorded as undo entry N (partial: ...)`). When an entry closes, entries older than 30 days are deleted from the journal. `wp undo list` and `wp undo show` show the entries; `wp undo revert` and `wp undo last` undo a `ready` entry after the checks in [docs/design.md](docs/design.md#undoing), in one transaction that is verified before it is committed. Round trips for the commands in [What it can undo](#what-it-can-undo) compare the checksum of every table before the command and after the undo, on MySQL 8.0 and MariaDB 10.6.

To run the tests on your machine, follow [Running the tests locally](docs/testing.md#running-the-tests-locally). Coding standards, test strategy and CI are described in [docs/testing.md](docs/testing.md), and the conventions for contributors and coding agents are in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
