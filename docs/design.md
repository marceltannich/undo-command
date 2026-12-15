# Design

This document describes how `wp undo` records and reverts database changes, and why it works this way. It is written before the code. Where an assumption has not been verified yet, it is marked **[verify]** and listed again under [Open questions](#open-questions). The assumptions that matter for 1.0.0 were checked with experiments against MySQL 8.0.37 and MariaDB 10.6.28, WordPress 7.1 and WP-CLI 2.12; their results are described in the sections they affect. The lifecycle experiments (start, close, `wp eval`, cron) and the `wp db` commands were checked again on WP-CLI 3.0.1 with MySQL 8.0.37.

## Scope of 1.0.0

This document describes the full design, so that 1.0.0 does not block later steps. The first release implements only part of it; [roadmap.md](roadmap.md) decides what is in a release. The first release, 0.1.0, is the scope below without `wp undo prune`. For 1.0.0:

- Single sites only. The journal schema already has `blog_id` so multisite can follow without a migration.
- Statements handled: single-table `UPDATE` and `DELETE` without `LIMIT`, single-row `INSERT` into a table whose primary key is made of integer columns, single-row `INSERT ... ON DUPLICATE KEY UPDATE` under the key rules in [Upserts](#upserts). Every other class in the table below marks the entry partial, including `UPDATE` or `DELETE` with `LIMIT`, `REPLACE`, multi-row inserts and transaction control.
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
   └─ shutdown ────────────────► Recorder::close()     read after-images, close entry

wp undo revert <id>                not recorded
   ├─ refusal and session checks, load entry, check status, later entries
   ├─ Restore_Plan::check()      every table and row can be restored exactly
   ├─ Conflicts::find()          current row == after-image ?
   └─ Restorer                   one transaction: lock, check again, write in reverse order, verify, commit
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

The entry row is created with status `recording` as soon as the command has something to record: its first row, or its first reason to be partial. An insert or upsert that will be recorded row by row has its row only after it ran, at the next statement, so the entry row is created already in its own `query` filter, before it is sent: a process killed right after it still leaves a `recording` entry. If that statement then inserts nothing (a duplicate key) and the entry holds nothing else at close, the closer deletes the entry row again, unless a transaction may be open, where the delete could be rolled back and the entry stays `recording`. Such an insert is recorded only when package queries may run in its filter, so this covers every recorded insert and upsert; the gap that stays is an entry row that cannot be written, which the "could not record" warning reports. A command that only reads, or whose only writes are excluded (see [Excluded writes](#excluded-writes)), creates no entry.

Journal rows (before-images and the rows of inserts) are held in memory across statements and written in batches of up to 500 rows or 4 MB (or less, to stay within `max_allowed_packet`) while the command runs, not held until the end. A batch is written as soon as it is full, every held row is written before a statement that may open a transaction (see [Transactions inside a command](#transactions-inside-a-command)), and the closer writes the rest. A command of many single-row writes, such as a search-replace, so sends one journal `INSERT` per 500 rows instead of one per statement: on MySQL with `sync_binlog = 1`, each journal `INSERT` under autocommit is a commit of its own, which cost more than all reads of the before-images together. Memory stays bounded for large commands. A process that dies before the closer runs loses the rows still held, up to 499 rows (or less than 4 MB); its entry keeps status `recording` and is never restored (see [When the closer does not run](#when-the-closer-does-not-run)).

Journal writes share the connection with the command. While a transaction that the command opened may still be open, they wait; otherwise a `ROLLBACK` by the command would remove them as well (see [Transactions inside a command](#transactions-inside-a-command)).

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
- If a transaction may still be open (see [Transactions inside a command](#transactions-inside-a-command); when the closer saw none, it also asks the server for `@@SESSION.autocommit`), it depends on how the command ended:
  - At a normal end, a shutdown function registered later may still commit the command's transaction, and a `ROLLBACK` would take that work away. So the closer sends neither `ROLLBACK` nor `COMMIT`: it writes the closing state of the entry into the open transaction, so that a later `COMMIT` commits the entry with the command's work. An entry row created at that moment exists only inside the transaction; after the final `ROLLBACK` it is created again unless the command committed it in between. It then registers one more shutdown function, which puts the final closing write at the end of the queue, after every shutdown function registered so far. That final write does what the connection's end would do anyway: it sends `ROLLBACK`, drops the rows recorded since the transaction started, writes the entry and sends `COMMIT`. If a later shutdown function committed in between, the `ROLLBACK` finds nothing to undo.
  - After a fatal error, WordPress's handler ends the process with `exit`, and no later shutdown function can commit. The closer sends `ROLLBACK` at once, writes and sends `COMMIT`.

  The `COMMIT` is needed because `SET autocommit = 0` outlives the `ROLLBACK`: without it the journal write would start a new transaction that nobody commits. For the user's data the outcome is the same as without the package: MySQL rolls back an open transaction when the connection closes. A shutdown function registered after the final closing write (from inside another shutdown function that runs after it) and committing the command's transaction is not covered.
- If the closer's `ROLLBACK` fails, it writes nothing more and sends no `COMMIT`: the entry keeps status `recording` and the warning says the command could not be recorded. The "Recorded as" line is printed only when the closing write is known to be committed: after the closer's own `COMMIT`, or when autocommit is on and no transaction can be open. A second closing write with unchanged values (two late writes within one second) is not an error.
- It never calls `exit`, so it neither stops other shutdown functions nor changes the exit code. In every case tested, the exit code was the same with and without the package.

When recording is off, the closer returns at once.

A shutdown function that is registered while the shutdown queue runs (for example from WordPress's `shutdown` action) comes after the closer's second turn. A write it makes reaches the filter after the entry was closed. It is not silent: the entry is written again with the reasons of that write and `recording_error`, without a warning, because the command's output is complete by then. If a transaction may be open at that moment, the same rule as at a normal end applies: nothing is rolled back, and the write waits for the final closing write at the end of the queue. A shutdown function registered while the command runs comes before the closer's second turn and is recorded like any other write.

#### When the closer does not run

The entry then keeps status `recording` and is never restored (see [Order of checks](#order-of-checks)). Writes the command made before it stopped stay committed. This happens when:

- the process receives a signal: `SIGINT` (Ctrl+C), `SIGTERM`, `SIGHUP` or `SIGKILL`. No shutdown function runs. Handlers through `pcntl` could cover `SIGINT` and `SIGTERM`, but they would change how Ctrl+C behaves for every command, so 1.0.0 does not install them.
- a shutdown function that runs between the closer's first and second turn calls `exit`.
- memory runs out again inside the closer, beyond the margin.
- on WP-CLI 3, a PHP fatal error happens while the command runs in an interactive terminal. WP-CLI 3 registers its own shutdown function before any package loads. After a fatal error it asks whether to run the command again with `--skip-plugins --skip-themes`. If the user answers no, the process exits with code 0, and neither the package's closer nor WordPress's fatal error handler runs. If the user answers yes, or `WP_CLI_ERROR_RERUN=yes` is set, the command runs again in a child process. That run is an entry of its own and repeats the writes the first run made before the error; the first process's closer does not run. In both cases the first entry keeps status `recording`. Without a terminal there is no prompt, and the closer runs as after any fatal error. No hook that runs before this exit was found, and an exception handler as a workaround recursed and changed the error message, so 1.0.0 does not try to intercept it. The exit codes were the same with and without the package.

Such an entry keeps status `recording` for good. The package does not guess whether its process is still alive: a process id says nothing on another machine, and a long search-replace can run for hours. `wp undo list` shows it as `recording`, `wp undo revert` refuses it with exit code 3, and retention deletes it after 30 days (`wp undo prune`, planned, will delete it earlier).

### Whether

Recording is opt-in per site and then always on:

- `wp undo enable` stores the option `undo_command_enabled` in the site's database. On multisite it is a network option, because the journal is shared by the network. Storing it in the database, not in a file on one machine, means every person, script and agent that runs WP-CLI against the site is recorded, as long as the package is installed where they run it.
- `WP_CLI_UNDO=0` in the environment, or in the `env` section of a `wp-cli.yml` (read from the runner's extra config, as WP-CLI does for `WP_CLI_AUTOCORRECT`), skips one invocation or one project. The environment wins: `WP_CLI_UNDO=1` in the environment records a command although `wp-cli.yml` says `0`.
- Without `enable`, the package registers no filter at all. The only work left is the idle shutdown closer.

In 1.0.0:

- `wp undo enable` first checks that it can work on this site, then creates the journal tables (see [The journal](#the-journal)), checks that both match the definition, and only then stores the option. If any step fails, the option is left as it was. Running it again is safe: it creates a missing table, leaves a matching one alone, refuses a table that does not match, and reports that recording was already on.
- It refuses, with exit code 1 and before it creates anything, on multisite (`is_multisite()`) and on any database connection that is not MySQL or MariaDB. The test is positive: `$wpdb->dbh` must be a `mysqli` object. Core's `wpdb` passes it. Drop-ins that keep a `mysqli` connection in `$wpdb->dbh` should pass it too; no drop-in other than SQLite is tested. The SQLite Database Integration drop-in does not pass it. When the drop-in is recognised (the constant `DATABASE_TYPE` or `DB_ENGINE` set to `sqlite`, or `$wpdb` an instance of `WP_SQLite_DB`), the error names SQLite. The check runs inside WordPress and uses no WP-CLI helper, so it is the same on WP-CLI 2.8 and 3.
- The option `undo_command_enabled` holds the string `1` and is not autoloaded. Recording is on only when the option exists with exactly that value. `enable` replaces any other value with `1`. If the value `1` was set by hand and is autoloaded (as `wp option update` does), `enable` turns autoload off with one `UPDATE` and never deletes the option, so recording is not off for a moment.
- `wp undo disable` asks for confirmation, then deletes the option. The journal tables and their rows stay. When recording is already off, it says so, asks nothing and exits 0; it does not refuse on multisite.

#### Checks on every run

In `after_wp_load`, before any filter is registered, recording needs all of these. They cost no query beyond reading the option:

- The option holds exactly `1`.
- `WP_CLI_UNDO` is not `0`, in the environment or in the `env` section of `wp-cli.yml`.
- The command is not a `wp undo` subcommand. The writes of `enable` and `disable` are excluded anyway (see [Excluded writes](#excluded-writes)), `enable` may create a missing journal table, which the recorder would otherwise warn about while it is being repaired, and `list` and `show` only read. A revert writes inside a transaction of its own, so its entry would always be partial with `transaction` (see [Transactions inside a command](#transactions-inside-a-command)): a redo that could never run, and a "Recorded as" line that would suggest one can. So an undo is not recorded and cannot itself be undone (see [Restore](#restore)).
- The multisite and connection test of `wp undo enable` passes. A value of `1` stored by hand on a network, on SQLite or on another connection that is not `mysqli` prints a warning on every command and records nothing.

The remaining checks need queries, so they run once per command at the first statement that is not a read. Read-only commands never pay for them.

- One query reads `@@SESSION.sql_mode`, `@@SESSION.character_set_client`, `@@SESSION.character_set_connection`, `@@SESSION.character_set_results`, `@@lower_case_table_names`, `@@SESSION.autocommit`, `DATABASE()`, `@@SESSION.max_allowed_packet`, `@@SESSION.time_zone` and `@@system_time_zone`. One more checks that both journal tables exist. Autocommit can be off before recording starts (a plugin while WordPress loaded, or an init command of the connection); then it counts as an open transaction, and the entry is partial with `transaction`, because every write of the command may still be rolled back when the connection closes. The database name read here is the entry's database: journal tables and after-image reads are qualified with it (see [Before-images](#before-images)).
- No package query runs in the `query` filter of a statement whose text contains `FOUND_ROWS`, `ROW_COUNT`, `LAST_INSERT_ID`, `WARNING`, `ERRORS`, `ERROR_COUNT` or `DIAGNOSTICS` (so `SHOW WARNINGS`, `SHOW ERRORS`, `SHOW COUNT(*) WARNINGS`, `@@warning_count`, `@@error_count` and `GET DIAGNOSTICS` too), because the package query would replace the result that statement reads. After a `SELECT SQL_CALC_FOUND_ROWS`, also one that starts with `WITH` or sits in an executable comment (`/*!40000 ... */`), no package query runs in any filter until the next `SELECT` has run, because the command may read `FOUND_ROWS()` only after other statements; a `SHOW` does not end this, a write does not either. A `WITH` statement without `SQL_CALC_FOUND_ROWS` does not end it either, since it can also lead an `UPDATE` or `DELETE`. A statement counts here once `$wpdb` shows it sent: `last_query` holds its text, or its text with comments that a filter after the recorder's added in front or at the end. Any statement whose text contains `SQL_CALC_FOUND_ROWS` counts as leaving a count. While `last_query` is empty, `wpdb` has not sent anything since it flushed, and the statements the filter saw keep waiting, because `wpdb` sends reads of its own (`SHOW FULL COLUMNS`) before a statement whose text it checks. The warnings of the last statement can still be read in the filter of a statement that does not write rows (MariaDB keeps them across a statement without tables, such as `SELECT 1`), and in the filter of a row write whose text `wpdb` checks before it sends it (not ASCII, and not from `insert()`, `update()` or `delete()`), because `wpdb` may refuse to send it; while the connection reports warnings, no package query runs there. An update or delete in that state gets no before-image and adds `unsupported_statement`, and journal writes wait. The checks and journal writes wait for the next statement or the closer. When a decision needs a session check that cannot run now, the safe path is taken: nothing is excluded by text, and the statement's reasons make the entry partial. An update, delete, insert or upsert without reasons is the exception: the classifier refuses a call of any of the three in the `WHERE`, `SET` and `ORDER BY` of an update or delete and in the `ON DUPLICATE KEY UPDATE` of an upsert, and accepts only plain literals as insert values, so such a statement cannot read them, and a name in a literal, a comment or an identifier does not stop its before-image or its table details. The statement corpus pins this. Reading the previous statement's counts from `mysqli` is not a query and never waits (see [Checking the result](#checking-the-result)).
- A missing journal table: see [The journal](#the-journal). Nothing is recorded for the rest of the command.
- `sql_mode` contains `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or `ORACLE`, or either character set is not one of `utf8mb4`, `utf8mb3`, `utf8`, `latin1` and `ascii`: the masking in [Classifying a statement](#classifying-a-statement) cannot be trusted, so the package builds no query from statement text for the rest of the command and excludes nothing by statement text. MariaDB's combination modes (`ORACLE`, `MSSQL`, `DB2` and others) include `ANSI_QUOTES` in `@@sql_mode`. Every statement that is not a read then makes the entry partial with the reason `sql_mode` or `charset`. Recording nothing and printing a warning was rejected: an entry exists, so `wp undo last` refuses it instead of picking an older command.
- The session query runs again before the next decision that uses statement text (in 1.0.0: the next exclusion decision) whenever the session may have changed:
  - after every statement of class `transaction` or `other` (`SET NAMES`, `SET sql_mode`, `SET autocommit = 1, sql_mode = ...`, `CALL`, `EXECUTE` and so on);
  - after `wpdb::set_sql_mode()`, which sends its `SET` past the `query` filter; the package notices it through the `incompatible_sql_modes` filter that the method applies. Every `wpdb` object applies that filter when it connects, so it counts only when the call stack shows that `$wpdb` applied it;
  - when the connection's client character set or the connection object changed, as after `wpdb::set_charset()` or a reconnect. Both are read from `mysqli` without a query before each such decision.

  Not detected: a session change made with `mysqli_query()` on `$wpdb->dbh` directly, other than through these two `wpdb` methods, and a change made by a stored function called from a read.
- `wp undo revert` and `wp undo last` run the same session check before they read anything for the restore, with one query, and refuse with exit code 1 on the same modes and character sets, and when the results character set is not `utf8mb4` (see [Order of checks](#order-of-checks)).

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

Only an update, delete, insert or upsert with no reasons is recorded row by row. Any reason marks the entry partial with exactly those reasons. The classifier produces four:

- `schema`: every schema statement.
- `transaction`: every transaction control statement.
- `limit`: an `UPDATE` or `DELETE` with `LIMIT`, `OFFSET n ROWS` or `FETCH FIRST|NEXT n ROWS` (MariaDB), at the end of the statement or inside a subquery of its `WHERE` (see [`LIMIT`](#limit)). The class, table and `WHERE` stay. `ORDER BY` without `LIMIT` adds no reason.
- `unsupported_statement`: every statement of class `other`.

The classifier runs no `preg_*` function, so a failed pattern cannot turn a write into a read; a unit test checks that.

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
- An optimiser hint comment (`/*+ ... */`) anywhere in a statement that is not a read, because MySQL reads one after the first keyword, or after `SELECT` in a subquery, as hints, and `SET_VAR()` there can make the `WHERE` pick other rows than the before-image read without it (MariaDB takes it for a plain comment, but the classifier does not know the server).

An unknown statement is never ignored. When in doubt, the entry becomes partial.

### Before-images

For an update or delete, the package reads the rows the statement is about to change, with the statement's own table and `WHERE` clause:

```sql
-- statement
UPDATE wp_posts SET post_content = REPLACE(post_content, 'a', 'b') WHERE post_content LIKE '%a%'
-- before-image query
SELECT ID, <size of the row> FROM wp_posts WHERE (post_content LIKE '%a%') ORDER BY ID LIMIT 500
SELECT ID, post_author, ..., post_content, ... FROM wp_posts WHERE ID IN (1, 7, 12)
```

- For an update and for a delete, the whole row is stored, every column named in the read in server order. `FLOAT` and `DOUBLE` columns are read as `CAST(<column> AS DOUBLE)`, which both servers print with the shortest text that reads back as the same value; the plain column prints a `FLOAT` rounded. MariaDB's system-versioning columns are not in `information_schema.COLUMNS` and are not read.
- A read has two steps, so that memory stays bounded also for wide rows. After every package query that sent a statement, the package calls `wpdb::flush()` before it puts back `wpdb`'s other state: `wpdb` keeps the last result as objects in `last_result`, and a fetch of wide rows would otherwise stay in memory next to its before-images until the command's next statement (6 MB of post content took about 15 MB more there under a 128 MB `memory_limit`). Key pages of 500 rows in primary key order hold only the key and the size of each row, estimated on the server as the sum of `LENGTH()` of its columns as the client receives them (`LENGTH(CONVERT(<column> USING utf8mb4))` for text in a character set that grows on the way, such as `latin1`, where one byte can become three; should the conversion give `NULL`, three bytes for each byte stored), under an alias that no column of the table has. Then the whole rows are fetched by key, in groups of at most 8 MB of estimated size and 50,000 values. The memory guard (see [Retention and limits](#retention-and-limits)) runs at three points, each against what the next step is predicted to need: before each fetch (two copies of the estimated bytes, for the client's result and the PHP strings, and 160 bytes for each value, which `wpdb` keeps as an object and returns as an array), before each fetched row is encoded (the JSON text, in which a control byte takes six bytes, up to three times at once, base64 copies of bytes that are not UTF-8, 512 KB for zlib's state and PHP's working memory, and 400 bytes for each value), and before each journal write (five copies of the statement's tuples: the hex values, their escaped copies in `prepare()`, the statement, the statement with the package marker and the client's buffer). Where the server's estimate is still off, the guard's 32 MB margin covers the difference. A single row above 8 MB, by estimate or once fetched (it can grow between the two reads), is never encoded: recording stops with `size_limit` and its own warning. The result check of a delete reads the same way; it waits, like every package read, while a transaction may be open, and runs at the first statement after the transaction ended. After-images at close too, except that they are only hashed: a row above 8 MB is read alone, and only the memory guard stops them.
- A row the key page found that the fetch by key does not return adds `rows_mismatch`; it is never skipped. A date key with a zero year, month or day cannot be sent back as a literal that finds it, so the statement adds `unsupported_statement` and stops reading.
- A row that the command already touched keeps its first before-image. Later writes to the same row in the same command do not replace it, because the undo has to go back to the state before the command, not before the last statement.
- Storing only the primary key and the `SET` columns of an update was considered and rejected. A later statement on the same row that changes other columns, or deletes it, would need the earlier values of those columns too, and an update followed by a delete of the same row could not be restored without an extra merge step. The whole row keeps more data: every column of an updated row, including columns the command did not change, such as a password hash when only a display name changed. docs/limitations.md says so under "Privacy".
- An `UPDATE` whose `SET`, or an upsert whose `ON DUPLICATE KEY UPDATE`, names a primary key column makes the entry partial with `unsupported_statement`: the row would no longer be found by its recorded key. So does a write to a table with an invisible column. WordPress creates none, and 1.0.0 does not record them.
- Keys are compared and ordered on the server, so only key types that compare exactly as the server prints them are accepted: integers, `DECIMAL`, `DATE`, `DATETIME`, text types with a collation and binary strings. Any other key column (`FLOAT`, `DOUBLE`, `ENUM`, `SET`, `BIT`, `JSON`, `TIMESTAMP`, `YEAR`, `TIME`, spatial types), and a key column that is generated, invisible or has `ON UPDATE`, makes the entry partial with `unsupported_statement`. Key values go back to the server as exact literals: integers and decimals as numbers checked digit by digit (no floating-point comparison, also for unsigned `BIGINT` above 2^63), text as `CONVERT(CONVERT(UNHEX(<hex>) USING <results character set>) USING <column character set>) COLLATE <column collation>`, so that it compares as `ORDER BY` compares it, binary strings as `UNHEX(<hex>)`, dates as strings. The next key page continues after the last key in the expanded form `a > x OR (a = x AND b > y)`, which both servers read as a range; MySQL 8.0 scanned the whole table for the row comparison `(a, b) > (x, y)`. Rows are found again by key with `a IN (...)`, or `(a = x AND b = y) OR ...` for composite keys. A key that repeats within two consecutive pages means that order and comparison disagree: the read stops and the statement adds `unsupported_statement`.
- A temporary table that has the name of a real table hides the real one for the session. `SHOW CREATE TABLE`, read once per table, starts with `CREATE TEMPORARY TABLE` then, and a write to it makes the entry partial with `unsupported_statement`, so that an undo in another process can never write its rows into the real table.
- `TIMESTAMP` values print in the session's time zone, and the before-image keeps the printed text. In a zone with daylight saving time, two instants an hour apart print the same once a year, and the journal does not keep the session's offset. A write to a table with a `TIMESTAMP` column therefore makes the entry partial with `unsupported_statement` unless the session's time zone is exactly `+00:00` or `UTC`, or `SYSTEM` on a server whose `@@system_time_zone` is `UTC`. `@@system_time_zone` is the abbreviation the operating system used when the server started, so `GMT` there does not count: a server in London started in winter reports `GMT` and moves to summer time. When a table of the entry has a `TIMESTAMP` column, `wp undo revert` sets the session's time zone to `+00:00` before it reads the current rows for the conflict check, so that they hash as the after-images did, and before it writes, and sets it back afterwards.
- Each fetched group is written to the journal at once. The key page is `SELECT <key>, <size> FROM <table> WHERE (<where>) AND (<after the last key>) ORDER BY <key> LIMIT 500`. This `LIMIT` is the package's own read, ordered by the whole primary key, which picked the same rows in every run of the experiments (see [`LIMIT`](#limit)). Memory stays bounded for a statement without a `WHERE`. Every package `SELECT` names its own `LIMIT`, so that a session's `sql_select_limit` cannot cut it.
- The `WHERE` text is appended to the query after `$wpdb->prepare()` has built the rest, always in parentheses, and never passed through `prepare()` as part of the template: it can contain `%`.
- Reading the before-image runs inside the `query` filter, so it would trigger the filter again. A re-entrancy guard skips the package's own queries.
- The `query` filter is added with priority `PHP_INT_MAX`, so that it sees the statement after the filters added before it have rewritten it. A filter added later with the same priority runs after it and can still change the statement. `wpdb` keeps the statement it really sent in `$wpdb->last_query`. At the next statement or in the closer, that is classified again; when it gives a different class, table, `WHERE`, `SET` columns (including which of them only keep `VALUES()`), insert columns or values, reasons or transaction effect than the statement the recorder saw, it counts as changed: its effect on transactions is applied, an exclusion counted for the statement the recorder saw is taken back, and the changed statement is looked at, after the fact. A comment appended to every query is no change.
- The package remembers the exact text of every query it sends, and each ends with the comment `/* undo-command */`. A statement that reaches the filter while a package query runs is the package's own when its text is one of those, or starts with one of them (a filter that appends a tracing comment to every query). A query that only contains such a text, as a query logger's `INSERT` of it does, is not. Anything else was sent by another `query` filter in the middle of the package query; the re-entrancy guard would hide it, so it marks the entry partial with its reasons.
- `ORDER BY` without `LIMIT` does not change which rows are written and is left out of the before-image query.
- If `$wpdb` has a method `send_reads_to_masters()` (HyperDB, LudicrousDB), the recorder calls it when recording starts, so that before-images and after-images are read from the server that takes the writes, not from a replica. Drop-ins other than core's `wpdb` are not tested.
- The `query` filter is global, so statements of a second `wpdb` object (a plugin's own connection, often to another database) pass it too. The before-image can only be read on the connection that runs the write, and an undo can only restore the entry's own database. So the recorder finds the `wpdb` object whose `query()` applied the filter (from the call stack, for statements that are not reads); a write sent through any other object, or through no `wpdb` object at all, makes the entry partial with the reason `other_connection` and gets no before-image. Statements of another object, reads included, never change what the recorder knows about `$wpdb`'s connection: they leave the result check, the transaction state and the changed-statement check alone. Reads stay at the prefix check and property reads, without a look at the call stack.
- `$wpdb->select()` switches the connection to another database past the `query` filter, so an unqualified table name then means a table of that database. Before the before-image of each statement, the recorder reads `DATABASE()` (one query, or as part of another package query) and compares it with the entry's database. A difference makes the entry partial with `other_connection`, and the statement gets no before-image. Journal tables and after-image reads are qualified with the entry's database, so they never reach the other one.
- A read returns text converted to `@@character_set_results`. A conversion to a smaller character set replaces characters it cannot hold with `?`, and an undo would write that back; a results character set that returns the stored bytes (`binary`, or `latin1` for a `latin1` table) gives the same row as other bytes than `utf8mb4` does, so two entries, or two statements of one entry, could hold one value in two encodings. Rows are therefore read only while the results character set is `utf8mb4`, WordPress's default: before-images, keys and after-images. Every column character set the package accepts (`utf8mb4`, `utf8mb3`, `latin1`, `ascii`) converts to it without loss, and binary strings arrive as their bytes (stored as base64 when they are not UTF-8). So every text in the journal is UTF-8, and an entry needs no record of the encoding. A statement read with another results character set makes the entry partial with `charset` and gets no before-image; at close, the rows then get no after-image and the entry is partial with `charset`.
- A statement that is looked at after it ran (one changed by a later filter, a write after the closer ran, a statement sent by another filter in the middle of a package query) never gets a before-image: the rows have changed already. It adds its reasons, and an update or delete without reasons adds `unsupported_statement`.
- `before_data` is the `gzdeflate()`d JSON object of the row, column names in the order the server returns them. A value is JSON `null` for SQL `NULL`, a string when it is valid UTF-8, and `{"base64": "<value>"}` otherwise, so every byte survives. Integers and floats from a driver option are written as in [The after-hash](#the-after-hash). `pk_json` uses the same value encoding with the strings the server returns, as in `{"ID":"42"}`. A `pk_json` longer than its column (255 bytes) makes the statement partial with `unsupported_statement`; it is never cut.
- Every journal `INSERT`, rows as well as the entry, saves `LAST_INSERT_ID()` before it and sets it back afterwards, as described in [The journal](#the-journal), because before-image rows are written in the `query` filter of the command's statement.

#### The operation of a row

Whether a row is restored as an update, a delete or an insert is decided when the entry closes, not at its first statement, from two facts: whether the row existed before the command (it has a before-image) and whether it exists at the end (it has an after-image).

| Before the command | At the end | Operation |
| --- | --- | --- |
| Existed | Exists | `U`: restore the stored columns |
| Existed | Gone | `D`: insert the stored row again |
| Did not exist | Exists | `I`: delete it |
| Did not exist | Gone | Dropped from the entry |

Deciding at the first statement goes wrong when one command touches a row twice: an insert followed by a delete would block the undo with a "deleted since" conflict, and a delete followed by an insert with the same key would be restored as an insert into an occupied key. A statement that failed needs no special case for updates and deletes either: rows it did not change keep a before-image that is still true.

A row is written to the journal at its first touch with a provisional operation: `U` for an update or an upsert that found the row, `D` for a delete, `I` for an insert or an upsert that inserted it, and `I` rows have no `before_data`. The final operation is written at close from the table above. A row dropped from the entry (inserted and gone, or unchanged, see below) is deleted from the journal in the closing step, by `entry_id` and `seq`, and is not counted in `row_count` or `byte_count`. When the closer rolled back a transaction it did not see (autocommit turned off past the filter), journal rows written inside it are gone, so `row_count` and `byte_count` are counted from the journal for that close, after the drops, instead of from memory. When they are counted from memory, each `DELETE` of dropped rows must remove exactly as many rows as it names; any other result is `recording_error`, so that a `ready` entry's `row_count` always equals the rows the journal holds for it.

A row whose final operation is `U` and whose after-hash equals the hash of its before-image is unchanged: the command left it as it found it, and it is dropped from the entry. A statement without a narrow `WHERE`, such as the `UPDATE <table> SET <column> = REPLACE(<column>, ...)` of `wp search-replace` in SQL mode, reads every row of the table as its before-image; without this rule each of them would be an entry row, and any later change to a row the command did not change would block the undo with a conflict or an "undo entry N first". The rule:

- The hash of the before-image is computed in PHP with the after-hash function (see [The after-hash](#the-after-hash)) from the row as it was fetched for the before-image, before it is encoded, and kept in memory with the row's `seq` and the size of its compressed `before_data` (20 bytes and one integer per row). The journal is not read back at close.
- The comparison is byte for byte, never by collation: `Foo` to `foo` and `a` to `a ` under a case-insensitive, padding collation are changes. Both reads use the same table details, so the same column list and `CAST` for `FLOAT` and `DOUBLE`, and rows are only read while the results character set is `utf8mb4`. A session that changed past `$wpdb` before the close (results character set, database, the time zone with a `TIMESTAMP` column) gets no after-images, so nothing is compared then (see [After-images](#after-images)).
- A row the command changed and changed back is unchanged and dropped: an undo would write the same bytes it finds. So is a row deleted and inserted again with the same key and the same values.
- Rows of final operation `I` or `D` are never dropped by this rule, nor a row without an after-hash: one the memory guard left unread, or every row when the closer reads no after-images.
- Rows of a table with an `ENUM` or `SET` column are never dropped by this rule. A value that is not a member of an `ENUM`, written while strict mode is off (as WordPress sets it), is stored as the error value with index 0, which reads as `''` like an empty-string member; a `SET`'s empty-string member reads as `''` like the empty set. In both the hashes are equal although the stored value changed. The restore's write puts back an `ENUM` set to its error value, and a `SET` that gained its `''` member. A `SET` that lost its `''` member is not put back by the restore either (see [docs/limitations.md](limitations.md#what-it-cannot-undo), "The empty-string member of a `SET` column").
- Equality of SHA-1 hashes is the same test the conflict check and the restore's verification use; a row that differs only by a SHA-1 collision would pass those as well.
- The rule applies to `partial` entries too, so that `wp undo show` lists only changed rows. An entry still `recording` holds every row it read; its unchanged rows go when it closes.

An entry whose rows are all dropped is kept, with 0 rows and the status its reasons give (`ready` without reasons). It touches no key, so it never blocks the undo of an older entry (step 2 of [Order of checks](#order-of-checks)). It is kept instead of deleted so that `wp undo last` after such a command names that command, with nothing to restore, and does not reach back to an earlier one. A command whose writes were all excluded still creates no entry.

#### Table details

The first write to a table reads its details once and keeps them for the command:

- The primary key and every unique key, with `SHOW KEYS`, including whether a key column is indexed only by a prefix (`Sub_part`).
- Whether a temporary table hides it, with `SHOW CREATE TABLE`.
- Its columns, with their type (`COLUMN_TYPE`, so that `unsigned` is known), the maximum length of text columns, character set, collation, and whether they are invisible to `SELECT *`, generated, `AUTO_INCREMENT` or have `ON UPDATE`.
- Triggers on the table, and foreign keys of other tables that point at it with `ON DELETE` or `ON UPDATE` set to `CASCADE`, `SET NULL` or `SET DEFAULT`, from `information_schema`. Their writes never pass the `query` filter, so a write that fires one makes the entry partial with the reason `trigger` or `foreign_key`. Only the statement's own events count: an `UPDATE` checks `UPDATE` triggers and `ON UPDATE` actions, a `DELETE` checks `DELETE` triggers and `ON DELETE` actions, an `INSERT` checks `INSERT` triggers, and an upsert checks `INSERT` and `UPDATE` triggers and `ON UPDATE` actions, because it may do either. Triggers and foreign keys that the WordPress database user cannot see in `information_schema` are not detected.

A statement that gets one of these reasons gets no before-image. Table names are compared as the server compares them (`lower_case_table_names`), so `wp_posts` and `WP_POSTS` share their details and their rows where the server treats them as one table. A table name that `Statement::quote_identifier()` refuses, or a lookup that fails, makes the entry partial with `unsupported_statement` instead of stopping anything.

#### `LIMIT`

In 1.0.0, an `UPDATE` or `DELETE` with `LIMIT` marks the entry partial with the reason `limit`. A `SELECT ... LIMIT n` with the same `WHERE` does not reliably read the rows the write changes:

- Even in one session, without other writers, MySQL 8.0 and MariaDB 10.6 picked different rows. When a secondary index covers the columns the `SELECT` reads, the `SELECT` walks that index while the write walks the primary key. `UPDATE wp_posts SET post_status = ... WHERE post_date < ... LIMIT 10` matched its before-image in 0 of 30 runs. Reading `SELECT *` instead matched in most shapes, but not on MySQL when a covering index can serve `*`.
- `ORDER BY` on a column with equal values picked different rows in 9 to 15 of 30 runs.
- `ORDER BY` on the primary key, followed by `LIMIT`, matched in 30 of 30 runs on both databases. Supporting `ORDER BY <all primary key columns> LIMIT n` is a candidate for a later release.

WordPress core and WP-CLI's own commands produce no `UPDATE` or `DELETE` with `LIMIT`. `search-replace` reads with `ORDER BY <primary key> LIMIT` and then updates by primary key, which is supported.

#### Checking the result

When a statement is settled (see [Inserts](#inserts)), `rows_affected` is compared with the before-image of that statement:

- `DELETE`: `rows_affected` must equal the number of rows in the before-image, and every one of those rows must be gone, checked with one `SELECT` by primary key.
- `UPDATE`: "Rows matched" from `mysqli_info()` must equal the number of rows in the before-image. `rows_affected` cannot be used: it counts only rows whose values changed, because `wpdb` connects without the `CLIENT_FOUND_ROWS` flag, so a row that another process added between the read and the `UPDATE` could hide behind a row that matched without changing. That flag is read from `wpdb`'s connection code, and an integration test pins it on both databases.
- `INSERT ... ON DUPLICATE KEY UPDATE`: `rows_affected` must be 1 when the before-image found no row, and 0 or 2 when it found one.
- `INSERT`: `rows_affected` must be 1.

Any other result marks the entry partial with the reason `rows_mismatch`. An insert, or an upsert that inserted, whose key needs `mysqli_insert_id()` and finds 0 there, is a mismatch too.

The numbers are read with `mysqli_affected_rows()`, `mysqli_info()`, `mysqli_errno()` and `mysqli_insert_id()` on `$wpdb->dbh`, before the package sends any query of its own, not from `$wpdb->rows_affected` and `$wpdb->insert_id`. `wpdb` sets those two only when the statement starts with the keyword, so a write behind a leading comment leaves them at 0. The `query` filter runs before `wpdb` clears its state, so at the next statement the connection still holds the previous statement's result. A statement that failed (`mysqli_errno()` not 0) skips the count check. Its before-images stay: the rows it did not change still hold the values they had before the command.

- The numbers are read at the first filter call after the statement, of any class, and kept, also when the package queries of that moment have to wait (the next statement reads `ROW_COUNT()`, for example). The `SELECT` of the delete check and the journal writes can wait; the numbers cannot.
- The statement must have run by then: `$wpdb->last_query` holds its text. Before a statement that is not ASCII, `wpdb` checks its text unless `insert()`, `update()` or `delete()` turned the check off, and sends `SHOW FULL COLUMNS` (and for some character sets `SELECT CONVERT( ... )`) through the filter itself (`strip_invalid_text_from_query()`). Settling is put off only while `last_query` is still the statement from before, and for a read that is exactly one of the reads that check sends for this statement: `SHOW FULL COLUMNS FROM` its table, written as `wpdb` writes it, while `wpdb` has not cached that table's character set, or `SELECT CONVERT( CONVERT( '<the statement's text>' USING `. Any other read, also one that only starts like them, means that the statement ran: an empty `last_query` then means the command called `wpdb::flush()`, and the statement is settled at once, before the next statement replaces its counts. When `wpdb` refuses the statement after its check, it sets `last_query` to the statement and `last_error` to its own fixed message ("Could not perform query because it contains invalid data") without sending it; at the next statement that pair says the statement never ran, so it is not settled, its counts are not checked and its rows, which kept their values, stay as read.
- The count is compared with every row the before-image read found: rows recorded now, rows excluded by name, and rows that already had a before-image from an earlier statement.
- When the connection object changed between the statement and the reading, or `wpdb::set_sql_mode()` ran in between, the numbers belong to another statement and the entry is partial with `rows_mismatch`.

#### Between the read and the write

The before-image read and the write are two statements, and another process can change rows between them. The experiments showed this for every strategy that works with autocommit, also without `LIMIT`: a before-image of 4 rows, then a `DELETE` that removed 5. `SELECT ... FOR UPDATE` does not help under autocommit, because the lock is released when the `SELECT` ends. Only a transaction around the read and the write closes the gap, and the package cannot open one around a statement that belongs to the user's command.

The check above catches every case in which the number of rows differs. One more check runs at close, at no extra query: a row that no recorded `DELETE` of the command found, and that is gone when the after-images are read, was deleted by something the recorder did not see. An `UPDATE`, an `INSERT` and an upsert never delete a row, and the writes that could (a `DELETE` with reasons, a cascade, a trigger, another connection) already make the entry partial. When the entry has no reason yet, such a row adds `rows_mismatch`. A row the command inserted is still dropped from the entry as in [The operation of a row](#the-operation-of-a-row); the reason says that something unseen happened. A row that a recorded `DELETE` of the command found, also one it found as already touched, is exempt. A row that a `DELETE` of the command removes while the recorder excludes it (one that names an excluded option name, after an update renamed the row to it) also counts as gone, so such an entry is partial too, although nothing was missed. This catches the swap in which another process inserts a matching row and deletes a matching one between the read and an `UPDATE`.

Two swaps remain that neither check can see, because the row count and the rows that are gone are exactly what the recorded statement would have produced:

- `UPDATE`: another process changes one matching row so that it no longer matches, without deleting it, and makes another row match. The entry holds the first row, which the `UPDATE` did not change, and lacks the second, which it did. An undo writes the first row back, removing the other process's change, and leaves the second row as the command left it.
- `DELETE`: another process deletes one matching row and makes another row match (an insert or an update). The entry holds the first row as deleted by the command and lacks the second. An undo brings back the row the other process deleted, and the second row stays deleted.

The undo's conflict check cannot see either: a deleted row that is still absent is restored, and a row the entry does not hold is never read. An upsert has the same gap in the same window: another process changes the row the read found so that it no longer collides and makes another row collide. Every other change in that window (a colliding row inserted, or the found row deleted) changes `rows_affected` and is caught by [Checking the result](#checking-the-result). The window is the time between the before-image read and the statement, which grows with the number of rows the read fetches. This is a documented limitation (docs/limitations.md, "Changes by other processes while the command runs"), and integration tests pin both shapes.

### Upserts

`INSERT ... ON DUPLICATE KEY UPDATE` is what `add_option()` and `update_option()` produce, so it has to be supported in 1.0.0. The values of the table's unique keys are taken from the `VALUES` list (single-row statements only), and the existing row, if any, is read by those values. Afterwards the row is either new (undo deletes it) or changed (undo restores the before-image). Multi-row upserts make the entry partial in 1.0.0.

- An upsert passes the same checks as an update before anything is read: session, transaction state, `DATABASE()`, table details (including both events, see [Table details](#table-details)), `TIMESTAMP` columns, results character set. An `ON DUPLICATE KEY UPDATE` that names a primary key column makes the entry partial with `unsupported_statement`.
- The existing row is read in the upsert's own `query` filter, before the statement runs, with one condition per unique key (the primary key included) whose columns all appear in the column list, joined with `OR`. A key with a column whose value is `NULL` cannot collide and is left out. When no key is left, nothing is read and the statement counts as one that found no row. The read is a before-image read with a `WHERE` the package builds, so it follows every rule of [Before-images](#before-images): key page, fetch by key, first before-image wins, limits.
- The values in that `WHERE` must compare exactly as the unique index compares them, so only two column types are accepted in a key the read uses. An integer column takes a literal that is a plain decimal integer (quoted or not, no leading zeros, no sign other than a leading `-`) within the column's range, signed or unsigned, sent as a number. A `VARCHAR` column takes a string literal that is valid in the session's `character_set_client` and not longer, in characters, than the column, sent as `CONVERT(CONVERT(UNHEX(<hex>) USING <character_set_client>) USING <column character set>) COLLATE <column collation>`, so `Foo` finds `foo` where the collation ignores case and `'a '` finds `'a'` where it pads. Any other literal or column type in such a key (`CHAR`, `DECIMAL`, dates, binary strings, `ZEROFILL` integers and every other type) makes the entry partial with `unsupported_statement`: WordPress runs without strict mode, where the server silently rounds, clamps or cuts a value on insert, and a read with the unconverted value would miss the row that collides.
- The entry becomes partial with `unsupported_statement`, and the statement gets no before-image, when the server could pick a row the package cannot read: a unique key with a column that is missing from the column list (other than an `AUTO_INCREMENT` primary key column that is left out), a unique key on a column prefix, or more than one existing row found.
- No row of an upsert is excluded by row. An upsert into the options table is excluded only by statement (see [Excluded writes](#excluded-writes)).
- The result check of [Checking the result](#checking-the-result) runs when it is settled. When it found a row, that row's before-image is the record, with provisional operation `U`. When it found none and inserted one, the new row's key is found as for an insert (see [Inserts](#inserts)) and recorded with provisional operation `I`.

`REPLACE` is classified as "anything else" in 1.0.0 and makes the entry partial. It is not an update in place: MySQL deletes every row that collides with the new row on the primary key or on any unique key, which can be more than one row, and then inserts a new row, with a new auto-increment ID when none was given. Restoring it needs a before-image by every unique key of the table and an undo that both deletes the new row and re-inserts the deleted ones. That belongs to the release that adds `REPLACE` (see [roadmap.md](roadmap.md)).

### Inserts

The primary key of an auto-increment insert is only known after MySQL ran it. MySQL has already finished statement N when the filter sees statement N+1, of any class, reads included, so at that point the package reads the insert id and the affected rows of statement N (see [Checking the result](#checking-the-result)) and runs the checks. The same happens once more in the closer.

An insert is recorded only when it succeeded and affected one row. A failed insert must not be recorded: its key, taken from the values, can belong to a row that already existed, and an undo would delete it. A failed insert changed nothing and adds no reason; a command whose only write failed leaves no entry (the entry row created before the insert was sent is deleted at close, see [The entry while the command runs](#the-entry-while-the-command-runs)). A row the command touched before keeps its first before-image, as with updates.

- Before it runs, in its own `query` filter, an insert passes the same checks as an update: session, transaction state (while a transaction may be open it adds `transaction` and is not recorded), `DATABASE()`, table details, `TIMESTAMP` columns, results character set. It reads no row.
- Its key must be known exactly without a query, as the text the server returns for it, because `pk_json` is compared byte for byte with the keys of later before-images of the same row. So only primary keys made of integer columns are accepted for inserts in 1.0.0; any other key column makes the entry partial with `unsupported_statement`. A `ZEROFILL` integer column counts as another type: the server prints it with leading zeros, so the value in the statement is not the text it returns. Every WordPress core table qualifies.
- Each key column's value comes from the statement's values when it is given as a plain decimal integer within the column's range (as for upserts), written in the canonical form the server prints. The table's `AUTO_INCREMENT` column, when it is a key column, may also be left out or given as `NULL`, `0` or `'0'` (`0` and `'0'` only while `sql_mode` lacks `NO_AUTO_VALUE_ON_ZERO`): its value is then `mysqli_insert_id()`, read with the other numbers before any package query, as a decimal string, so that an unsigned value above PHP's integer range survives. Any other value, a key column that is left out and not `AUTO_INCREMENT`, or `NULL` in one, makes the entry partial with `unsupported_statement`. An explicit value in the `AUTO_INCREMENT` column is taken from the values; `mysqli_insert_id()` is not consulted then.
- Neither SQL `LAST_INSERT_ID()` nor `$wpdb->insert_id` is used. `LAST_INSERT_ID()` reports only generated values and is the value the package sets back around its own journal writes; `wpdb` sets `insert_id` only for statements that start with the keyword, so an insert behind a leading comment leaves it at 0.
- The settle rules of [Checking the result](#checking-the-result) decide whether the insert ran. An insert that `wpdb` refuses after its text check, or that a later filter emptied or changed, never has its numbers read; numbers of an earlier statement are never taken for it.
- The row is written to the journal at settle, with operation `I`, no `before_data` and a `seq` in first-touch order, under the same waiting rules as other journal writes. A row in memory counts toward the memory guard.

Multi-row inserts make the entry partial in 1.0.0. A multi-row insert into an auto-increment table receives consecutive IDs starting at `insert_id` as long as `innodb_autoinc_lock_mode` is 0 or 1, or the statement is a "simple insert". Whether that holds in practice for mode 2 (the default in MySQL 8) is left open until a release adds multi-row inserts; if it does not, the inserted rows have to be found by their values instead.

### After-images

When the command ends, every touched row is read once more by primary key. That is the state the command left behind and the reference for conflict detection. Reading it once at the end, instead of after every statement, is cheaper, and what matters for conflicts is whether the row changed after the command.

It has a limit that no read at the end can avoid: if another process (a browser request, a cron run, another WP-CLI command) changes a touched row while the command is still running, the after-image already contains that change. The change is then attributed to the command. An undo sees no conflict and writes the before-image back, which removes the other process's change as well. Reading after every statement would only narrow the window, not close it, so 1.0.0 keeps the single read and documents the limitation. For the `cron` option, where this is most likely, the package checks for it (see [Scheduled events](#scheduled-events)).

#### The after-hash

The after-image is stored as a SHA-1 hash (`after_hash`, 20 raw bytes) of the whole row as the server returns it, read by primary key with the same column list as the before-image, per 500 rows in groups of at most 8 MB, a larger row alone (see [Before-images](#before-images)). The text is fed to SHA-1 column by column, so a wide row is never copied into one string. It is never computed from the values of a parsed `INSERT`: the server may convert them (types, `NOW()` in a `SET`, triggers, defaults), and only what the server holds can be compared later. The hashed text is binary safe and does not depend on column order or PHP version:

- Columns are sorted by name, byte by byte (`strcmp()`).
- Each column adds `<length of name>:<name>`, then `N` for SQL `NULL`, or `S<length of value>:<value>` for any other value. Lengths are in bytes, written in decimal.
- Values are the strings `$wpdb` returns, with `@@character_set_results` `utf8mb4`. If a driver option returns PHP integers or floats instead, integers are written in decimal and floats with `sprintf( '%.17g' )`.

A row that is gone at the end has no hash. `wp undo revert` reads the current row with the same query and hashes it with the same function, so any change to any column, also one the command did not write, counts as a conflict. The hashes are written to the journal with one statement per 500 rows, matched by `entry_id` and `seq`.

After-images are read in the closing step that writes the entry's final state, after the closer's last `ROLLBACK` if it sends one, so they describe what stays in the database. They are read for every row in the journal, also when the entry is partial, because `wp undo show` lists each row's operation. After recording stopped with `recording_error`, the closer reads none and leaves the operations as first written. A failed after-image read marks the entry partial with `recording_error`.

### Primary keys

Rows are identified by primary key, read once per table with `SHOW KEYS` and kept for the command (see [Table details](#table-details)). All WordPress core tables have one. Writes to a table without a primary key make the entry partial with the reason `no_primary_key`; the rows cannot be matched again reliably.

### Excluded writes

Some writes should not be part of an undo, because restoring them is pointless or harmful:

- the package's own journal tables, including the statements that create them
- the package's own option `undo_command_enabled`, so that undoing `wp undo disable` cannot turn recording back on
- transients: `wp_options` rows whose `option_name` starts with `_transient_` or `_site_transient_`

The list is fixed in 1.0.0. Excluded writes are counted and shown in `wp undo show`, so it is visible that they happened. A command whose only writes are excluded creates no entry and prints no "Recorded as" line. Read-only commands do write an excluded row: WordPress 6.9 and newer runs `_wp_cron()` on shutdown, which sets the `doing_cron` transient.

A wrong exclusion is a silent gap, so a write is excluded only when it cannot touch anything else:

- By statement, before any query: an update, delete, insert or upsert on a journal table; an insert or upsert into the options table whose column list names `option_name` with an excluded name and does not name `option_id`, and whose `ON DUPLICATE KEY UPDATE` neither names `option_id` nor assigns `option_name` anything other than `VALUES(option_name)` (either could move the existing row to a name or key that is not excluded); an update or delete of the options table whose whole `WHERE` is one equality of `option_name` with a string literal that is an excluded name, and, for an update, whose `SET` does not name `option_name` or `option_id`. This is how `wpdb` writes transients and the option. Table names are compared as the server compares them (see `lower_case_table_names` in [The journal](#the-journal)). Option names are compared byte for byte, as `wpdb` writes them. The column's collation could let a name in another case, or with accents, match a row whose name is excluded; that is accepted as contrived, and the safe direction applies to the statement text: a name in another spelling is not excluded. The other direction exists too: under a case-insensitive collation an excluded `option_name = '_transient_a'` also matches a row named `_TRANSIENT_A`, which is then not recorded. Column names are compared byte for byte as well, but the server folds some non-ASCII letters in them to ASCII ones (MySQL 8.0 takes `option_id` spelt with U+0130 for `option_id`, and the Kelvin sign U+212A for `k`), so a write whose column list, `SET` or `ON DUPLICATE KEY UPDATE` names a column with a byte of 0x80 or above is never excluded by statement; the row path refuses such names.
- By row, after the before-image read: rows of the options table with an excluded name are left out of the entry. This covers shapes such as `DELETE ... WHERE option_name LIKE '_transient_%'`. Not when an update's `SET` names `option_name` or `option_id`: it may turn a transient into an ordinary option, which the entry must hold.
- No `wp undo` subcommand is recorded at all (see [Checks on every run](#checks-on-every-run)). `wp undo enable` is the only command that creates journal tables.

The count is the number of excluded statements and rows, stored in `excluded_count`.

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
- A transaction still open when the command ends is rolled back before the final journal write (see [Close](#close)).

How the journal writes wait: the recorder keeps three facts, each applied once the statement has run (when it is settled):

- A transaction is open: set by a statement with `get_transaction()` `open` (`START TRANSACTION`, `BEGIN`, `COMMIT AND CHAIN`, `XA`), cleared by one with `close` that succeeded.
- Autocommit is off: set by `SET autocommit` to 0 or any value other than 1 or `ON`, cleared only by `SET autocommit = 1` or `ON`. `COMMIT` and `ROLLBACK` do not clear it: with autocommit off, the next statement starts a new transaction.
- The state is unknown: set by every statement of class `other` that could open a transaction or turn autocommit off without the recorder seeing it (`CALL`, `PREPARE`, `EXECUTE`, MariaDB's `EXECUTE IMMEDIATE` and `BEGIN NOT ATOMIC`, `LOCK TABLES`, a statement behind a leading comment, and anything else), and by a statement the recorder could not classify. It stays set for the rest of the command: when unsure it is open. Statements of class `other` whose first word is `SET` (every `SET` that names autocommit is transaction control), `UPDATE`, `DELETE`, `INSERT`, `REPLACE`, `WITH`, `LOAD` or `DO` cannot open a transaction and leave it alone, so a `SET @variable` does not hold every later journal write until the closer. Two `SET`s count by their effect: one that names `completion_type` (which can make every later `COMMIT` open a new transaction) makes the state unknown, and MariaDB's `SET STATEMENT ... FOR <statement>` counts by the words after every `FOR` in it, so `FOR CALL` or `FOR EXECUTE IMMEDIATE` makes the state unknown. Any other `SET` whose text contains `STATEMENT`, such as one with a comment before it, makes the state unknown too.
- The server's `@@SESSION.autocommit`, read with every session check, sets or clears "autocommit is off".

While any of these says a transaction may be open, everything meant for the journal (creating the entry, reasons, before-images) stays in memory. It is written once the statement that clears them has run, at the next statement, or by the closer as described in [Close](#close). Memory held this way counts toward the limit in [Retention and limits](#retention-and-limits), and held before-images are compressed when they are read, so they count toward the size limit too.

Every way into this state also makes the entry partial: transaction control adds `transaction`, a statement of class `other` adds `unsupported_statement`, autocommit found off by the session check adds `transaction`, and a statement the recorder could not classify adds `recording_error`. So held rows only ever belong to a partial entry, and two rules keep memory down:

- While a transaction may be open (open, autocommit off, or the state unknown), no before-image is read. Under `REPEATABLE READ`, InnoDB fixes a transaction's snapshot at its first plain read, and a before-image read inside the command's transaction would be that read: the command's own reads later in the transaction would see older data than without the package. The statement adds `transaction`, and the entry is partial anyway. Inserts and upserts are not recorded in that state either, for the same reason and so that no journal row is ever held for a write the connection's end may roll back. The entry keeps its reasons and its excluded count. No other package read of a table runs while a transaction may be open either: the check that a delete's rows are gone waits until the transaction ended, and after-images are read at close after the closer's `ROLLBACK`.
- Before-images are read, and inserts recorded, only outside a transaction, so every held row belongs to a write that committed on its own. Rows are held across statements until a batch is full (see [The entry while the command runs](#the-entry-while-the-command-runs)). In the `query` filter of a statement that may open a transaction, turn autocommit off or make the state unknown (the statements that set one of the three states above), every held row is written first, before that statement runs, so that its journal write commits on its own. When package queries may not run in that filter, the rows stay held. The closer writes the rows still held after its `ROLLBACK`, if it sends one, and commits them with the entry's closing write. The one exception is autocommit found off at close when the recorder saw no transaction (turned off past the filter, for example with `mysqli_autocommit()` on `$wpdb->dbh`): the held rows may belong to writes that `ROLLBACK` took back, so the closer drops them, and journal rows written since autocommit went off were part of that transaction and are gone with it. The entry then cannot be complete, so the closer marks it partial with `transaction` whenever it finds autocommit off without a transaction it saw. A later shutdown function that commits after the closer's first step is the documented gap in [Close](#close). A second connection for the journal was considered and rejected: it would need its own credentials, TLS and socket handling, which `wpdb` and drop-ins already solve for the one connection.

A transaction opened without passing the `query` filter (`mysqli_begin_transaction()` or `mysqli_autocommit()` on `$wpdb->dbh`) is not seen; it bypasses `$wpdb` like any direct `mysqli` call.

For a later release: if a command opens its own transaction and rolls it back, the recorded before-images belong to writes that never happened. On `ROLLBACK`, the rows recorded since the matching `START TRANSACTION` are dropped from the entry. `ROLLBACK TO SAVEPOINT` stays partial, because tracking nested savepoints is not worth the complexity yet.

### Commands that bypass `$wpdb`

`db query`, `db import`, `db reset`, `db drop`, `db clean` and `db cli` send SQL without the recorder seeing it. Checked on WP-CLI 3.0.1 with and without a `mysql` client on `PATH`:

- Run as a command of its own, `db query` and `db import` do not load WordPress, so `after_wp_load` does not fire and recording does not start. With a client, the statements go to the client. Without one, WP-CLI 3 sends them through a bare `$wpdb`: they pass the `query` filter, but no recorder is listening. `before_invoke` fires in both cases. Through `$wpdb`, `db query` sends `SET SESSION sql_mode` first and then each statement; `db import` sends `SET autocommit = 0`, the `unique_checks` and `foreign_key_checks` switches, the dump and `COMMIT`. WP-CLI 2.x has no fallback and always uses the client.
- `db cli` exits with code 1 without a client.
- `db clean` is declared `@when after_wp_load`. Recording starts, and then it drops tables through the client, the journal tables included. A Behat scenario runs it with a client.
- Inside a recorded process, for example through `WP_CLI::runcommand()` with `launch => false` in `wp eval`, `before_invoke` fires while recording runs. Without a client, `db query` and `db import` reuse the global `$wpdb`, so their statements are classified like any other: an `UPDATE` is recorded and an import makes the entry partial. With a client, their writes go to the client and the entry misses them without a trace.

A later release may print a note for all six, such as `Note: wp db query is not recorded and cannot be undone.`. 1.0.0 prints none.

When `before_invoke` fires for `db query`, `db import`, `db reset`, `db drop`, `db clean` or `db cli` after recording has started in the same process, the entry becomes partial with the reason `bypass_command`, with or without a `mysql` client. This covers a nested `runcommand()` and `db clean`, and turns the silent gap above into a visible one. `db clean` then drops the journal tables with every other table of the site; the closing write fails, and the warning names the missing journal table.

## The journal

Two tables, created by `wp undo enable`, never during a recorded command. A `CREATE TABLE` in the middle of a command would commit any transaction the command has open, and the first entry would depend on the user having the right to create tables at that moment. On multisite they use the base prefix and a `blog_id` column, so one journal covers the network. The comments in the definition below are documentation and are not sent to the server.

`enable` does not use `dbDelta()`. On a table that already exists under a journal name, `dbDelta()` alters it to fit: it shortened a `varchar(255)` column to `varchar(20)` and cut the data when strict mode was off, and it accepted a view, a table without `AUTO_INCREMENT`, a different primary key and a MyISAM table. Instead, `enable` works in three steps:

1. **Inspect.** For each journal table that exists, it reads the structure from `information_schema` and compares it with the definition below:
   - `TABLE_TYPE` is `BASE TABLE` and `ENGINE` is `InnoDB`.
   - The same columns in the same order, with the same type, nullability and default. Integer display widths are ignored, so `bigint(20) unsigned` equals `bigint unsigned`. Every other part of the type must match exactly. The journal has no character column that a conversion to utf8mb4 could widen: `ALTER TABLE ... CONVERT TO CHARACTER SET` leaves binary columns as they are. Defaults are read as each server writes them: MariaDB quotes string defaults and writes a missing default as the text `NULL`, MySQL returns SQL `NULL` for a missing default, so a string default `'NULL'` is a difference on both.
   - `EXTRA` is `auto_increment` on `id` and empty everywhere else. Anything else changes how a journal write behaves and is a difference: `ON UPDATE`, generated columns, invisible columns and expression defaults.
   - The same primary key and secondary keys with the same names, uniqueness and column order.
   - No CHECK constraint, no foreign key from the table or from another table to it, and no trigger on it.

   Extra columns or keys are a difference. Character set and collation are not compared. If any table differs, `enable` stops with exit code 1 before it creates anything, names the table and the first difference, and leaves the option as it was. It never alters, renames or drops an existing table. A table prefix that makes a journal table name longer than 64 characters is also refused with exit code 1, before anything is read or created. If a query against `information_schema` fails, `enable` stops with exit code 1, names the table and the database error, and does not treat the failure as "no such table" or "no trigger". `information_schema` only shows what the WordPress database user may see, so triggers and constraints that this user has no privilege to see are not detected.
2. **Create.** Each missing table is created with `CREATE TABLE IF NOT EXISTS ... ENGINE=InnoDB` and `$wpdb->get_charset_collate()`. Table names go through `Statement::quote_identifier()`.
3. **Verify.** Both tables are inspected again as in step 1. This catches a server that substituted another engine for InnoDB, and a second process that created a table at the same moment. Only then is the option stored. If this step fails, a table created in step 2 stays as it is, and the option is left as it was.

Table names are matched as the server matches them: exactly when `lower_case_table_names` is 0, without regard to case when it is 1 or 2. If more than one table matches a journal name, `enable` refuses.

If the option says recording is on but a journal table is missing (a database imported from another site, a table dropped by hand, the option set with `wp option update`), the recorder does not create it. It prints a warning that names `wp undo enable`, records nothing for that command, and never stops it.

Free text (`command`, `system_user`) is checked as valid UTF-8 in PHP and sent as hex (`UNHEX(...)`), so that no byte of it can end a string literal, whatever character set the command switched the connection to. The text columns of the entries table (`command`, `system_user`, `status`, `partial_reasons`) are binary, so the server stores those UTF-8 bytes as they are and returns them unconverted. An empty reason list is stored as SQL `NULL`. The entry row is inserted inside the `query` filter of the command's statement, so the recorder reads `LAST_INSERT_ID()` before that `INSERT` and sets it back with `SELECT LAST_INSERT_ID(CAST('<value>' AS UNSIGNED))` afterwards, from the decimal text, so that an id above PHP's integer range survives. The same holds for every `INSERT` of journal rows, checked after each batch, so that a later batch cannot hide a failed one. If it cannot be set back, the rows stay, the transaction state counts as unknown, recording stops with `recording_error`, and the warning says that `LAST_INSERT_ID()` was changed. `table_name` and `pk_json` are `varbinary`, written from hex, so that a journal created in any character set (a `latin1` site, for example) keeps every byte. A failed journal row write names only the error number in its warning (`a journal row write failed (MySQL error <n>)`), because the server's message can quote a value.

1.0.0 stores no schema version. A release that changes the schema adds a version option then; a missing version option means the 1.0.0 schema.

```sql
CREATE TABLE {base_prefix}undo_entries (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint unsigned NOT NULL DEFAULT 0,
  command blob NOT NULL,           -- the command line, with secrets masked; UTF-8
  wp_user bigint unsigned NOT NULL DEFAULT 0,
  system_user varbinary(64) NOT NULL DEFAULT '', -- UTF-8, at most 64 bytes
  started_at datetime NOT NULL,    -- UTC, when recording started
  finished_at datetime NULL,       -- UTC
  status varbinary(20) NOT NULL,   -- recording, ready, partial, undone
  partial_reasons blob NULL,       -- JSON list
  row_count int unsigned NOT NULL DEFAULT 0,
  byte_count bigint unsigned NOT NULL DEFAULT 0,
  excluded_count int unsigned NOT NULL DEFAULT 0,
  undone_by bigint unsigned NULL,  -- for a later redo; NULL, because an undo is not recorded
  PRIMARY KEY (id),
  KEY blog_status (blog_id, status)
);

CREATE TABLE {base_prefix}undo_rows (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint unsigned NOT NULL,
  seq int unsigned NOT NULL,       -- order of first touch
  table_name varbinary(255) NOT NULL,
  pk_json varbinary(255) NOT NULL, -- {"ID":"42"}
  operation char(1) NOT NULL,      -- U, D, I; final when the entry closes
  before_data longblob NULL,       -- compressed JSON of the stored columns
  after_hash binary(20) NULL,      -- SHA-1 of the after-image
  PRIMARY KEY (id),
  KEY entry_seq (entry_id, seq),
  KEY pk_table (pk_json, table_name, entry_id) -- later entries that touched a key, see Order of checks
);
```

Decisions:

- **Same database, not a separate file.** A SQLite file next to the site would survive `wp db import`, but it needs `pdo_sqlite`, which many hosts lack, and it cannot share a transaction with the data. The journal is about undoing WP-CLI commands, not about surviving database replacement.
- **Compressed binary, not readable JSON.** `before_data` is `gzdeflate()`d JSON in a `longblob`. That keeps large search-replace entries small, and it means `wp search-replace --all-tables` cannot match and rewrite strings inside the journal. Without that, a search-replace would corrupt the record of itself.
- **No text columns in the journal.** `wp search-replace` rewrites every column whose type contains `text` or `varchar`, also with `--all-tables`, and a write to the journal is never recorded, so the change could not be undone. The text of the entries table is therefore stored in `blob` and `varbinary` columns, which it skips: a replace of a word in a stored command line, or of `ready`, would otherwise change the journal for good. `operation` is `char(1)`, which it skips as well. Comparisons of `status` are binary, which is what the fixed ASCII values need.
- **Only a hash of the after-image.** Conflict detection only needs to know whether a row still looks like the command left it. `wp undo show --rows` displays the current row for the "after" column.
- **Secrets in the command line are masked.** Arguments marked `sensitive: true` in the command's synopsis are masked, as WP-CLI 3 masks them in its own output. The command is found by walking the registered commands with `find_subcommand()`, which runs no hook. Because older and third-party commands rarely mark them, arguments named like secrets are masked as well.

The rules for 1.0.0, applied before the command line reaches the journal or any output:

- The stored command line is built from the runner's positional and associative arguments of the outer command. Global parameters (`--path`, `--url`, `--user` and the like) are not stored; the WordPress user has its own column.
- A masked value is replaced by `***`, whatever its length.
- An associative argument is masked when its name contains `pass`, `pwd`, `key`, `token`, `secret`, `salt`, `credential`, `auth`, `private`, `license`, `licence`, `dsn`, `cookie`, `session` or `signature`, ignoring case, or when it holds `sig` or `pw` as a part of its own (see below), or when the synopsis marks it `sensitive`. `sig` (the signature of an Azure shared access URL) and `pw` are secret names only as a part of their own: the whole name, the last part after `_`, `-` or `.` (`db_pw`), a camelCase ending (`dbPw`, `apiSig`), a key in brackets (`smtp[pw]`) or a name before an index (`pw[0]`, `pw[]`). Inside a longer word (`signal`, `pwa`, `upw`, `xsig`), in an all-caps run-on without a separator (`DBPW`) or before another part (`sig_color`) they do not count. A name that contains a secret word or holds `sig` or `pw` in this way is a secret name. This masks some harmless values too, such as `--meta_key` or `--post_author`; masking too much loses information, masking too little leaks a secret.
- Once a positional argument contains one of these words, or is a secret name as a whole (`pw`, `smtp_pw`), every positional argument after it is masked. This covers `option update my_api_key <value>`, `user meta update 1 api_token <value>` and `config set DB_PASSWORD <value>`. Positional arguments from the first one the synopsis marks `sensitive` on are masked too.
- A flag with a secret name but no value, as in `--user_pass s3cret` without `=`, or with an empty value, as in `--user_pass= s3cret`, makes WP-CLI read the value as a positional argument. The words typed after such a flag, up to the next word that starts with `--`, are found in the raw command line and masked wherever they ended up; a value that starts with a single `-` is masked too. Without the raw command line, every positional argument after the command words is masked.
- The code argument of `wp eval` is masked as a whole, so that list output shows `eval ***`, because code often carries keys.
- In any argument and any associative value, the user information of a URL is masked: `//user:***@host`, or `//***@host` when it has no colon (a token). A URL starts at `//`, with or without a scheme, so protocol-relative URLs count. Passwords are typed as they are, not percent-encoded, so the user information reaches up to the last `@` before the next whitespace, and when there is none (a space in the password), up to the last `@` before the next `//` or the end; a `@`, `/`, `#`, `?`, `://` or space in a password is masked with it.
- In any argument and any associative value, the value of `<name>=<value>` or `<name>: <value>` is masked when the name is a secret name, as in `smtp[pw]=<value>`, `dbPw=<value>`, `api_token=<value>`, a query string with `license_key=<value>`, `password="<two words>"` or `Authorization: Bearer <token>`. A name in single or double quotes counts as a name, so a JSON key such as `"smtp_pass":"<value>"` masks its value; a nested object or array after such a key is not quoted and runs to the end of the argument. Any whitespace, newlines included, is allowed around `=` or `:`. A quoted value is masked up to its closing quote, honouring backslash escapes. Inside the query string of a URL, any other value ends at `&`, `;` or `#`, so a signed URL keeps `X-Amz-Expires` but not `X-Amz-Signature`; everywhere else it runs to the end of the argument, because passwords contain `;` and `&`.
- In any argument and any associative value, everything after a PHP-serialized key whose text contains a secret word or is a secret name, as in `s:9:"smtp_pass";` or `s:2:"pw";`, and everything after a tag whose name contains one or is one, as in `<password>`, `<pw>` or `<api_key type="live">`, is masked to the end of the argument: neither shape says where the value ends.
- In any argument and any associative value, the token after the word `bearer` and whitespace is masked, ignoring case and also without a header name: `Bearer abc.def` is stored as `Bearer ***`. `bearer` at the end of a longer word, as in `cupbearer`, does not count.
- Command words stay readable, but a secret word in them masks the positional arguments after them: `user session destroy 1` is stored as `user session destroy ***`, and a plugin's `license activate <key>` keeps its key out of the journal. The command words are known from the same walk through the registered commands as the `sensitive` flags.
- Bytes that are not valid UTF-8 are replaced with U+FFFD, so that the entry can always be written. A command line longer than the `command` column (65,535 bytes) is cut at a character boundary and ends with ` [cut]`.
- A value that does not look like a secret by these rules is stored as typed, for example a secret under a name without a secret word, as in `option update shop_sk sk_live_...`. docs/limitations.md says so, under "Privacy".

### Visibility

Recording is a side effect on every command, so it must never be invisible. When a command closes an entry, the package prints one line with `WP_CLI::log()`: `Recorded as undo entry 17.` (or `Recorded as undo entry 17 (partial: size_limit).`). An entry exists only when there was something to record, so commands whose only writes are excluded print nothing. It is printed only when STDOUT is positively a terminal, so that `--format=json` and other captured output stays clean: `SHELL_PIPE`, which WP-CLI documents for this question, decides when it is set; otherwise `posix_isatty()`, else `stream_isatty()`; without either it is not printed. WP-CLI's `--quiet` hides it. Commands that only read print nothing. `--debug=undo` shows every recording decision: the class, table and reasons of each statement, row counts, and why a check stopped recording. It never prints statement text, `WHERE` clauses or values, because those can hold the same secrets as the command line.

### Retention and limits

Fixed defaults, not settings ("decisions, not options"):

| What | Value |
| --- | --- |
| Entries are kept for | 30 days |
| Size limit per entry | 256 MB of compressed rows |

1.0.0 has no filter and no constant to change them. Filters for the fixed values are on the [roadmap](roadmap.md) for a later release, if there is demand.

Pruning runs when a new entry is closed, never during a command. It deletes the entries whose `started_at` is more than 30 days ago, whatever their status, then the rows whose entry no longer exists. In that order an interrupted prune leaves rows without an entry, which nobody can restore, and never an entry that has lost some of its rows.

How it runs, in 1.0.0:

- Only in the closer's final step, after the entry's closing write is known to be committed, and only when no transaction may be open and autocommit is on. In any other case (the closing write failed, a transaction may be open, autocommit is off, the transaction state is unknown) it is skipped, and a later command prunes. It never runs in the `query` filter, and never in a process that created no entry.
- The cutoff is the closing process's clock in UTC minus 30 times 86,400 seconds, compared with `started_at`, which is written from the same kind of clock.
- Every statement is short and goes by primary key, so that it locks only the rows it deletes and never a gap another process inserts into: `SELECT id FROM <entries> WHERE started_at < %s ORDER BY id LIMIT 100`, then `DELETE FROM <entries> WHERE id IN (...) AND started_at < %s`; then for those ids `SELECT id FROM <rows> WHERE entry_id IN (...) ORDER BY id LIMIT 1000` and `DELETE FROM <rows> WHERE id IN (...)`, repeated. Each runs on its own under autocommit.
- Rows left by an earlier prune that was interrupted are found with `SELECT r.id FROM <rows> AS r WHERE NOT EXISTS (SELECT 1 FROM <entries> AS e WHERE e.id = r.entry_id) ORDER BY r.id LIMIT 1000` and deleted by `id` the same way, also when entries with lower ids are kept. This sweep runs only in a prune that found and deleted expired entries, because only an interrupted prune leaves such rows, and the read scans the rows table's `entry_seq` index; rows an interrupted prune left go at the next prune that deletes expired entries. The statement reads both tables from one snapshot, and an entry row is committed before any of its rows, so a row of another process's entry is never taken for one without an entry; rows another process has not committed are not visible to it.
- One close deletes at most 1,000 entries and 50,000 rows. The rest is left for the next close, so a large backlog never holds the closing process for long.
- A second process recording at the same time is never touched: its entry is newer than the cutoff, its committed rows belong to an entry that exists, and rows it has not committed yet are not visible to these reads.
- An entry still `recording` after 30 days is deleted like any other. If its process is still running, its later journal writes fail and it keeps no entry.
- The prune's queries are package queries: they pass the re-entrancy guard, leave `num_queries`, `$wpdb->queries`, `$EZSQL_ERROR` and the rest of `wpdb`'s state as they were, and are qualified with the entry's database. A failure stops the prune for this close and never changes the entry or the exit code. It prints one warning, which names only the error number (see [Warnings](#warnings) and [open question 11](#open-questions)).

Retention only runs when recorded commands run. On a site where no command is recorded after an entry is 30 days old, that entry stays until the next one closes. `wp undo prune`, once it exists, can remove it earlier.

When an entry reaches the size limit, recording stops for the rest of the command, a warning is printed once, and the entry is marked partial with the reason `size_limit`. The limit counts the compressed `before_data` of the entry; a row that would cross it is not stored. The command itself is never stopped: stopping a search-replace halfway would leave the site in a worse state than finishing it.

The recorder also keeps a list of every touched row in memory, and holds journal rows in memory until a batch is written. On a command that touches millions of small rows, that list alone can reach the PHP memory limit long before 256 MB of journal data, and memory exhaustion would stop the user's command. So when the process gets within 32 MB or a quarter of `memory_limit` (whichever is larger) of the limit, recording stops in the same way, with the reason `size_limit`, and the "Very large commands" bullet of docs/limitations.md names this case. With `memory_limit` at `-1` this check never fires. The check uses `memory_get_usage( true )`, which is what PHP compares with the limit, and runs after every before-image batch and every row held in memory.

The guard also runs before each fetch of rows, against the memory the fetch is predicted to need (see [Before-images](#before-images)), so that a single read of wide rows cannot take the process past the limit. A failed check at close leaves the remaining rows without after-images and makes the entry partial with `size_limit`.

When either limit stops recording, no more before-images are read. Rows held in memory are written as far as the memory guard lets each journal batch run, and the rest are dropped, so that the memory goes back to the command. Rows already in the journal stay and get their after-images at close. Only one of the limit warnings prints, the one for the cause that stopped recording.

A journal write that fails (a full disk, `max_allowed_packet`, a lock wait timeout) or an unexpected error inside the recorder must not stop the command and must not leave an entry that looks complete. Recording stops, one warning names the error, and the entry is marked partial with the reason `recording_error`. If even the entry row cannot be written, the warning says that the command was not recorded. An entry whose closing write fails keeps status `recording` and is never restored.

#### Warnings

The recorder prints these on STDERR with `WP_CLI::warning()`, at most once each per command. `--quiet` hides them, as it hides every warning.

| When | Text |
| --- | --- |
| Option on, but multisite, SQLite or another connection that is not `mysqli` | The refusal text of `wp undo enable` without "Nothing was changed.", followed by `This command is not recorded.` |
| A journal table is missing at the first write, or a journal write fails because a table went missing during the command (`wp db clean`) | `Recording is on, but the journal table <name> is missing. This command is not recorded. Run 'wp undo enable' to recreate it.` |
| `recording_error` | `wp undo stopped recording this command: <error>. The entry is marked partial.` |
| The entry row could not be written, closed or committed, or the closer's `ROLLBACK` failed (the entry keeps status `recording`) | `wp undo could not record this command: <error>.` |
| `size_limit`, the entry reached 256 MB | `The undo entry reached the size limit of 256 MB. Recording stopped; the entry is marked partial.` |
| `size_limit`, the memory check fired | `PHP's memory limit is close. Recording stopped; the entry is marked partial.` |
| `size_limit`, a single row above the fetch budget of 8 MB before the statement | `A row larger than 8 MB cannot be recorded. Recording stopped; the entry is marked partial.` |
| `size_limit`, a single row would not fit into one journal write | `A row does not fit into one journal write under the server's max_allowed_packet. Recording stopped; the entry is marked partial.` |
| Pruning at close failed (the entry is closed as without the failure) | `wp undo could not delete entries older than 30 days (MySQL error <n>).` |

Every error a warning names is the error of the package's own query, never an earlier error of the command, which can hold values.

Journal rows are written in batches of up to 500 rows or 4 MB of compressed data, whichever comes first, so that one write stays below the default `max_allowed_packet` of MariaDB 10.6 (16 MB). Every byte of each row's part of the statement counts against `max_allowed_packet`, read in the session query, minus 256 KB for the rest of the statement: the hex of `before_data`, `pk_json` and `table_name` and the text around them. A row that alone would not fit is not stored, and recording stops with `size_limit`. The package's reads are checked too: a key page longer than `max_allowed_packet` minus 16 KB (room for a comment another filter appends) is not sent, and the statement gets no before-image and adds `unsupported_statement`; a read by key that would be too long is sent in parts. The server never gets a statement from the package that it would drop the connection for, which would lose the command's session.

## Undoing

### Order of checks

Before anything is read for the restore, `wp undo revert` and `wp undo last` run the refusal checks of `wp undo enable` (multisite, a connection that is not `mysqli`), check that both journal tables exist (the error names `wp undo enable`) and match their definition (see [The journal](#the-journal)), and run the session check of [Checks on every run](#checks-on-every-run): `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or `ORACLE` in `sql_mode`, a client or connection character set outside the accepted list, or a results character set other than `utf8mb4` refuse. So do MariaDB's `EMPTY_STRING_IS_NULL`, which would write every empty string back as `NULL`, and a transaction isolation level other than `REPEATABLE-READ` or `SERIALIZABLE` (see [Conflicts](#conflicts)). Each refuses with exit code 1. The isolation level is read from the session; a one-off `SET TRANSACTION ISOLATION LEVEL` without `SESSION`, sent by code inside the `wp undo` process right before the restore, is not seen. Then:

1. The entry exists, belongs to this site and has status `ready`, and the journal holds exactly `row_count` rows for it (one `COUNT(*)` by `entry_id`). Rows deleted by hand, a partial restore of a backup or a recreated `undo_rows` table would otherwise let an undo restore part of the command and report success. A difference refuses with exit code 1 and a message that names the entry and both numbers; it is checked for `ready` entries only, because only their `row_count` is final, and before step 2, so that a damaged journal is never reported as a conflict. A `partial` entry is never restored (exit code 3). An entry with status `recording` is never restored either (exit code 3): its command is still running, or its process ended without closing it (see [When the closer does not run](#when-the-closer-does-not-run)). An `undone` entry is refused with exit code 1. `wp undo last` takes the most recent entry, whatever its status, and refuses it in the same way. It never skips to an older entry, because that would undo a different command than the one the user just ran.
2. No later entry that is not `undone`, whatever its status, touched the same table and key. If one did, that entry has to be undone first: the revert refuses with exit code 2 and names the newest such entry. Table names are compared as the server compares them (`lower_case_table_names`), keys byte for byte. When every later entry is undone, the rows are not compared at all.
3. Every table and row can be restored exactly (see [Restore](#restore)); otherwise exit code 1, with a message that names the table.
4. Conflict detection for every row, without locks. Any conflict: exit code 2. `--dry-run` stops after this step, reports the rows per table and operation that would be restored, writes nothing, and exits with the same codes.
5. Confirmation prompt with a summary, unless `--yes`. A declined or unanswered prompt writes nothing and exits with 1, unlike `WP_CLI::confirm()`, which exits with 0.
6. Restore, in one transaction that repeats steps 1, 2 and 4 with locks before it writes (see [Restore](#restore)).

Nothing is written on any refusal, the journal included.

### Conflicts

For each row, the current state is read by primary key and hashed the same way as the after-image.

| Recorded | Now | Result |
| --- | --- | --- |
| Updated, after-hash X | Row exists, hash X | Restore |
| Updated, after-hash X | Row exists, hash Y | Conflict: changed since |
| Updated or inserted | Row is gone | Conflict: deleted since |
| Deleted | Row is still absent | Restore (re-insert) |
| Deleted | A row with that primary key, or the same values in a unique index, exists | Conflict: key reused |
| Deleted | A row with the same logical key exists (see below) | Conflict: logical key reused |
| Inserted, after-hash X | Row exists, hash X | Restore (delete it) |

For a deleted row, the unique indexes come from [Table details](#table-details); an index with a `NULL` in the row's `before_data` is skipped, because `NULL` never collides.

Some core tables identify an item by columns without a unique index. A deleted row put back under its old primary key would sit beside a newer row for the same item: WordPress reads the oldest meta row first and would show the old value, and a deleted user would return with its old password hash beside a new account with the same login. So a deleted row in these tables, named by their base name after `$wpdb->prefix`, also conflicts when a row with the same values in its logical key exists:

| Table | Logical key |
| --- | --- |
| `postmeta` | `post_id`, `meta_key` |
| `usermeta` | `user_id`, `meta_key` |
| `termmeta` | `term_id`, `meta_key` |
| `commentmeta` | `comment_id`, `meta_key` |
| `users` | `user_login`; `user_email` when not empty |
| `terms` | `slug` |

The key, unique index and logical key reads compare with `=` in SQL, so the column's collation decides: a value that came back in another case or with trailing spaces conflicts, as it would for the application. Rows whose primary key is a recorded row of the same entry and table are left out, because the restore puts them back to their state before the command first. The message names the table, the deleted row's key, the columns and the primary key of the newer row.

The list errs towards refusing. `terms` compares `slug` alone, although WordPress allows one slug in several taxonomies, and a meta row deleted while another row with the same key already existed before the command conflicts too. Both refuse an undo that would have been correct; neither restores a row beside a newer one. Plugin tables are not covered: a deleted row in a table without a unique index on its item identity can return beside a newer row, and docs/limitations.md says so. A duplicate key on a prefix index, which `=` on the full column does not see, still fails the restore's write and rolls it back with exit code 1.

Any conflict means nothing is restored: the undo stops with exit code 2 and names every conflicting row with its table and key. This is the only mode for now. `--conflicts=skip` (restore the rest) and `--conflicts=overwrite` (restore everything, replacing newer changes) may come in a later release, as one option with three values instead of two flags that could be combined in meaningless ways.

The rows are read as the after-images are: per 500 keys, one read of the keys that exist and their size, then the rows in groups of at most 8 MB and 50,000 values, under the memory guard. The check runs twice: once without locks, for `--dry-run` and the summary before the prompt, and again inside the restore's transaction with `SELECT ... FOR UPDATE` by key, so that nothing written between the prompt and the restore is overwritten. Inside the transaction every read of a table locks: a plain read would see the transaction's snapshot, which can be older than the rows the locks hold. A key or logical key that does not exist is locked too, so that no row with it can be inserted before the restore puts the deleted row back. Only `REPEATABLE-READ` and `SERIALIZABLE` lock a missing key, so the revert reads the transaction isolation level before anything is written and refuses with exit code 1 under any other level. Both servers default to `REPEATABLE-READ`.

### Restore

Before anything is written, every table the entry touches is checked, and the undo refuses with exit code 1 and a message that names the table when:

- the table does not use InnoDB, read from `information_schema.TABLES` at revert time. Only InnoDB rolls back, and a restore that could stop halfway is not offered;
- it has no primary key, a temporary table hides it, a key column has a type the package cannot compare exactly, or it has an invisible column (see [Table details](#table-details));
- its current columns differ from the column names in a row's `before_data`, or its primary key differs from the columns of a row's `pk_json`: the structure changed since the command;
- it has a trigger, or another table has a foreign key with `CASCADE`, `SET NULL` or `SET DEFAULT`, for an event the restore fires: `UPDATE` for an updated row, `INSERT` for a deleted row, `DELETE` for an inserted row. Their writes would not be verified.

And every row: a `before_data` that cannot be decoded, a `U` or `D` row without `before_data`, a `U` or `I` row without `after_hash`, an unknown operation, a key that cannot be sent back as an exact literal, a `before_data` whose key columns differ from its `pk_json`, and a restore statement longer than `max_allowed_packet` less the 256 KB margin of journal writes. These checks read the journal in pages of 500 rows, and before-images in groups of at most 4 MB compressed, never the whole entry at once. The rows they read must be exactly `row_count`, and so must the rows the restore reads again and writes inside the transaction; any other number refuses with exit code 1, inside the transaction after a rollback.

The restore runs in one transaction:

1. `START TRANSACTION`, then `SELECT status ... FOR UPDATE` on the entry row. It must still be `ready`.
2. Step 2 of [Order of checks](#order-of-checks) again, and the conflict check with locking reads. Any conflict rolls back with exit code 2.
3. The tables are read again and compared with what the checks saw. The locking reads hold the tables against schema changes until the transaction ends.
4. The rows are written in reverse `seq` order, so dependent writes are undone before the writes they depend on: a `U` row with `UPDATE <table> SET <stored columns> WHERE <pk>`, leaving out the key columns, a `D` row with `INSERT` of its stored columns, an `I` row with `DELETE ... WHERE <pk>`. Generated columns are never assigned. Every value is sent binary safe: text as `CONVERT(UNHEX(<hex>) USING utf8mb4)`, bytes that are not UTF-8 (stored as `{"base64": ...}`) as `UNHEX(<hex>)`, a `BIT` value as a number, never as text, SQL `NULL` as `NULL`, keys as the exact literals of [Before-images](#before-images). Identifiers go through `Statement::quote_identifier()`, values through `$wpdb->prepare()`. Before a row's `before_data` is decoded the memory guard of [Retention and limits](#retention-and-limits) runs against ten times its compressed size, and before its statement is built against eight copies of the decoded row (its hex values, the statement `prepare()` builds, the copy with the package marker, `wpdb`'s filtered copy and the client's buffer, each about twice the row). When it would fire, the restore stops as on a failed statement: everything rolls back and the exit code is 1, instead of a fatal error.
5. Every restored row is read back: an updated or deleted row must give the after-hash of its `before_data`, generated columns included, and an inserted row must be gone.
6. `UPDATE <entries> SET status = 'undone' WHERE id = %d AND status = 'ready'`, which must change one row. `undone_by` stays `NULL`.
7. `COMMIT`.

Any mismatch, failed statement or database error before the `COMMIT` rolls everything back: nothing is changed, the entry stays `ready`, the rows that did not match are listed by table and key, and the exit code is 1. So the status `failed` is never set. Two reverts of one entry are serialised by the lock on the entry row: the second finds it `undone` and refuses with exit code 1.

Rows are written one at a time. A command that swapped the values of a unique key between rows therefore gives an entry that cannot be restored: the first write collides with the other row's current value, the database refuses it, everything rolls back, and the message names the table and the duplicate key, with exit code 1. docs/limitations.md lists this. A restore that defers unique columns is a later release.

For the transaction, `NO_AUTO_VALUE_ON_ZERO` is added to the session's `sql_mode`, so a deleted row whose `AUTO_INCREMENT` column held 0 returns under 0 instead of a new value. The previous `sql_mode` is set back afterwards, after a `COMMIT` and after a rollback.

While the transaction runs, `wpdb`'s reconnect retries are set to 0. After a lost connection `wpdb` would otherwise connect again and send the statement once more, outside the transaction; without retries it stops the process, and the server rolls the transaction back when the connection closes. The connection object is also compared after each statement. If the `COMMIT` itself fails, the message says that the outcome is not known and that the entry's status tells it: `undone` means restored, `ready` means nothing changed.

A `ready` entry without rows (every row dropped at close: inserted and gone, or unchanged) is marked `undone` the same way, with exit code 0 and a message that nothing had to be restored.

After a successful `COMMIT` the object cache is flushed with `wp_cache_flush()`, because restored rows bypass the functions that would normally clean it. Targeted cache cleaning (`clean_post_cache()` and friends) is a later improvement.

An undo is not recorded (see [Checks on every run](#checks-on-every-run)), so it cannot itself be undone. A redo would record the revert atomically, from the rows the locked conflict check reads; that belongs to a later release.

## Performance budget

- Read statements: one prefix check, no regex. Measured: about 0.1 microseconds per statement, against 0.3 to 0.6 for a full regex. On real read commands (`wp post list`, `wp option list`) the filter made no measurable difference (about 200 ms either way, median of at least 5 runs), and 20,000 `SELECT` statements stayed within noise.
- Write statements: for an update, a delete or an upsert, one `SELECT` for `DATABASE()`, one key page per 500 rows and one fetch per group of rows; for an insert, the `DATABASE()` read only. One more by primary key per `DELETE` for the result check, one journal `INSERT` per batch of up to 500 held rows (before-images and inserts) across statements, the table details once per table, plus one `SELECT` and one journal `UPDATE` per 500 touched rows at the end, and one journal `DELETE` per 500 dropped rows. Each before-image row is hashed once in PHP when it is read, for the unchanged-row rule.
- Each close: the prune, one `SELECT` when no entry has expired.
- A plain `wp post update` should not get measurably slower. A search-replace over 100,000 rows may take up to twice as long. Both are measured in the benchmark job, see [testing.md](testing.md).

1.0.0 ships with a benchmark, because these numbers are the reason the design reads before-images per statement and after-images once. `composer bench` creates its own site, measures with recording off and on, reports the median of the runs, and fails when a ratio in `tests/bench/limits.json` is exceeded:

| Measurement | Runs | Limit, on divided by off |
| --- | --- | --- |
| 20,000 `SELECT` statements through `$wpdb` in one `wp eval-file` | 5 | 1.10 |
| `wp post update` of one post | 10 | 1.25 |
| `wp search-replace` over 100,000 `wp_postmeta` rows, PHP mode | 3 | 2.00 |

The benchmark runs in CI on pull requests only and is not part of `composer test`, because shared runners make timings noisy. A ratio above its limit is a finding about the design, not about the limit: the limits in `tests/bench/limits.json` change only with the maintainer's decision.

## Security and privacy

- The journal holds copies of data, including data the user meant to delete. It also keeps rows a statement read but did not change wherever the unchanged-row rule does not drop them (see [The operation of a row](#the-operation-of-a-row)); docs/limitations.md lists the cases under "Privacy". Within the 30 days of retention, a row deleted for an erasure request can be brought back with `wp undo revert`. Retention is short and fixed, and the README says so plainly. `wp undo prune <id>`, which removes one entry, is planned for a later release; today, dropping the two journal tables removes everything recorded.
- The `wp undo` commands are not recorded (see [Checks on every run](#checks-on-every-run)). An undo leaves no entry, and `undone_by` stays `NULL`, so the journal does not say who undid an entry or when.
- No new attack surface on the website: there is no admin screen, no REST route, no front-end code. Everything runs inside the WP-CLI process.
- Restoring writes to the database with the same privileges WP-CLI already has.

## Open questions

Questions 1 to 6 were the assumptions to check before the architecture was final; 7, 8, 10 and 11 are decisions about the public interface; 9 comes from WP-CLI 3.

1. ~~Which WP-CLI hook starts and stops recording?~~ Answered with corrections. A shutdown function closes the entry, but it has to be registered when the package loads and defer itself, because one registered in `before_run_command` does not run after a PHP fatal error. Recording starts on `after_wp_load`, not `before_run_command`, so that `wp eval` and `wp eval-file` are recorded. A single flag replaces the depth counter. See [When](#when). Re-checked on WP-CLI 3.0.1 with the same results, except that an uncaught exception is no longer fatal, memory exhaustion exits with code 1, and a fatal error in an interactive terminal can end the process before the closer runs (see [When the closer does not run](#when-the-closer-does-not-run)).
2. ~~Does `DELETE ... LIMIT n` without `ORDER BY` touch the same rows that `SELECT ... LIMIT n` with the same `WHERE` returns?~~ No, on MySQL 8.0 and MariaDB 10.6, even in one session. `LIMIT` makes the entry partial in 1.0.0. See [`LIMIT`](#limit).
3. With `innodb_autoinc_lock_mode = 2`, are IDs of a multi-row `INSERT` from one statement consecutive in practice? (MySQL documents that they may not be.) Deferred: multi-row inserts make the entry partial in 1.0.0. To be answered by the release that adds them.
4. ~~Can excluding the `cron` option break an undo of `wp cron event` commands?~~ Yes, silently. `cron` is recorded, and a change by another process during the command makes the entry partial. See [Scheduled events](#scheduled-events).
5. ~~Do common drop-ins keep the `query` filter?~~ Yes for HyperDB, LudicrousDB and Query Monitor (read from their source). Other drop-ins may not. A later `wp undo status` may run a test query and report whether the filter fired.
6. ~~Can `WP_CLI_UNDO=0` be read early enough?~~ Yes: `getenv()` and the runner's extra config are available in `after_wp_load`, before any filter is registered.
7. ~~How should `wp undo list` and `wp undo revert` present an entry whose process ended without closing it?~~ Decided: it keeps status `recording` and is refused with exit code 3. See [When the closer does not run](#when-the-closer-does-not-run).
8. ~~Should `wp undo last` take the most recent entry and refuse it when it is not `ready`, instead of the most recent `ready` entry?~~ Decided: it takes the most recent entry and refuses it when it is not `ready`. See [Order of checks](#order-of-checks).
9. ~~In WP-CLI 3, `wp db query` and `wp db import` fall back to `$wpdb` when no `mysql` client is installed. Do their statements reach the recorder?~~ Not when they run as a command of their own: their statements pass the `query` filter, but WordPress does not load and `after_wp_load` does not fire, so recording never starts. Inside a recorded process they are recorded without a client and missed with one; in both cases the entry is marked partial with `bypass_command`. 1.0.0 prints no note. See [Commands that bypass `$wpdb`](#commands-that-bypass-wpdb).
10. ~~Which reason name marks a write sent through another `wpdb` object, or after `$wpdb->select()` switched to another database?~~ Decided: a new reason `other_connection`, because `unsupported_statement` on a plain `UPDATE` would mislead. See [Before-images](#before-images).
11. ~~When pruning fails at close (a lock wait timeout, or another database error), does the command print a warning?~~ Decided: yes, one warning per command that names only the error number. Without one, a site whose prune always fails would keep data longer than 30 days without anyone knowing; with it, every recorded command on that site prints it until the cause is fixed. See [Retention and limits](#retention-and-limits).
