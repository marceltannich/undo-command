# Changelog

## 0.1.0

The first release.

- `wp undo enable` and `wp undo disable` create the journal tables and turn recording on and off.
- Every WP-CLI command that writes through `$wpdb` is recorded as one entry: single-table `UPDATE` and `DELETE`, single-row inserts and single-row `INSERT ... ON DUPLICATE KEY UPDATE`, row by row. Statements the package does not handle mark the entry partial instead of being ignored.
- `wp undo list` and `wp undo show` show the entries. `wp undo revert <id>` and `wp undo last` undo one entry with status `ready` in one transaction.
- An undo restores nothing and exits with 2 when a row changed after the command, or when a newer row took the key of a row the command deleted.
- Command-line arguments that look like passwords, keys or tokens are masked before they are stored.
- Entries older than 30 days are deleted when a later recorded command ends.
- Requires WP-CLI 2.8, PHP 7.4, WordPress 6.0, and MySQL 8.0.17 or MariaDB 10.6, or newer. Single sites only. Tested on MySQL 8.0 and MariaDB 10.6 with WP-CLI 2 and 3.

Not in this release: `wp undo prune`, multisite, options to skip or overwrite conflicting rows. See [docs/roadmap.md](docs/roadmap.md) and [What it cannot undo](README.md#what-it-cannot-undo).
