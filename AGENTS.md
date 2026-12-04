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
undo-command.php              Package bootstrap: registers the undo command (hooks planned)
src/
  Command.php                 wp undo enable|disable (list|show|last|revert|prune|status planned)
  Journal.php                 The only class that reads and writes the journal tables; creates and checks them
  Statement.php               Classification, literal masking, WHERE and SET extraction
  Recorder.php                Planned: starts recording in before_run_command, closes the entry on shutdown
  Before_Image.php            Planned: reads rows before a write
  Conflicts.php               Planned: compares current rows with recorded after-images
  Restorer.php                Planned: applies an undo
  Retention.php               Planned: pruning and size limits
  Bypass_Notice.php           Planned: notices for wp db commands
tests/
  corpus/statements/          SQL statements and their expected classification
  phpunit/unit/               No database
  phpunit/integration/        WordPress test suite
  bench/
features/                     Behat scenarios
```

## Conventions

- PHP 7.4 and newer. WordPress 6.0 and newer. WP-CLI 2.8 and newer.
- Namespace `Tannich\Undo_Command\`, PSR-4 from `src/`.
- WordPress Coding Standards, enforced by `composer phpcs`.
- Every public method has a docblock with `@since`.
- Every query with a dynamic value uses `$wpdb->prepare()`. Identifiers go through `Statement::quote_identifier()`.
- Only `Journal` touches the journal tables.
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
