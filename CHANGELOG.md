# Changelog

## 0.1.0

The first release.

- `wp undo enable` and `wp undo disable` create the journal tables and turn recording on and off.
- Every WP-CLI command that writes through `$wpdb` is recorded as one entry: single-table `UPDATE` and `DELETE`, single-row inserts and single-row `INSERT ... ON DUPLICATE KEY UPDATE`, row by row. Statements the package does not handle mark the entry partial instead of being ignored.
- `wp undo list` and `wp undo show` show the entries. `wp undo revert <id>` and `wp undo last` undo one entry with status `ready` in one transaction.
- An entry holds only the rows its command changed, except in tables with an `ENUM` or `SET` column (see [docs/limitations.md](docs/limitations.md#what-it-cannot-undo)). Rows a statement read but left as they were, such as the rows an `UPDATE` without `WHERE` from `wp search-replace` did not change, are dropped when the entry closes, so that later changes to them do not block the undo.
- An undo restores nothing and exits with 2 when a row changed after the command, or when a newer row took the key of a row the command deleted.
- An undo restores nothing and exits with 1 when the journal holds more or fewer rows for the entry than the entry recorded, for example after rows were deleted by hand.
- Command-line arguments that look like passwords, keys or tokens are masked before they are stored.
- The stored command line also masks the value after a newline before `=` or `:`, everything after a PHP-serialized key or an XML or HTML tag named like a secret, the token after `Bearer`, the value of a name that contains `signature` (as in `X-Amz-Signature`) or holds `sig` or `pw` as a part of its own (the whole name, the last part after `_`, `-` or `.`, a camelCase ending, a bracket key or a name before an index, as in Azure's `sig`, `db_pw`, `dbPw` or `smtp[pw]`), also as a positional name, a PHP-serialized key or a tag, and the value after a secret name in quotes, as in the JSON `{"smtp_pass":"..."}`.
- A write with an optimiser hint comment (`/*+ ... */`) marks the entry partial, because a hint such as `SET_VAR()` can make MySQL change other rows than the package read before the write.
- A write to the options table that names a column with a non-ASCII letter, which MySQL may read as `option_id` or `option_name`, is never excluded as a transient write, so it is recorded or marks the entry partial.
- An undo refuses a recorded row that would inflate beyond the largest row the package records, instead of running out of memory.
- Entries older than 30 days are deleted when a later recorded command ends.
- Requires WP-CLI 2.8, PHP 7.4, WordPress 6.0, and MySQL 8.0.17 or MariaDB 10.6, or newer. Single sites only. Tested on MySQL 8.0 and MariaDB 10.6 with WP-CLI 2 and 3.

Not in this release: `wp undo prune`, multisite, options to skip or overwrite conflicting rows. See [docs/roadmap.md](docs/roadmap.md) and [What it cannot undo](README.md#what-it-cannot-undo).
