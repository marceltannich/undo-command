# wp undo: instructions for coding agents

Context for AI coding agents and human contributors working on this repository. Read [docs/design.md](docs/design.md) before changing anything in `src/`.

## What this package is

A WP-CLI package (`composer type: wp-cli-package`) that records every database write a WP-CLI command makes through `$wpdb`, and reverts one command on request. It has no WordPress plugin, no admin screen, no REST route.

## Rules that are never broken

- **Never restore a conflicting row unless the user explicitly chose to overwrite it** (not possible at all in 1.0.0). Conflict detection exists so that newer data (orders, edits) is never lost silently.
- **Never ignore a statement that is not understood.** Unknown or unsupported statements make the entry partial. Silent gaps are worse than no undo.
- **Never stop the user's command.** Recording problems produce warnings and partial entries; the command itself always runs as it would without the package.
- **Never store secrets in readable form.** Command-line arguments that look like passwords, keys or tokens are masked before they reach the journal.
- **Never claim in docs or output that something can be undone unless a test proves it.**

## Structure

Files marked "planned" do not exist yet.

```
undo-command.php              Package bootstrap: registers the undo command and the recorder
src/
  Undo_Command.php            wp undo enable|disable|list|show|last|revert (prune planned)
  Journal.php                 Reads and writes entries and rows of the journal, runs the prune's queries, marks an entry undone; checked queries
  Journal_Reader.php          Reads entries and their rows for list, show and revert, in pages bounded by bytes
  Journal_Schema.php          The journal tables' definition: creates, inspects and checks them
  Journal_Structure.php       Compares an existing journal table with its definition, without queries
  Statement.php               Classification, literal masking, WHERE and SET extraction; quoting of identifiers
  Recorder.php                Starts recording in after_wp_load, takes each statement of the query filter, settles the previous one
  Statement_Router.php        What a statement that is not a read means: session check, exclusions, rows or reasons
  Statement_Counts.php        The counts of the last statement from mysqli: affected rows, rows matched, errors, insert id
  Pending_Statement.php       The last statement until it is settled, and whether wpdb has sent it
  Run_Checks.php              The checks on every run, before recording starts
  Session.php                 The session check of the first write, staleness, when package queries may run
  Package_Queries.php         Runs the package's own queries; the re-entrancy guard
  Sent_Statements.php         Which statement wpdb really sent (later filters, reads of other objects)
  Entry.php                   The entry's state and its writes: reasons, held rows, warnings, debug lines
  Entry_Closer.php            The two-step close at shutdown
  Row_Recorder.php            Checks before a row write is recorded, the result check, the closing checks
  Insert_Recorder.php         The key of an insert, the read of an upsert, the row an insert added
  Insert_Keys.php             Keys of inserts and the condition of the upsert read, from the statement's literals
  Before_Image.php            Reads rows before a write in groups bounded by bytes, keeps the entry's rows and writes them
  After_Image.php             Reads and hashes every recorded row at close, writes hashes and operations
  Key_Queries.php             The SQL of row reads: key pages, reads by key, exact key literals
  Table_Details.php           Keys, columns, triggers and foreign keys of a table, once per command
  Row_Image.php               Encoding of before_data and pk_json, and the after-hash
  Recording_Limits.php        The size limit, the memory guard and the fetch budget
  Command_Line.php            Builds the stored command line and masks secrets
  Sensitive_Arguments.php     Finds the arguments a command's synopsis marks sensitive
  Excluded_Writes.php         Decides which statements and rows are excluded
  Database_State.php          Saves and restores wpdb's state around the package's own queries
  Transaction_State.php       Tracks whether a transaction may be open
  Output.php                  Sends warnings, the "Recorded as" line and --debug=undo lines to WP-CLI; text safe to print
  Conflicts.php               Compares current rows with recorded after-hashes before an undo
  Reused_Keys.php             Finds newer rows that took the primary key, a unique index or a logical key of a deleted row
  Restore_Plan.php            Checks every recorded row and table before an undo writes anything, and counts them
  Restore_Statements.php      The SQL of the restore's UPDATE, INSERT and DELETE, binary safe
  Restore_Session.php         Refuses sessions an undo cannot run in; sets and sets back the time zone and SQL mode
  Restorer.php                Runs wp undo revert and last: every check, then the restore in one verified transaction
  Retention.php               When old entries are pruned: the cutoff, the batches and the caps per close
tests/
  corpus/statements/          SQL statements and their expected classification
  phpunit/unit/               No database
  phpunit/integration/        WordPress test suite
  bin/run-behat               Runs Behat; leaves out scenarios tagged for another WP-CLI version or database server
  bench/
features/                     Behat scenarios
```

## Conventions

- PHP 7.4 and newer. WordPress 6.0 and newer. WP-CLI 2.8 and newer.
- Namespace `Tannich\Undo_Command\`, PSR-4 from `src/`.
- WP-CLI's coding standard (`WP_CLI_CS`, which is WordPress-Extra with the exceptions a command line tool needs) plus PHPCompatibilityWP, enforced by `composer phpcs`.
- `@since` on the public methods of `Undo_Command` and on the classes and public methods other code depends on. No property docblock that only restates the name or type (`/** @var Journal */` is enough), and no `@param` lines on private methods that only repeat the signature.
- A public docblock that would repeat docs/design.md is one line plus `See docs/design.md "<section>"`. Comments keep the why behind non-obvious SQL and MySQL or MariaDB behaviour.
- Every query with a dynamic value uses `$wpdb->prepare()`. Identifiers go through `Statement::quote_identifier()`.
- Only the Journal classes (`Journal`, `Journal_Schema`, `Journal_Reader`) touch the journal tables.
- British English in docs and output text (`behaviour`, `normalised`). No em-dashes or en-dashes anywhere: code, comments, docs, output.

## Agent setup

`.claude/` holds the setup for Claude Code; other tools can read the same files as plain instructions.

- `agents/`: cto, mysql-expert, implementer, qa-engineer, code-reviewer, security-auditor, docs-writer. Only the implementer changes production code. Reviewers are read-only.
- `skills/goal/`: `/goal <outcome>` runs one piece of work through brief, design check, build, parallel review, fixes, docs and close.
- `rules/`: short rules that load when matching files are touched.
- `hooks/`: reject em-dashes and en-dashes, reject private terms in tracked files, run phpcs on changed PHP files.

## Tests

See [docs/testing.md](docs/testing.md). In short:

- Every change comes with a test that fails without it.
- Every new statement shape gets a corpus file.
- Every supported command gets a round-trip scenario that compares table checksums before the command and after the undo.
- Do not skip, delete or weaken a test to make a change pass.
- `composer test` must pass before a change is done.
