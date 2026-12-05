# wp undo

**Undo for WP-CLI.** Every WP-CLI command that changes the database is recorded, row by row. When a command did something you did not mean, `wp undo last` puts back exactly the rows it changed and nothing else.

> Status: in development. This README describes the planned 1.0.0 release. Today, after `wp undo enable`, each command that writes through `$wpdb` gets a journal entry that says what was not recorded. No rows are recorded yet, and nothing can be undone yet; see [docs/roadmap.md](docs/roadmap.md).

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
3. **Check.** Before an undo, each row is compared with the state the command left. If any row has changed since (a new edit, a new order status), that is a conflict, and nothing is restored.
4. **Restore.** Rows are put back in reverse order, in a transaction where the tables support it. The undo is recorded as an entry of its own, so it can be undone as well.

The full design, including the parts that are hard, is in [docs/design.md](docs/design.md).

## Example

```console
$ wp search-replace 'staging.example.com' 'exmaple.com'
Success: Made 4,212 replacements.

$ wp undo list
+----+---------------------+------------------------------------------------+-------+--------+
| id | time                | command                                        | rows  | status |
+----+---------------------+------------------------------------------------+-------+--------+
| 17 | 2026-11-29 10:42:13 | search-replace staging.example.com exmaple.com | 3,980 | ready  |
| 16 | 2026-11-29 10:40:02 | option update blogname 'Example'               | 1     | ready  |
+----+---------------------+------------------------------------------------+-------+--------+

$ wp undo last
Entry 17: search-replace staging.example.com exmaple.com
Restores 3,980 rows in 6 tables. No conflicts.
Undo this command? [y/n] y
Success: Restored 3,980 rows. Recorded as entry 18.
```

## What it can undo

- Anything that writes through `$wpdb`: core commands such as `post`, `user`, `term`, `comment`, `option`, `menu`, `meta`, `search-replace`, `rewrite`, `role` and `cap`, commands from plugins and other packages, and your own scripts run with `wp eval` or `wp eval-file`.
- Single-table updates and deletes without `LIMIT`, single-row inserts, and single-row `INSERT ... ON DUPLICATE KEY UPDATE`, which WordPress uses to save options.
- Serialized data. Rows are restored byte for byte, so nothing has to be unserialized or understood.

## What it cannot undo

Being clear about this matters more than any feature.

- **Commands that bypass WordPress.** `wp db query`, `wp db import`, `wp db reset`, `wp db drop`, `wp db clean` and `wp db cli` send SQL through the `mysql` client, or, on WP-CLI 3 without a client, before WordPress has loaded. They are not recorded. When one of them runs inside a recorded command, such as `WP_CLI::runcommand()` in a `wp eval` script, the entry of that command is marked partial, because it can miss their writes. `wp db clean` loads WordPress first and drops the journal tables with every other table, so its entry is lost with them; a warning names the missing journal table. A coarser, table-level undo for them is planned.
- **Files.** Plugin and theme installs, updates and deletions, uploads, `wp config` changes. File support is planned.
- **Things that left the site.** Emails that were sent, webhooks and API calls, payments. Undoing the database does not recall them.
- **Statements 1.0.0 does not handle yet.** Schema changes (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`), `REPLACE`, multi-row inserts, multi-table updates and deletes, `INSERT ... SELECT`, `INSERT IGNORE`, inserts whose values are not plain values (such as `NOW()` or `DEFAULT`), `SET` statements other than `SET autocommit`, `UPDATE` or `DELETE` with `LIMIT`, and transactions a command opens itself. They mark the entry partial. The full list is in [docs/design.md](docs/design.md#shapes-that-are-anything-else-in-100). With `LIMIT`, MySQL and MariaDB do not reliably change the rows a preceding read returned, so the package cannot know which rows it should keep.
- **`UPDATE` or `DELETE` whose `WHERE` may pick other rows when it runs again.** The package reads the rows with the statement's own `WHERE`. If the `WHERE` uses variables, `NOW()`, `RAND()`, `UUID()`, sequences or stored functions, the entry is marked partial.
- **Writes made inside a read.** A `SELECT` that calls a stored function or reads a sequence (`NEXTVAL()`, `NEXT VALUE FOR`) can change rows. The package recognises a read by its first word and looks no further, so those writes are not recorded.
- **Connections that change how SQL is read.** With the SQL mode `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or `ORACLE`, or a character set other than `utf8mb4`, `utf8mb3`, `utf8`, `latin1` or `ascii`, the package cannot read statements safely. Every write then marks the entry partial, with the reason `sql_mode` or `charset`. A change to the connection made with `mysqli` directly, past `$wpdb`, is not noticed.
- **Tables without a primary key.** Rows in such tables cannot be identified safely, so writes to them make the entry partial.
- **Changes by other processes while the command runs.** The package reads a row just before the command writes it and again when the command ends. If a browser request, a cron run or another command changes that row in between, its change is counted as part of your command, and an undo removes it too. If such a change alters how many rows a statement hits, the entry is marked partial; if one row stops matching and another starts matching at the same moment, it goes unnoticed. Run large commands when the site is quiet.
- **Scheduled events, after WP-Cron has run.** The `cron` option, which holds all scheduled events, is recorded. WP-Cron rewrites it every time it runs, often within minutes to an hour, and from then on an undo of an entry that changed scheduled events stops with a conflict. If WP-Cron ran while the command itself was running, the entry is marked partial straight away.
- **Commands that were killed.** If a command is stopped by Ctrl+C, `kill` or a timeout that sends a signal, the writes it made until then stay in the database and its entry is never closed. Such an entry cannot be undone. Commands that end with an error or a PHP fatal error are closed normally, except in the case below.
- **A PHP fatal error in a terminal, on WP-CLI 3.** WP-CLI 3 then asks whether to run the command again without plugins and themes. If you answer no, the process ends with exit code 0 and the entry is never closed, so it cannot be undone. If you answer yes, or `WP_CLI_ERROR_RERUN=yes` is set, the command runs a second time as an entry of its own and repeats the writes the first run made before the error. The first entry is never closed either. Scripts, cron jobs and CI runs without a terminal get no prompt.
- **Multisite.** 1.0.0 supports single sites only; `wp undo enable` refuses on a network.
- **SQLite.** 1.0.0 supports MySQL and MariaDB only; `wp undo enable` refuses on a site that uses SQLite, or any other database that WordPress does not reach through PHP's `mysqli` extension.
- **Very large commands.** Above the size limit (256 MB of recorded rows) recording stops, you get a warning, and the entry is marked partial. For a full-site search-replace on a large database, take a `wp db export` as well.

A partial entry can still be inspected with `wp undo show`, but 1.0.0 does not restore it, so you never get half an undo by accident.

## Installation

Requires WP-CLI 2.8 or newer, PHP 7.4 or newer, WordPress 6.0 or newer, and MySQL 8.0+ or MariaDB 10.6+ (the versions it is tested on).

```bash
wp package install https://github.com/marceltannich/undo-command.git
```

Nothing is installed into WordPress itself: no plugin, no admin screen.

Recording is off until you turn it on for a site:

```bash
wp undo enable
```

This creates the two journal tables and stores the setting in the site's database. From then on every WP-CLI command on that site is recorded, whoever runs it and from whichever machine, as long as the package is installed there. `wp undo disable` stops recording and keeps the journal.

## Usage

```bash
wp undo list                      # recent entries
wp undo show 17                   # what entry 17 changed, table by table
wp undo last                      # undo the most recent entry
wp undo revert 17                 # undo a specific entry
wp undo revert 17 --dry-run       # what would be restored, and any conflicts
wp undo prune 17                  # delete an entry from the journal
```

All subcommands and their options are in [docs/commands.md](docs/commands.md). They use WP-CLI's usual parameters: `--format`, `--fields`, `--yes`, `--dry-run`, `--quiet` to hide the "Recorded as undo entry" line, and `--debug=undo` to see what is recorded and why.

### Conflicts

A conflict means a row changed after the command you want to undo. `wp undo` then lists the conflicting rows and restores nothing, so newer changes are never overwritten. Options to skip or overwrite conflicting rows are planned for a later version.

### Skipping one command

```bash
WP_CLI_UNDO=0 wp post delete 42 --force
```


## Privacy

The journal keeps a copy of the rows a command changed or deleted. If you delete a user to honour an erasure request, their data stays in the journal until the entry is pruned. In 1.0.0, entries are kept for 30 days, and you can remove one right away:

```bash
wp undo prune 17
```

The development version stores no rows yet. It has no retention and no `prune` either: its entries stay until the journal tables are dropped.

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

The package skeleton and the test setup exist: Composer configuration, coding standards, `wp undo enable` and `wp undo disable`, unit, integration and Behat suites, and a CI workflow.

After `wp undo enable`, every command that writes through `$wpdb` gets one journal entry with its masked command line, the reasons it is partial and the number of excluded writes. On a terminal it prints `Recorded as undo entry N (partial: ...)`. No rows are recorded yet, so every entry is partial and nothing can be undone yet: `wp help undo` says so, and `wp undo enable` ends with the warning `This version cannot undo anything yet.`

To run the tests on your machine, follow [Running the tests locally](docs/testing.md#running-the-tests-locally). Coding standards, test strategy and CI are described in [docs/testing.md](docs/testing.md), and the conventions for contributors and coding agents are in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
