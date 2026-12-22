# wp undo

**Undo for WP-CLI.** When a WP-CLI command did something you did not mean, `wp undo last` puts back exactly the database rows it changed, and nothing else.

[![wp undo in 65 seconds: a search-replace typo, taken back](https://img.youtube.com/vi/WkPYx5WvMXA/maxresdefault.jpg)](https://youtu.be/WkPYx5WvMXA)

[Watch the 65-second demo on YouTube](https://youtu.be/WkPYx5WvMXA): a search-replace typo, taken back with `wp undo last`.

For years my WP-CLI talks had one goal: taking the fear out of the command line. One fear always stayed: "What if I break something?" This package is my answer to it. It is a first version, built with a team of AI agents and tested hard, and now it needs people who run WP-CLI on real sites. Issues and pull requests are very welcome.

> Status: 0.1.0, the first release. Single sites, MySQL and MariaDB. See [CHANGELOG.md](CHANGELOG.md).

## Why

A terminal does what you type, the moment you press return. That is what makes WP-CLI fast. It also means a typo in a search-replace, or a delete that caught more posts than you thought, is in the database right away, and the usual way back is a backup, which also takes back everything that happened after it.

`wp undo` takes back one command. Everything else stays as it is.

## Example

```console
$ wp search-replace 'staging.example.com' 'exmaple.com'
Success: Made 4212 replacements.
Recorded as undo entry 17.

$ wp undo last
Entry 17: search-replace staging.example.com exmaple.com
3980 rows to restore in 3 tables, no conflicts:
  wp_posts: 3951 to update back
  wp_postmeta: 27 to update back
  wp_options: 2 to update back
Undo this command? [y/n] y
Success: Restored 3980 rows of entry 17.
```

## Installation

Requires WP-CLI 2.8, PHP 7.4, WordPress 6.0, and MySQL 8.0.17 or MariaDB 10.6, or newer.

```bash
wp package install https://github.com/marceltannich/undo-command.git
wp undo enable
```

`wp undo enable` turns recording on for the current site. Nothing is installed into WordPress itself: no plugin, no admin screen. Please try it on a staging or local site first.

## Usage

```bash
wp undo list                  # the newest entries
wp undo show 17               # what entry 17 changed, table by table
wp undo last                  # undo the most recent entry
wp undo revert 17             # undo a specific entry
wp undo revert 17 --dry-run   # what would be restored, and any conflicts
wp undo disable               # stop recording, keep the journal
```

To run one command without recording it: `WP_CLI_UNDO=0 wp post delete 42 --force`.

Exit codes for scripts: 0 restored, 1 error or refused, 2 conflict, 3 the entry cannot be undone (partial). All options are in [docs/commands.md](docs/commands.md).

## How it works

1. **Record.** Before a command changes a row through `$wpdb`, the row is read and stored. Everything one command did becomes one entry in the journal, two tables in the site's own database.
2. **Check.** Before an undo, every row is compared with the state the command left. If a row changed since, for example a new edit, nothing is restored and you see the conflict.
3. **Restore.** Rows are put back in one transaction, then read back and compared. Any difference rolls everything back.

Anything the package does not fully understand marks the entry as **partial**, and a partial entry is never restored. You never get half an undo.

The full design is in [docs/design.md](docs/design.md).

## What it can undo

Each of these is undone in a test that compares the checksum of every table before the command and after the undo, on MySQL 8.0 and MariaDB 10.6:

- `option update`, `option add` and `option delete`, including serialised values
- `post update` and `post delete --force`
- `post meta update` and `user meta update`
- `post term remove`
- `user update`
- `term update` and `term create`
- `comment update` and `comment delete --force`
- `search-replace`, also with `--precise`
- a `wp eval` script that writes to a plugin table

Other commands that write through `$wpdb`, from WP-CLI, plugins or your own scripts, are recorded the same way and go through the same checks, but have no test of their own yet.

## What it cannot undo

- **Commands that bypass WordPress**, such as `wp db query` and `wp db import`.
- **Files**: plugin and theme installs and updates, uploads, `wp-config.php`.
- **Things that left the site**: sent emails, webhooks, payments.
- **Some SQL**, such as `TRUNCATE`, schema changes and multi-row inserts. The entry is marked partial instead.
- **Multisite and SQLite.**
- **`wp theme activate`**: WordPress finishes the theme switch when `wp undo` itself loads.
- **Commands that start WP-CLI again in a new process**, such as `wp rewrite structure`: each process is an entry of its own, and `wp undo last` undoes only the newest.
- **Killed commands**: their entry stays `recording`, cannot be undone, and blocks the undo of older entries that changed the same rows.
- **Out of memory on PHP 7.4 from Ondřej Surý's packages** (the usual one on Ubuntu and Debian): PHP runs no code after a command exceeds its `memory_limit`, so its entry stays `recording`, as with a killed command.
- **A few changes that print the same**: the type of a number in a MySQL `JSON` column when nothing else in its row changed, and a `SET` column that lost its empty-string member.
- **Rows of tables with an `ENUM` or `SET` column** stay in the entry even when the command did not change them, so a later change to any of them blocks the undo with a conflict.
- **A journal that lost or gained rows**, for example rows deleted by hand: the undo refuses with exit code 1 and changes nothing.
- **An undo.** An undo is not recorded, so it cannot be undone itself.

`wp undo last` takes the newest entry. A command that made no recorded write, such as one that changed only transients or ran with recording off, creates no entry, so `wp undo last` then names an earlier command. Check the command it prints before you confirm.

The full list, with the reasons, is in [docs/limitations.md](docs/limitations.md).

## Privacy

The journal keeps whole copies of the rows a command changed or deleted, and in some cases of every row it read, for 30 days, in the site's own database. Passwords, keys and tokens in the command line are masked before they are stored. Details, and how to remove the journal early, are in [docs/limitations.md](docs/limitations.md#privacy).

## Testing

Every change runs through unit tests, integration tests against a real WordPress, and end-to-end scenarios that run real WP-CLI commands, on MySQL 8.0 and MariaDB 10.6, with WP-CLI 2 and 3. A collection of real SQL statements, each with the result it must produce, covers the statement parser. To run them yourself, see [docs/testing.md](docs/testing.md).

## Contributing

Found a command that wp undo gets wrong? Please open an issue with the command you ran and what you expected. Every report becomes a test. The conventions for contributors and coding agents are in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
