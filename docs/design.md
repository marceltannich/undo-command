# Design

This document describes how `wp undo` records and reverts database changes, and why it works this way. It is written before the code. Where an assumption has not been verified yet, it is marked **[verify]** and listed again under [Open questions](#open-questions). The assumptions that matter for 1.0.0 were checked with experiments against MySQL 8.0.37 and MariaDB 10.6.28, WordPress 7.1 and WP-CLI 2.12; their results are described in the sections they affect. The lifecycle experiments (start, close, `wp eval`, cron) and the `wp db` commands were checked again on WP-CLI 3.0.1 with MySQL 8.0.37.

## Scope of 1.0.0

This document describes the full design, so that 1.0.0 does not block later steps. The first release implements only part of it; [roadmap.md](roadmap.md) decides what is in a release. For 1.0.0:

- Single sites only. The journal schema already has `blog_id` so multisite can follow without a migration.
- Statements handled: single-table `UPDATE` and `DELETE` without `LIMIT`, single-row `INSERT`, single-row `INSERT ... ON DUPLICATE KEY UPDATE`. Every other class in the table below marks the entry partial, including `UPDATE` or `DELETE` with `LIMIT`, `REPLACE`, multi-row inserts and transaction control.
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
- SQLite. The SQLite integration translates queries, and the statement handling below assumes MySQL syntax. `wp undo enable` refuses on it (see [Whether](#whether)). It may be added later.

## Overview

```
wp <command>
   │
   ├─ package file loads ──────► Recorder::register()  shutdown closer, idle until recording
   │
   ├─ WordPress loaded ────────► Recorder::start()     after_wp_load: enabled? add filter
   │
   ├─ $wpdb->query( $sql )
   │     └─ 'query' filter ───► Recorder::observe()    classify, read before-image
   │     └─ MySQL runs the statement
   │
   ├─ next query / shutdown ──► Recorder::settle()     inserted IDs, rows affected check
   │
   └─ shutdown ────────────────► Recorder::finish()    read after-images, close entry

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

#### Start

Recording starts in WP-CLI's `after_wp_load` hook, which `Runner::load_wordpress()` fires once WordPress has loaded, after `init` and `wp_loaded`. At that point `$wpdb` exists, and queries made while WordPress loaded (plugins writing options on `init`, for example) are behind us and not recorded.

`after_wp_load` is used instead of `before_run_command` because of `wp eval` and `wp eval-file`. They are declared `@when before_wp_load` and load WordPress inside the command. For them, `before_run_command` fires before `$wpdb` exists, so a recorder that starts there records nothing, while `after_wp_load` fires afterwards and before the code they run. For every other command that loads WordPress, `after_wp_load` fires before `before_run_command`, so nothing is lost by the change. Commands that never load WordPress, such as `wp db query`, never reach `after_wp_load` and are not recorded. This order is the same on WP-CLI 2.12 and 3.0.1.

#### One recording per process

`WP_CLI::runcommand()` with `launch => false` runs another command inside the current process. It fires `before_run_command` again, but there is no generic hook after it, so a depth counter could never count down. A single flag is used instead: once recording has started, nothing starts it again, and nested commands stay in the outer entry. With `launch => true` the nested command is a new process and gets an entry of its own.

#### The entry while the command runs

The entry row is created with status `recording` as soon as the command has something to record: its first row, or its first reason to be partial. A command that only reads, or whose only writes are excluded (see [Excluded writes](#excluded-writes)), creates no entry.

Before-images are written to the journal in batches of up to 500 rows while the command runs, not held until the end. Memory stays bounded for large commands, and an entry whose process dies still holds what was recorded until then.

Journal writes share the connection with the command. While a transaction that the command opened is still open, they wait; otherwise a `ROLLBACK` by the command would remove them as well.

#### Close

The entry is closed in a shutdown function, not in an `after_invoke` hook: WP-CLI only offers `after_invoke:<command name>`, there is no generic variant, and a command that ends with `WP_CLI::error()` or `WP_CLI::halt()` exits without reaching it.

A shutdown function registered when recording starts runs and can still use `$wpdb` after a normal end, `WP_CLI::error()` (exit code 1), `exit(0)`, `exit(3)`, `WP_CLI::halt(4)`, `wp_die()`, an unknown subcommand and a nested `runcommand()`. It does not run after a PHP fatal error. Which errors are fatal depends on the WP-CLI version:

- On WP-CLI 2.x: an uncaught `Error` (such as an undefined function), an uncaught exception, and memory exhaustion. WP-CLI 2.12 catches only `WP_CLI\Exception`.
- On WP-CLI 3: an uncaught `Error` and memory exhaustion. WP-CLI 3 catches every `\Exception` in `Runner::run_command()` and turns it into `WP_CLI::error()` with exit code 1, so the closer runs as after any other error.

WordPress registers its fatal error handler earlier, while it loads; that handler ends in `wp_die()`, WP-CLI turns that into `WP_CLI::error()`, which calls `exit`, and `exit` inside a shutdown function stops every shutdown function after it.

So the closer is registered when the package file loads, before WordPress, and defers itself:

- On shutdown, it checks `error_get_last()`. After a fatal error it closes the entry at once, before the WordPress handler runs. WordPress's `shutdown` action does not run in that case either, so nothing is missed.
- Otherwise it registers itself again, which puts it at the end of the queue, after WordPress's `shutdown` action. Writes made in that action are recorded; WordPress 6.9 and newer runs `_wp_cron()` there.
- After memory exhaustion it raises `memory_limit` by a fixed margin to finish its work, and sets the original value back before it returns. On WP-CLI 2.12 both are needed: without the reset, the exit code changed from 255 to 1. On WP-CLI 3.0.1 the process exits with code 1 after memory exhaustion with and without the package, and the closer finished without the raise in the experiment. That was observed, not guaranteed, so the closer raises and resets the limit on every version.
- If the command left a transaction open (a `START TRANSACTION`, `BEGIN` or `SET autocommit = 0` without a matching `COMMIT` or `ROLLBACK`), the closer sends `ROLLBACK` and drops the rows recorded since the transaction started, then writes to the journal. Without this, the journal write becomes part of the open transaction and is rolled back with it when the connection closes. For the user's data the outcome is the same as without the package: MySQL rolls back an open transaction when the connection closes.
- It never calls `exit`, so it neither stops other shutdown functions nor changes the exit code. In every case tested, the exit code was the same with and without the package.

When recording is off, the closer returns at once.

#### When the closer does not run

The entry then keeps status `recording` and is never restored (see [Order of checks](#order-of-checks)). Writes the command made before it stopped stay committed. This happens when:

- the process receives a signal: `SIGINT` (Ctrl+C), `SIGTERM`, `SIGHUP` or `SIGKILL`. No shutdown function runs. Handlers through `pcntl` could cover `SIGINT` and `SIGTERM`, but they would change how Ctrl+C behaves for every command, so 1.0.0 does not install them.
- a shutdown function that runs between the closer's first and second turn calls `exit`.
- memory runs out again inside the closer, beyond the margin.
- on WP-CLI 3, a PHP fatal error happens while the command runs in an interactive terminal. WP-CLI 3 registers its own shutdown function before any package loads. After a fatal error it asks whether to run the command again with `--skip-plugins --skip-themes`. If the user answers no, the process exits with code 0, and neither the package's closer nor WordPress's fatal error handler runs. If the user answers yes, or `WP_CLI_ERROR_RERUN=yes` is set, the command runs again in a child process. That run is an entry of its own and repeats the writes the first run made before the error; the first process's closer does not run. In both cases the first entry keeps status `recording`. Without a terminal there is no prompt, and the closer runs as after any fatal error. No hook that runs before this exit was found, and an exception handler as a workaround recursed and changed the error message, so 1.0.0 does not try to intercept it. The exit codes were the same with and without the package.

Such an entry keeps status `recording` for good. The package does not guess whether its process is still alive: a process id says nothing on another machine, and a long search-replace can run for hours. `wp undo list` shows it as `recording`, `wp undo revert` refuses it with exit code 3, and `wp undo prune` can delete it.

### Whether

Recording is opt-in per site and then always on:

- `wp undo enable` stores the option `undo_command_enabled` in the site's database. On multisite it is a network option, because the journal is shared by the network. Storing it in the database, not in a file on one machine, means every person, script and agent that runs WP-CLI against the site is recorded, as long as the package is installed where they run it.
- `WP_CLI_UNDO=0` in the environment, or in the `env` section of a `wp-cli.yml` (read from the runner's extra config, as WP-CLI does for `WP_CLI_AUTOCORRECT`), skips one invocation or one project.
- Without `enable`, the package registers no filter at all. The only work left is the idle shutdown closer.

In 1.0.0:

- `wp undo enable` first checks that it can work on this site, then creates the journal tables (see [The journal](#the-journal)), checks that both match the definition, and only then stores the option. If any step fails, the option is left as it was. Running it again is safe: it creates a missing table, leaves a matching one alone, refuses a table that does not match, and reports that recording was already on.
- It refuses, with exit code 1 and before it creates anything, on multisite (`is_multisite()`) and on any database connection that is not MySQL or MariaDB. The test is positive: `$wpdb->dbh` must be a `mysqli` object. Core's `wpdb` passes it. Drop-ins that keep a `mysqli` connection in `$wpdb->dbh` should pass it too; no drop-in other than SQLite is tested. The SQLite Database Integration drop-in does not pass it. When the drop-in is recognised (the constant `DATABASE_TYPE` or `DB_ENGINE` set to `sqlite`, or `$wpdb` an instance of `WP_SQLite_DB`), the error names SQLite. The check runs inside WordPress and uses no WP-CLI helper, so it is the same on WP-CLI 2.8 and 3.
- The option `undo_command_enabled` holds the string `1` and is not autoloaded. Recording is on only when the option exists with exactly that value. `enable` replaces any other value with `1`. If the value `1` was set by hand and is autoloaded (as `wp option update` does), `enable` turns autoload off with one `UPDATE` and never deletes the option, so recording is not off for a moment.
- `wp undo disable` asks for confirmation, then deletes the option. The journal tables and their rows stay. When recording is already off, it says so, asks nothing and exits 0; it does not refuse on multisite.

Queries that the recorder does not see are not recorded. The `wp db` commands that send SQL themselves either use the `mysql` client, or, on WP-CLI 3 without a client, `$wpdb` before WordPress has loaded and before recording starts. A plugin that opens its own `mysqli` connection bypasses `$wpdb` too. The first case is described in [Commands that bypass `$wpdb`](#commands-that-bypass-wpdb). The second cannot be detected and is documented.

### Classifying a statement

The filter receives SQL as a string. A full SQL parser is not needed and would be a liability. The statements that matter come in a small number of shapes, most of them generated by `wpdb` helpers. Each statement is put in one of these classes:

| Class | Example | Handling |
| --- | --- | --- |
| Read | `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN` | Ignored. Must stay cheap: a prefix check, no regex on the whole string. |
| Single-table update | `UPDATE wp_posts SET ... WHERE ...` | Before-image by `WHERE` |
| Single-table delete | `DELETE FROM wp_postmeta WHERE ...` | Before-image by `WHERE` |
| Insert | `INSERT INTO wp_posts (...) VALUES (...)` | Primary keys recorded after it ran |
| Upsert | `INSERT ... ON DUPLICATE KEY UPDATE`; `REPLACE INTO` in a later release (see [Upserts](#upserts)) | Before-image by unique key values |
| Schema | `CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME` | Not undoable, entry becomes partial |
| Transaction control | `START TRANSACTION`, `BEGIN`, `SET autocommit = 0`, `COMMIT`, `ROLLBACK`, `SAVEPOINT`, `RELEASE SAVEPOINT`, `XA` | See [Transactions inside a command](#transactions-inside-a-command) |
| Anything else | Multi-table `UPDATE ... JOIN`, `DELETE t1, t2 FROM ...`, `INSERT ... SELECT`, `REPLACE`, `LOAD DATA`, `SET NAMES` | Not undoable, entry becomes partial |

Classification works on a masked copy of the statement. String literals (single and double quotes, with `\'` and `''` escapes) and backtick-quoted identifiers keep their quote characters but have their content replaced, and comments (`/* */`, `#`, and `--` followed by whitespace, a control character or the end) become spaces. A `WHERE` inside a string is then never mistaken for a keyword. The copy has the same byte length as the original, so text found in the copy, such as the `WHERE` clause, is cut from the original at the same offsets. The masking step is the one piece of SQL handling that has to be exactly right, so it gets the largest test set (see [testing.md](testing.md)).

Masking is a scanner that walks the string with `strcspn()` from one quote or comment character to the next, not a regular expression. The obvious masking regex returned `NULL` on a 1 MB `UPDATE` (JIT stack or recursion limit), and an unrolled possessive pattern failed at 16 MB (backtrack limit). The scanner handled 16 MB in 138 ms in that experiment. Statements of that size are real: a search-replace in SQL mode or a large serialized option.

Time grows with the number of tokens, not with the number of bytes: a 16 MB string literal is one token, a 16 MB `IN` list millions. Runs of whitespace, digits, string literals and commas are passed over in one `strspn()` call, and the masked copy and unescaped values are built by appending to one string, not from an array of pieces. A unit test classifies a 1 MB and a 16 MB statement with one large literal (under 2 seconds each), and eight token-dense 16 MB statements (under 10 seconds each): an `IN` list of empty strings, many empty comments, one value of `\n` escapes, an `IN` list of numbers, deep parentheses, an `IN` list of identifiers, an `IN` list of qualified identifiers (`wp_posts.a`) and an `a=1 OR a=1 ...` chain. For every statement, memory grows by less than 5 times its size.

Reads are detected before masking, by the first word after leading whitespace and comments: `SELECT`, `SHOW`, `DESCRIBE`, `DESC` or `EXPLAIN`, followed by a byte that cannot be part of an identifier. `EXPLAIN ANALYZE` and `DESCRIBE ANALYZE` run the statement and are not reads; nor are `WITH ...` and a statement that starts with `(`. The rest of a read is not scanned, because reads are by far the most frequent statements. So an executable comment inside a `SELECT` stays a read, and so does a `SELECT` that calls a stored function or reads a sequence (`NEXTVAL()`, `NEXT VALUE FOR`): rows such a function writes are not recorded.

The `WHERE` of an update or delete is run a second time, as the before-image query. The classifier refuses a `WHERE` (the statement becomes "anything else") when it contains:

- a user or system variable, including a bare `@`, or `:=`;
- a clock word without parentheses, such as `CURRENT_TIMESTAMP`;
- a sequence: `NEXT VALUE FOR`, `PREVIOUS VALUE FOR`, or a `NEXTVAL`, `CURRVAL` or `LASTVAL` column after a `.`;
- a name followed by `(` that is not on a short list of keywords (`IN`, `EXISTS`, `NOT`, `SELECT` and the like) and deterministic built-in functions without side effects (such as `CONCAT`, `LOWER`, `IFNULL`, `COUNT`). `RAND()`, `NOW()`, `UUID()`, `SLEEP()`, `NEXTVAL()`, qualified names such as `db.f()` and stored functions are not on the list;
- `UNION`, `INTO`, `FOR`, `LOCK`, `PROCEDURE`, `WINDOW`, `GROUP` or `HAVING` outside parentheses, which belong to a `SELECT`; inside a subquery they are accepted.

A `LIMIT`, `OFFSET` or `FETCH` anywhere in the `WHERE`, also inside a subquery, adds the reason `limit`, because a second run need not pick the same rows. Views referenced in a subquery are not inspected: a view that calls a function with side effects is not detected.

In `SET` and `ON DUPLICATE KEY UPDATE`, the after-image is read back from the table, so built-ins that give a different value on every call but write nothing (`NOW()`, `RAND()`, `UUID()` and similar) are accepted, as are user variables. A call of anything else (stored functions, `NEXTVAL()`, `SLEEP()`, `GET_LOCK()`), `NEXT VALUE FOR`, a sequence column, `:=` and a bare `@` make the statement "anything else". `ORDER BY`, with or without `LIMIT`, gets the same check: the server evaluates it for every row, so a stored function there could write rows that are not recorded.

The masking assumes the server's default quoting: backslash escapes on, `ANSI_QUOTES` off, and a connection character set in which the byte `0x5C` is never part of a multibyte character (true for `utf8`, `utf8mb4` and `latin1`).

#### What the classifier returns

`Statement::parse()` returns an immutable object with:

| Getter | Content |
| --- | --- |
| `get_class()` | One of `read`, `update`, `delete`, `insert`, `upsert`, `schema`, `transaction`, `other` |
| `get_table()` | Table name of an update, delete, insert or upsert, unquoted, prefix as written; otherwise null |
| `get_where()` | The `WHERE` condition, cut from the original text without the keyword, before any `ORDER BY`, `LIMIT`, `OFFSET`, `FETCH` or `;`, with surrounding whitespace and comments removed. Callers always wrap it in parentheses. Null when there is no `WHERE` |
| `get_set_columns()` | Distinct target columns of an update's `SET` or an upsert's `ON DUPLICATE KEY UPDATE` |
| `get_columns()`, `get_values()` | Column list and single-row values of an insert or upsert, in the same order. Strings are unescaped, numbers are returned as written (never cast, so no precision is lost), `NULL` is null |
| `get_transaction()` | `open`, `close` or null; see below |
| `get_reasons()` | Why the entry becomes partial |

`get_transaction()` is:

- `open` for `START TRANSACTION`, `BEGIN`, `COMMIT AND CHAIN`, `ROLLBACK AND CHAIN`, every `XA` statement, and `SET autocommit` to 0, `OFF` or any other value.
- `close` for `COMMIT`, `ROLLBACK`, and `SET autocommit` to 1 or `ON` in one of six plain session spellings: `autocommit`, `SESSION autocommit`, `LOCAL autocommit`, `@@autocommit`, `@@session.autocommit` and `@@local.autocommit`.
- `open` for every other `SET` that names `autocommit`: `SET GLOBAL`, `PERSIST` or `PERSIST_ONLY autocommit`, the `@@global.` and `@@persist.` forms, spaces around the `.`, and names in backticks or quotes (MariaDB accepts `@@session.'autocommit'`).
- null otherwise, including `SAVEPOINT` and `ROLLBACK TO SAVEPOINT`.

When unsure it is `open`. Journal writes then wait, and the closer's `ROLLBACK` does nothing.

Only an update, delete, insert or upsert with no reasons is recorded row by row. Any reason marks the entry partial with exactly those reasons. The classifier produces five:

- `schema`: every schema statement.
- `transaction`: every transaction control statement.
- `limit`: an `UPDATE` or `DELETE` with `LIMIT`, `OFFSET n ROWS` or `FETCH FIRST|NEXT n ROWS` (MariaDB), at the end of the statement or inside a subquery of its `WHERE` (see [`LIMIT`](#limit)). The class, table and `WHERE` stay. `ORDER BY` without `LIMIT` adds no reason.
- `unsupported_statement`: every statement of class `other`.
- `parse_failure`: a `preg_*` call on the statement failed. The classifier runs none, and a unit test checks that; the reason is kept so that any future pattern has a defined outcome. It never makes a statement count as a read.

A read has no reason.

#### Shapes that are "anything else" in 1.0.0

- `UPDATE` or `DELETE` on more than one table: joins, `UPDATE a, b`, `DELETE t1, t2 FROM`, `DELETE t1 FROM ... JOIN`, `DELETE ... USING`.
- A table alias, a `database.table` name or a `PARTITION (...)` clause.
- A `SET` column qualified by anything other than the table itself.
- `INSERT` without `INTO`, without a column list, with `SET`, with `SELECT`, with more than one row, with a row alias (`AS new`), with `IGNORE` or `DELAYED`, or with a column count that differs from the value count.
- `INSERT` values that are not plain literals: functions, expressions, `DEFAULT`, `TRUE`, `FALSE`, hex and bit literals, charset introducers such as `_utf8mb4'x'`, and adjacent strings such as `'a' 'b'`.
- `REPLACE` (see [Upserts](#upserts)).
- `RETURNING` (MariaDB).
- A `WHERE` that may select other rows or have a side effect when it runs again (see above), or that contains `UNION`, `INTO`, `FOR`, `LOCK`, `PROCEDURE`, `WINDOW`, `GROUP` or `HAVING` outside parentheses.
- `SET`, `ON DUPLICATE KEY UPDATE` or `ORDER BY` expressions that call stored functions, sequences or built-ins with side effects, or use `:=` (see above).
- `SET` statements that do not assign `autocommit`, such as `SET NAMES` and `SET SESSION sql_mode`; a single `@` is a user variable, not `autocommit`.
- `BEGIN NOT ATOMIC` (a MariaDB compound statement), `WITH ...`, `LOAD DATA`, `HANDLER`, `CALL`, `DO`, `LOCK TABLES`, and every statement that starts with an unknown word or with `(`.
- An unterminated literal, quoted identifier or comment, unbalanced parentheses, and any text after a `;` other than whitespace and comments.
- An executable comment (`/*! ... */`, or `/*M! ... */` on MariaDB) anywhere in a statement that is not a read, because the server runs its content.

An unknown statement is never ignored. When in doubt, the entry becomes partial.

### Before-images

For an update or delete, the package reads the rows the statement is about to change, with the statement's own table and `WHERE` clause:

```sql
-- statement
UPDATE wp_posts SET post_content = REPLACE(post_content, 'a', 'b') WHERE post_content LIKE '%a%'
-- before-image query
SELECT ID, post_content FROM wp_posts WHERE post_content LIKE '%a%'
```

- For an update, only the primary key and the columns in the `SET` list are stored. For a delete, the whole row is stored.
- A row that the command already touched keeps its first before-image. Later writes to the same row in the same command do not replace it, because the undo has to go back to the state before the command, not before the last statement.
- Reading the before-image runs inside the `query` filter, so it would trigger the filter again. A re-entrancy guard skips the package's own queries.
- `ORDER BY` without `LIMIT` does not change which rows are written and is left out of the before-image query.

#### `LIMIT`

In 1.0.0, an `UPDATE` or `DELETE` with `LIMIT` marks the entry partial with the reason `limit`. A `SELECT ... LIMIT n` with the same `WHERE` does not reliably read the rows the write changes:

- Even in one session, without other writers, MySQL 8.0 and MariaDB 10.6 picked different rows. When a secondary index covers the columns the `SELECT` reads, the `SELECT` walks that index while the write walks the primary key. `UPDATE wp_posts SET post_status = ... WHERE post_date < ... LIMIT 10` matched its before-image in 0 of 30 runs. Reading `SELECT *` instead matched in most shapes, but not on MySQL when a covering index can serve `*`.
- `ORDER BY` on a column with equal values picked different rows in 9 to 15 of 30 runs.
- `ORDER BY` on the primary key, followed by `LIMIT`, matched in 30 of 30 runs on both databases. Supporting `ORDER BY <all primary key columns> LIMIT n` is a candidate for a later release.

WordPress core and WP-CLI's own commands produce no `UPDATE` or `DELETE` with `LIMIT`. `search-replace` reads with `ORDER BY <primary key> LIMIT` and then updates by primary key, which is supported.

#### Checking the result

When a statement is settled (see [Inserts](#inserts)), `rows_affected` is compared with the before-image of that statement:

- `DELETE`: `rows_affected` must equal the number of rows in the before-image, and every one of those rows must be gone, checked with one `SELECT` by primary key.
- `UPDATE`: `rows_affected` must not be larger than the number of rows in the before-image. It can be smaller, because MySQL counts only rows whose values changed: `wpdb` connects without the `CLIENT_FOUND_ROWS` flag. That is read from `wpdb`'s connection code, and an integration test pins it on both databases.
- `INSERT ... ON DUPLICATE KEY UPDATE`: `rows_affected` must be 1 when the before-image found no row, and 0 or 2 when it found one.

Any other result marks the entry partial with the reason `rows_mismatch`.

#### Between the read and the write

The before-image read and the write are two statements, and another process can change rows between them. The experiments showed this for every strategy that works with autocommit, also without `LIMIT`: a before-image of 4 rows, then a `DELETE` that removed 5. `SELECT ... FOR UPDATE` does not help under autocommit, because the lock is released when the `SELECT` ends. Only a transaction around the read and the write closes the gap, and the package cannot open one around a statement that belongs to the user's command.

The check above catches every case in which the number of rows differs. It cannot catch an exact swap, where one row stops matching and another starts matching between the read and the write. This is a documented limitation.

### Upserts

`INSERT ... ON DUPLICATE KEY UPDATE` is what `add_option()` and `update_option()` produce, so it has to be supported in 1.0.0. The values of the table's unique keys are taken from the `VALUES` list (single-row statements only), and the existing row, if any, is read by those values. Afterwards the row is either new (undo deletes it) or changed (undo restores the before-image). Multi-row upserts make the entry partial in 1.0.0.

`REPLACE` is classified as "anything else" in 1.0.0 and makes the entry partial. It is not an update in place: MySQL deletes every row that collides with the new row on the primary key or on any unique key, which can be more than one row, and then inserts a new row, with a new auto-increment ID when none was given. Restoring it needs a before-image by every unique key of the table and an undo that both deletes the new row and re-inserts the deleted ones. That belongs to the release that adds `REPLACE` (see [roadmap.md](roadmap.md)).

### Inserts

The primary key of an auto-increment insert is only known after MySQL ran it. MySQL has already finished statement N when the filter sees statement N+1, so at that point the package reads `$wpdb->insert_id` and `$wpdb->rows_affected` for statement N and runs the checks in [Checking the result](#checking-the-result). The same happens once more in the closer.

Multi-row inserts make the entry partial in 1.0.0. A multi-row insert into an auto-increment table receives consecutive IDs starting at `insert_id` as long as `innodb_autoinc_lock_mode` is 0 or 1, or the statement is a "simple insert". Whether that holds in practice for mode 2 (the default in MySQL 8) is left open until a release adds multi-row inserts; if it does not, the inserted rows have to be found by their values instead.

### After-images

When the command ends, every touched row is read once more by primary key. That is the state the command left behind and the reference for conflict detection. Reading it once at the end, instead of after every statement, is cheaper, and what matters for conflicts is whether the row changed after the command.

It has a limit that no read at the end can avoid: if another process (a browser request, a cron run, another WP-CLI command) changes a touched row while the command is still running, the after-image already contains that change. The change is then attributed to the command. An undo sees no conflict and writes the before-image back, which removes the other process's change as well. Reading after every statement would only narrow the window, not close it, so 1.0.0 keeps the single read and documents the limitation. For the `cron` option, where this is most likely, the package checks for it (see [Scheduled events](#scheduled-events)).

### Primary keys

Rows are identified by primary key, read once per table with `SHOW KEYS ... WHERE Key_name = 'PRIMARY'` and cached for the command. All WordPress core tables have one. Writes to a table without a primary key make the entry partial; the rows cannot be matched again reliably.

### Excluded writes

Some writes should not be part of an undo, because restoring them is pointless or harmful:

- the package's own journal tables, including the statements that create them
- the package's own option `undo_command_enabled`, so that undoing `wp undo disable` cannot turn recording back on
- transients: `wp_options` rows whose `option_name` starts with `_transient_` or `_site_transient_`

The list is fixed in 1.0.0. Excluded writes are counted and shown in `wp undo show`, so it is visible that they happened. A command whose only writes are excluded creates no entry and prints no "Recorded as" line. Read-only commands do write an excluded row: WordPress 6.9 and newer runs `_wp_cron()` on shutdown, which sets the `doing_cron` transient.

### Scheduled events

The `cron` option is recorded like any other row. Excluding it was tested and breaks undo without any warning:

- the undo of `wp cron event schedule` leaves the event scheduled;
- the undo of `wp cron event unschedule` or `delete` does not bring a plugin's event or a single event back (core's recurring events come back by themselves);
- the undo of `wp cron event run` loses a single event;
- the undo of `wp post delete` on a scheduled post restores the post as `future` without its `publish_future_post` event, so it never publishes.

Recording it has a cost. Any WP-CLI command can start a WP-Cron run through `_wp_cron()` on shutdown, core has an hourly event, and sites with Action Scheduler run cron every minute. Each run rewrites `cron`, so an entry that includes `cron` usually conflicts within minutes to an hour, and with `abort` the whole entry can no longer be undone. A conflict is safe; a silent wrong restore is not. An event-level comparison of `cron` is a candidate for a later release.

Commands seen writing `cron`: `cron event schedule`, `unschedule` and `delete` (one write), `cron event run` (two writes for a recurring event), `post create` with a future or publish status, and `post update` or `post delete` on a scheduled post. Not seen writing it: `option update`, `post create` as draft, `user create`, `term create`, `plugin activate`, `plugin deactivate`, `cache flush`, `rewrite flush`, `post list`.

Because `cron` is the row another process most likely changes during a command (see [After-images](#after-images)), the package keeps the last value this process wrote to it, taken from the `add_option_cron` and `update_option_cron` actions. When the entry closes, that value is compared with the after-image of `cron`. If they differ, another process wrote `cron` during the command, and the entry is marked partial with the reason `cron_changed_during_command`. The experiment showed why: without the check, an undo puts back an event that another process has already run.

### Transactions inside a command

In 1.0.0, transaction control marks the entry partial with the reason `transaction`. Two rules apply from the first release anyway, because they protect the journal itself:

- Journal writes wait while a transaction the command opened is open (see [The entry while the command runs](#the-entry-while-the-command-runs)).
- A transaction still open when the command ends is rolled back by the closer before it writes to the journal (see [Close](#close)).

For a later release: if a command opens its own transaction and rolls it back, the recorded before-images belong to writes that never happened. On `ROLLBACK`, the rows recorded since the matching `START TRANSACTION` are dropped from the entry. `ROLLBACK TO SAVEPOINT` stays partial, because tracking nested savepoints is not worth the complexity yet.

### Commands that bypass `$wpdb`

`db query`, `db import`, `db reset`, `db drop`, `db clean` and `db cli` send SQL without the recorder seeing it. Checked on WP-CLI 3.0.1 with and without a `mysql` client on `PATH`:

- Run as a command of its own, `db query` and `db import` do not load WordPress, so `after_wp_load` does not fire and recording does not start. With a client, the statements go to the client. Without one, WP-CLI 3 sends them through a bare `$wpdb`: they pass the `query` filter, but no recorder is listening. `before_invoke` fires in both cases. Through `$wpdb`, `db query` sends `SET SESSION sql_mode` first and then each statement; `db import` sends `SET autocommit = 0`, the `unique_checks` and `foreign_key_checks` switches, the dump and `COMMIT`. WP-CLI 2.x has no fallback and always uses the client.
- `db cli` exits with code 1 without a client.
- `db clean` is declared `@when after_wp_load`. Recording starts, and then it drops tables through the client. This is read from the source and was not run.
- Inside a recorded process, for example through `WP_CLI::runcommand()` with `launch => false` in `wp eval`, `before_invoke` fires while recording runs. Without a client, `db query` and `db import` reuse the global `$wpdb`, so their statements are classified like any other: an `UPDATE` is recorded and an import makes the entry partial. With a client, their writes go to the client and the entry misses them without a trace.

For all six, the package registers a `before_invoke` hook that prints one line, whether or not a client is used:

```
Note: wp db query is not recorded and cannot be undone.
```

It never blocks the command.

When `before_invoke` fires for `db query`, `db import`, `db reset`, `db drop`, `db clean` or `db cli` after recording has started in the same process, the entry becomes partial with the reason `bypass_command`, with or without a `mysql` client. This covers a nested `runcommand()` and `db clean`, and turns the silent gap above into a visible one.

## The journal

Two tables, created by `wp undo enable`, never during a recorded command. A `CREATE TABLE` in the middle of a command would commit any transaction the command has open, and the first entry would depend on the user having the right to create tables at that moment. On multisite they use the base prefix and a `blog_id` column, so one journal covers the network. The comments in the definition below are documentation and are not sent to the server.

`enable` does not use `dbDelta()`. On a table that already exists under a journal name, `dbDelta()` alters it to fit: it shortened a `varchar(255)` column to `varchar(20)` and cut the data when strict mode was off, and it accepted a view, a table without `AUTO_INCREMENT`, a different primary key and a MyISAM table. Instead, `enable` works in three steps:

1. **Inspect.** For each journal table that exists, it reads the structure from `information_schema` and compares it with the definition below:
   - `TABLE_TYPE` is `BASE TABLE` and `ENGINE` is `InnoDB`.
   - The same columns in the same order, with the same type, nullability and default. Integer display widths are ignored, so `bigint(20) unsigned` equals `bigint unsigned`. A `text` column may also be `mediumtext` or `longtext`: converting a table to utf8mb4 widens `text` so that it still holds as many characters. Every other type must match exactly. Defaults are read as each server writes them: MariaDB quotes string defaults and writes a missing default as the text `NULL`, MySQL returns SQL `NULL` for a missing default, so a string default `'NULL'` is a difference on both.
   - `EXTRA` is `auto_increment` on `id` and empty everywhere else. Anything else changes how a journal write behaves and is a difference: `ON UPDATE`, generated columns, invisible columns and expression defaults.
   - The same primary key and secondary keys with the same names, uniqueness and column order.
   - No CHECK constraint, no foreign key from the table or from another table to it, and no trigger on it.

   Extra columns or keys are a difference. Character set and collation are not compared. If any table differs, `enable` stops with exit code 1 before it creates anything, names the table and the first difference, and leaves the option as it was. It never alters, renames or drops an existing table. A table prefix that makes a journal table name longer than 64 characters is also refused with exit code 1, before anything is read or created. If a query against `information_schema` fails, `enable` stops with exit code 1, names the table and the database error, and does not treat the failure as "no such table" or "no trigger". `information_schema` only shows what the WordPress database user may see, so triggers and constraints that this user has no privilege to see are not detected.
2. **Create.** Each missing table is created with `CREATE TABLE IF NOT EXISTS ... ENGINE=InnoDB` and `$wpdb->get_charset_collate()`. Table names go through `Statement::quote_identifier()`.
3. **Verify.** Both tables are inspected again as in step 1. This catches a server that substituted another engine for InnoDB, and a second process that created a table at the same moment. Only then is the option stored. If this step fails, a table created in step 2 stays as it is, and the option is left as it was.

Table names are matched as the server matches them: exactly when `lower_case_table_names` is 0, without regard to case when it is 1 or 2. If more than one table matches a journal name, `enable` refuses.

If the option says recording is on but a journal table is missing (a database imported from another site, a table dropped by hand, the option set with `wp option update`), the recorder does not create it. It prints a warning that names `wp undo enable`, records nothing for that command, and never stops it.

1.0.0 stores no schema version. A release that changes the schema adds a version option then; a missing version option means the 1.0.0 schema.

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

Recording is a side effect on every command, so it must never be invisible. When a command closes an entry, the package prints one line with `WP_CLI::log()`: `Recorded as undo entry 17.` (or `Recorded as undo entry 17 (partial: size_limit).`). An entry exists only when there was something to record, so commands whose only writes are excluded print nothing. It is skipped when STDOUT is piped (`WP_CLI\Utils\isPiped()`), so `--format=json` output stays clean, and WP-CLI's `--quiet` hides it. Commands that only read print nothing. `--debug=undo` shows every recording decision.

### Retention and limits

Fixed defaults, not settings ("decisions, not options"):

| What | Value |
| --- | --- |
| Entries are kept for | 30 days |
| Size limit per entry | 256 MB of compressed rows |

1.0.0 has no filter and no constant to change them. Filters for the fixed values are on the [roadmap](roadmap.md) for a later release, if there is demand.

Pruning runs when a new entry is closed, never during a command. When an entry reaches the size limit, recording stops for the rest of the command, a warning is printed once, and the entry is marked partial with the reason `size_limit`. The command itself is never stopped: stopping a search-replace halfway would leave the site in a worse state than finishing it.

## Undoing

### Order of checks

1. The entry exists, belongs to this site and has status `ready`. A `partial` entry is never restored in 1.0.0 (exit code 3). An entry with status `recording` is never restored either (exit code 3): its command is still running, or its process ended without closing it (see [When the closer does not run](#when-the-closer-does-not-run)). `wp undo last` takes the most recent entry, whatever its status, and refuses it in the same way. It never skips to an older entry, because that would undo a different command than the one the user just ran.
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

- Read statements: one prefix check, no regex. Measured: about 0.1 microseconds per statement, against 0.3 to 0.6 for a full regex. On real read commands (`wp post list`, `wp option list`) the filter made no measurable difference (about 200 ms either way, median of at least 5 runs), and 20,000 `SELECT` statements stayed within noise.
- Write statements: one extra `SELECT` per statement for the before-image, one more by primary key per `DELETE` for the result check, one journal `INSERT` per 500 recorded rows, plus one `SELECT` per 500 touched rows at the end.
- A plain `wp post update` should not get measurably slower. A search-replace over 100,000 rows may take up to twice as long. Both are measured in the benchmark job, see [testing.md](testing.md).

## Security and privacy

- The journal holds copies of data, including data the user meant to delete. Retention is short by default, `wp undo prune <id>` removes one entry, and the README says so plainly.
- No new attack surface on the website: there is no admin screen, no REST route, no front-end code. Everything runs inside the WP-CLI process.
- Restoring writes to the database with the same privileges WP-CLI already has.

## Open questions

Questions 1 to 6 were the assumptions to check before the architecture was final; 7 and 8 were decisions about the public interface; 9 comes from WP-CLI 3.

1. ~~Which WP-CLI hook starts and stops recording?~~ Answered with corrections. A shutdown function closes the entry, but it has to be registered when the package loads and defer itself, because one registered in `before_run_command` does not run after a PHP fatal error. Recording starts on `after_wp_load`, not `before_run_command`, so that `wp eval` and `wp eval-file` are recorded. A single flag replaces the depth counter. See [When](#when). Re-checked on WP-CLI 3.0.1 with the same results, except that an uncaught exception is no longer fatal, memory exhaustion exits with code 1, and a fatal error in an interactive terminal can end the process before the closer runs (see [When the closer does not run](#when-the-closer-does-not-run)).
2. ~~Does `DELETE ... LIMIT n` without `ORDER BY` touch the same rows that `SELECT ... LIMIT n` with the same `WHERE` returns?~~ No, on MySQL 8.0 and MariaDB 10.6, even in one session. `LIMIT` makes the entry partial in 1.0.0. See [`LIMIT`](#limit).
3. With `innodb_autoinc_lock_mode = 2`, are IDs of a multi-row `INSERT` from one statement consecutive in practice? (MySQL documents that they may not be.) Deferred: multi-row inserts make the entry partial in 1.0.0. To be answered by the release that adds them.
4. ~~Can excluding the `cron` option break an undo of `wp cron event` commands?~~ Yes, silently. `cron` is recorded, and a change by another process during the command makes the entry partial. See [Scheduled events](#scheduled-events).
5. ~~Do common drop-ins keep the `query` filter?~~ Yes for HyperDB, LudicrousDB and Query Monitor (read from their source). Other drop-ins may not: `wp undo status` runs a test query and reports whether the filter fired.
6. ~~Can `WP_CLI_UNDO=0` be read early enough?~~ Yes: `getenv()` and the runner's extra config are available in `after_wp_load`, before any filter is registered.
7. ~~How should `wp undo list` and `wp undo revert` present an entry whose process ended without closing it?~~ Decided: it keeps status `recording` and is refused with exit code 3. See [When the closer does not run](#when-the-closer-does-not-run).
8. ~~Should `wp undo last` take the most recent entry and refuse it when it is not `ready`, instead of the most recent `ready` entry?~~ Decided: it takes the most recent entry and refuses it when it is not `ready`. See [Order of checks](#order-of-checks).
9. ~~In WP-CLI 3, `wp db query` and `wp db import` fall back to `$wpdb` when no `mysql` client is installed. Do their statements reach the recorder?~~ Not when they run as a command of their own: their statements pass the `query` filter, but WordPress does not load and `after_wp_load` does not fire, so recording never starts. Inside a recorded process they are recorded without a client and missed with one. The note prints in every case. See [Commands that bypass `$wpdb`](#commands-that-bypass-wpdb).
