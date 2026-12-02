# Design

This document describes how `wp undo` records and reverts database changes, and why it works this way. It is written before the code. Where an assumption has not been verified yet, it is marked **[verify]** and listed again under [Open questions](#open-questions).

## Scope of 1.0.0

This document describes the full design, so that 1.0.0 does not block later steps. The first release implements only part of it; [roadmap.md](roadmap.md) decides what is in a release. For 1.0.0:

- Single sites only. The journal schema already has `blog_id` so multisite can follow without a migration.
- Statements handled: single-table `UPDATE` and `DELETE`, single-row `INSERT`, single-row `INSERT ... ON DUPLICATE KEY UPDATE`. Every other class in the table below marks the entry partial, including `REPLACE`, multi-row inserts and transaction control.
- Any conflict stops the undo (`abort`). The `skip` and `overwrite` modes described below come later.
- Partial entries are never restored.
- No filters; transients are excluded with a fixed rule. Retention and size limit are fixed.
- No `status` command and no notices for `wp db` commands.

## Goals

1. Revert the database changes of one WP-CLI command without touching anything else.
2. Never restore a row that has changed since, unless the user explicitly says so.
3. Never give a false sense of safety. If something was not recorded, the entry says so, and the user learns it before they need the undo, not during.
4. Cost nothing for commands that only read.

## Non-goals

- Replacing backups. `wp undo` covers mistakes made with WP-CLI in the last days, not disasters.
- Recording changes made in the browser, by cron or by other processes. Only the WP-CLI process that runs the command is recorded.
- Point-in-time recovery of a whole site.
- SQLite. The SQLite integration translates queries, and the statement handling below assumes MySQL syntax. It may be added later.

## Overview

```
wp <command>
   │
   ├─ command starts ──────────► Recorder::start()     open entry
   │
   ├─ $wpdb->query( $sql )
   │     └─ 'query' filter ───► Recorder::observe()    classify, read before-image
   │     └─ MySQL runs the statement
   │
   ├─ next query / command ends ► Recorder::settle()   inserted IDs, rows affected
   │
   └─ command ends ────────────► Recorder::finish()    read after-images, close entry

wp undo revert <id>
   ├─ load entry, check status
   ├─ Conflicts::detect()        current row == after-image ?
   ├─ Restorer::run()            reverse order, in a transaction
   └─ the undo is itself an entry
```

## Capturing writes

### Where

WordPress passes every query through the `query` filter in `wpdb::query()` before it is sent to MySQL. All `$wpdb` methods (`insert`, `update`, `delete`, `replace`, `query`, `get_results` and so on) end up there, so this one filter sees every query that WordPress, plugins and WP-CLI commands make through `$wpdb`.

This is an established place for exactly this job, not a trick:

- WordPress core's own PHPUnit test case adds two `query` filters to rewrite `CREATE TABLE` and `DROP TABLE` statements, and `wpdb` itself hooks it to remove the placeholder escapes that `prepare()` adds.
- The Elementor MCP plugin (`msrbuilds/elementor-mcp`) records a plugin's write statements through the `query` filter to attribute failed writes, using the same technique this design uses for inserts: the previous statement is settled when the next one arrives.
- Human Made's AWS X-Ray integration, Rarst's Laps and Metamirror all hook it to trace or rewrite queries.
- The common database drop-ins keep it: HyperDB and LudicrousDB call `apply_filters( 'query', ... )` in their own `query()` method, and Query Monitor's `QM_DB` extends `wpdb` and calls `parent::query()`.

`wp profile queries` takes another route: it defines `SAVEQUERIES` and reads `$wpdb->queries` afterwards. That log is written after a query ran and holds timings, not rows, so it cannot provide the state before a write. The `query` filter is the only `$wpdb` hook that runs before execution.

### When

Recording starts in WP-CLI's `before_run_command` hook. For every command that loads WordPress, `Runner::start()` calls `load_wordpress()` before `run_command()`, so at that point `$wpdb` exists and queries made while WordPress loaded (plugins writing options on `init`, for example) are already behind us. Commands declared with `@when before_wp_load`, such as `wp db query`, reach `before_run_command` without WordPress; the package sees no `$wpdb` and records nothing.

The entry is closed in a shutdown function registered when recording starts, not in an `after_invoke` hook: WP-CLI only offers `after_invoke:<command name>`, there is no generic variant, and a command that ends with `WP_CLI::error()` or `WP_CLI::halt()` exits without reaching it. A shutdown function runs in every case, so a command that failed halfway still leaves an entry for the part it did.

`WP_CLI::runcommand()` with `launch => false` runs another command inside the current process and fires `before_run_command` again. A depth counter keeps nested commands inside the outer entry.

### Whether

Recording is opt-in per site and then always on:

- `wp undo enable` stores the option `undo_command_enabled` in the site's database. On multisite it is a network option, because the journal is shared by the network. Storing it in the database, not in a file on one machine, means every person, script and agent that runs WP-CLI against the site is recorded, as long as the package is installed where they run it.
- `WP_CLI_UNDO=0` in the environment, or in the `env` section of a `wp-cli.yml` (read from the runner's extra config, as WP-CLI does for `WP_CLI_AUTOCORRECT`), skips one invocation or one project.
- Without `enable`, the package registers no filter at all, so it costs nothing.

Queries that do not go through `$wpdb` are invisible: `wp db query` and `wp db import` run the `mysql` binary, and a plugin that opens its own `mysqli` connection bypasses `$wpdb` too. The first case is handled by printing a notice (see [Commands that bypass `$wpdb`](#commands-that-bypass-wpdb)). The second cannot be detected and is documented.

### Classifying a statement

The filter receives SQL as a string. A full SQL parser is not needed and would be a liability. The statements that matter come in a small number of shapes, most of them generated by `wpdb` helpers. Each statement is put in one of these classes:

| Class | Example | Handling |
| --- | --- | --- |
| Read | `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN` | Ignored. Must stay cheap: a prefix check, no regex on the whole string. |
| Single-table update | `UPDATE wp_posts SET ... WHERE ...` | Before-image by `WHERE` |
| Single-table delete | `DELETE FROM wp_postmeta WHERE ...` | Before-image by `WHERE` |
| Insert | `INSERT INTO wp_posts (...) VALUES (...)` | Primary keys recorded after it ran |
| Upsert | `INSERT ... ON DUPLICATE KEY UPDATE`, `REPLACE INTO` | Before-image by unique key values |
| Schema | `CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME` | Not undoable, entry becomes partial |
| Transaction control | `START TRANSACTION`, `COMMIT`, `ROLLBACK`, `SAVEPOINT` | See [Transactions inside a command](#transactions-inside-a-command) |
| Anything else | Multi-table `UPDATE ... JOIN`, `DELETE t1, t2 FROM ...`, `INSERT ... SELECT`, `LOAD DATA` | Not undoable, entry becomes partial |

Classification works on a normalised copy of the statement: leading comments and whitespace removed, string literals and quoted identifiers masked so that a `WHERE` inside a string is never mistaken for a keyword. The masking step is the one piece of SQL handling that has to be exactly right, so it gets the largest test set (see [testing.md](testing.md)).

An unknown statement is never ignored. When in doubt, the entry becomes partial.

### Before-images

For an update or delete, the package reads the rows the statement is about to change, with the statement's own table and `WHERE` clause:

```sql
-- statement
UPDATE wp_posts SET post_content = REPLACE(post_content, 'a', 'b') WHERE post_content LIKE '%a%'
-- before-image query
SELECT ID, post_content FROM wp_posts WHERE post_content LIKE '%a%'
```

- `ORDER BY` and `LIMIT` are copied as they are, so `DELETE ... LIMIT 1` reads the same one row. **[verify]** that MySQL picks the same row without `ORDER BY`; if not, such statements are treated as partial.
- For an update, only the primary key and the columns in the `SET` list are stored. For a delete, the whole row is stored.
- A row that the command already touched keeps its first before-image. Later writes to the same row in the same command do not replace it, because the undo has to go back to the state before the command, not before the last statement.
- Reading the before-image runs inside the `query` filter, so it would trigger the filter again. A re-entrancy guard skips the package's own queries.

### Upserts

`INSERT ... ON DUPLICATE KEY UPDATE` is what `add_option()` and `update_option()` produce, so it has to be supported in 1.0.0. The values of the table's unique keys are taken from the `VALUES` list (single-row statements only), and the existing row, if any, is read by those values. Afterwards the row is either new (undo deletes it) or changed (undo restores the before-image). Multi-row upserts make the entry partial in 1.0.0.

### Inserts

The primary key of an auto-increment insert is only known after MySQL ran it. MySQL has already finished statement N when the filter sees statement N+1, so at that point the package reads `$wpdb->insert_id` and `$wpdb->rows_affected` for statement N. The same happens once more when the command ends.

A multi-row insert into an auto-increment table receives consecutive IDs starting at `insert_id` as long as `innodb_autoinc_lock_mode` is 0 or 1, or the statement is a "simple insert". **[verify]** for mode 2 (the default in MySQL 8); if consecutive IDs are not guaranteed there, the inserted rows are found by the values instead, or the entry becomes partial.

### After-images

When the command ends, every touched row is read once more by primary key. That is the state the command left behind and the reference for conflict detection. Reading it once at the end, instead of after every statement, is cheaper and gives the right answer: what matters is whether the row changed after the command, not during it.

### Primary keys

Rows are identified by primary key, read once per table with `SHOW KEYS ... WHERE Key_name = 'PRIMARY'` and cached for the command. All WordPress core tables have one. Writes to a table without a primary key make the entry partial; the rows cannot be matched again reliably.

### Excluded writes

Some writes should not be part of an undo, because restoring them is pointless or harmful:

- the package's own journal tables
- transients: `wp_options` rows whose `option_name` starts with `_transient_` or `_site_transient_`
- `cron` in `wp_options`, which WordPress rewrites constantly **[verify]** whether excluding it can break an undo of `wp cron event` commands; if it can, record it and accept the conflicts

The list is filterable with `undo_command_excluded_writes`. Excluded writes are counted and shown in `wp undo show`, so it is visible that they happened.

### Transactions inside a command

If a command opens its own transaction and rolls it back, the recorded before-images belong to writes that never happened. On `ROLLBACK`, the rows recorded since the matching `START TRANSACTION` are dropped from the entry. `ROLLBACK TO SAVEPOINT` makes the entry partial in 1.0.0, because tracking nested savepoints is not worth the complexity yet.

### Commands that bypass `$wpdb`

For `db query`, `db import`, `db reset`, `db drop`, `db clean` and `db cli`, the package registers a `before_invoke` hook that prints one line:

```
Note: wp db query talks to MySQL directly. It is not recorded and cannot be undone.
```

It never blocks the command.

## The journal

Two tables, created with `dbDelta()` the first time a command writes. On multisite they use the base prefix and a `blog_id` column, so one journal covers the network.

```sql
CREATE TABLE {base_prefix}undo_entries (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint unsigned NOT NULL DEFAULT 0,
  command text NOT NULL,           -- the command line, with secrets masked
  wp_user bigint unsigned NOT NULL DEFAULT 0,
  system_user varchar(64) NOT NULL DEFAULT '',
  started_at datetime NOT NULL,
  finished_at datetime NULL,
  status varchar(20) NOT NULL,     -- recording, ready, partial, undone, failed
  partial_reasons text NULL,       -- JSON list
  row_count int unsigned NOT NULL DEFAULT 0,
  byte_count bigint unsigned NOT NULL DEFAULT 0,
  undone_by bigint unsigned NULL,  -- id of the entry that undid this one
  PRIMARY KEY (id),
  KEY blog_status (blog_id, status)
);

CREATE TABLE {base_prefix}undo_rows (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint unsigned NOT NULL,
  seq int unsigned NOT NULL,       -- order of first touch
  table_name varchar(64) NOT NULL,
  pk_json varchar(255) NOT NULL,   -- {"ID":42}
  operation char(1) NOT NULL,      -- U, D, I
  before_data longblob NULL,       -- compressed JSON of the stored columns
  after_hash binary(20) NULL,      -- SHA-1 of the after-image
  PRIMARY KEY (id),
  KEY entry_seq (entry_id, seq)
);
```

Decisions:

- **Same database, not a separate file.** A SQLite file next to the site would survive `wp db import`, but it needs `pdo_sqlite`, which many hosts lack, and it cannot share a transaction with the data. The journal is about undoing WP-CLI commands, not about surviving database replacement.
- **Compressed binary, not readable JSON.** `before_data` is `gzdeflate()`d JSON in a `longblob`. That keeps large search-replace entries small, and it means `wp search-replace --all-tables` cannot match and rewrite strings inside the journal. Without that, a search-replace would corrupt the record of itself.
- **Only a hash of the after-image.** Conflict detection only needs to know whether a row still looks like the command left it. `wp undo show --rows` displays the current row for the "after" column.
- **Secrets in the command line are masked.** Arguments marked `sensitive` in the command's synopsis are masked the same way WP-CLI masks them in `--prompt` output. Because older and third-party commands rarely mark them, arguments named like `--*pass*`, `--*key*`, `--*token*` and `--*secret*` are masked as well.

### Visibility

Recording is a side effect on every command, so it must never be invisible. When a command closes an entry with at least one row, the package prints one line with `WP_CLI::log()`: `Recorded as undo entry 17.` (or `Recorded as undo entry 17 (partial: size_limit).`). It is skipped when STDOUT is piped (`WP_CLI\Utils\isPiped()`), so `--format=json` output stays clean, and WP-CLI's `--quiet` hides it. Commands that only read print nothing. `--debug=undo` shows every recording decision.

### Retention and limits

Fixed defaults, not settings ("decisions, not options"):

| What | Value |
| --- | --- |
| Entries are kept for | 30 days |
| Size limit per entry | 256 MB of compressed rows |

A site that needs other values uses the `undo_command_limits` filter. There are no constants.

Pruning runs when a new entry is closed, never during a command. When an entry reaches the size limit, recording stops for the rest of the command, a warning is printed once, and the entry is marked partial with the reason `size_limit`. The command itself is never stopped: stopping a search-replace halfway would leave the site in a worse state than finishing it.

## Undoing

### Order of checks

1. The entry exists, belongs to this site and has status `ready`, or `partial` with `--partial`.
2. No later, not yet undone entry touched the same rows. If one did, that entry has to be undone first. `wp undo revert` names it.
3. Conflict detection for every row.
4. Confirmation prompt with a summary, unless `--yes`.
5. Restore.

### Conflicts

For each row, the current state is read by primary key and hashed the same way as the after-image.

| Recorded | Now | Result |
| --- | --- | --- |
| Updated, after-hash X | Row exists, hash X | Restore |
| Updated, after-hash X | Row exists, hash Y | Conflict: changed since |
| Updated or inserted | Row is gone | Conflict: deleted since |
| Deleted | Row is still absent | Restore (re-insert) |
| Deleted | A row with that key exists | Conflict: key reused |
| Inserted, after-hash X | Row exists, hash X | Restore (delete it) |

Default (`--conflicts=abort`): any conflict means nothing is restored. `--conflicts=skip` restores the rest. `--conflicts=overwrite` restores everything, replacing newer changes. One option with three values instead of two flags that could be combined in meaningless ways.

### Restore

- Rows are restored in reverse `seq` order, so dependent writes are undone before the writes they depend on.
- Updates are restored with `UPDATE ... SET <stored columns> WHERE <pk>`, deletes with `INSERT`, inserts with `DELETE ... WHERE <pk>`. All values go through `$wpdb->prepare()`, and binary-safe handling is required for columns such as `option_value` that may hold arbitrary bytes.
- If every affected table uses InnoDB, the restore runs in one transaction and either completes or changes nothing. If one does not (MyISAM), the user is told before confirming that a failure halfway cannot be rolled back.
- After the restore, every restored row is read again and compared with its before-image. Any difference is reported per row and the undo entry is marked `failed`, so a silent half-restore cannot happen.
- The undo is recorded like any other command, so `wp undo revert <id of the undo>` redoes the original change.
- Afterwards the object cache is flushed with `wp_cache_flush()`, because restored rows bypass the functions that would normally clean it. Targeted cache cleaning (`clean_post_cache()` and friends) is a later improvement.

## Performance budget

- Read statements: one prefix check, no regex. Target: a few microseconds per query.
- Write statements: one extra `SELECT` per statement for the before-image, plus one `SELECT` per 500 touched rows at the end.
- A plain `wp post update` should not get measurably slower. A search-replace over 100,000 rows may take up to twice as long. Both are measured in the benchmark job, see [testing.md](testing.md).

## Security and privacy

- The journal holds copies of data, including data the user meant to delete. Retention is short by default, `wp undo prune <id>` removes one entry, and the README says so plainly.
- No new attack surface on the website: there is no admin screen, no REST route, no front-end code. Everything runs inside the WP-CLI process.
- Restoring writes to the database with the same privileges WP-CLI already has.

## Open questions

These have to be answered by a spike before the architecture above is final.

1. ~~Which WP-CLI hook starts and stops recording?~~ Answered from WP-CLI's `Runner.php` and `Subcommand.php`: `before_run_command` plus a shutdown function, see [When](#when). The spike only has to confirm it with a command that calls `WP_CLI::error()` halfway.
2. Does `DELETE ... LIMIT n` without `ORDER BY` touch the same rows that `SELECT ... LIMIT n` with the same `WHERE` returns?
3. With `innodb_autoinc_lock_mode = 2`, are IDs of a multi-row `INSERT` from one statement consecutive in practice? (MySQL documents that they may not be.)
4. Can excluding the `cron` option break an undo of `wp cron event` commands?
5. ~~Do common drop-ins keep the `query` filter?~~ Yes for HyperDB, LudicrousDB and Query Monitor (read from their source). Other drop-ins may not: `wp undo status` runs a test query and reports whether the filter fired.
6. ~~Can `WP_CLI_UNDO=0` be read early enough?~~ Yes: `getenv()` and the runner's extra config are available in `before_run_command`, before any filter is registered.
