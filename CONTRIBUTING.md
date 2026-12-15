# Contributing

Thank you for helping with wp undo. Bug reports, reviews and pull requests are all welcome.

## Reporting a bug

Open an issue with the bug report form. The commands you ran, in order, matter most: every report becomes a test. Before you report a refusal, check [what it cannot undo](docs/limitations.md), because many refusals are intended.

Security problems go through [SECURITY.md](SECURITY.md), not a public issue.

## Before you change code

- Read [docs/design.md](docs/design.md). It explains why the package works the way it does, and most changes touch one of its decisions.
- Read [AGENTS.md](AGENTS.md). It holds the rules every change follows, for people and coding agents alike. The most important ones:
  - Never restore a row that changed after the command.
  - Never ignore a statement the package does not understand: it marks the entry partial.
  - Never stop the user's command.
  - Never claim in docs or output that something can be undone unless a test proves it.

For a larger change, open an issue first, so we can agree on the approach before you write it.

## Tests

[docs/testing.md](docs/testing.md) explains the test layers and how to run them locally against MySQL 8.0 and MariaDB 10.6.

- Every change comes with a test that fails without it.
- A new statement shape gets a file in `tests/corpus/statements/` with its `.expected.json`.
- A newly supported command gets a round-trip scenario: checksum every table, run the command, undo it, and compare the checksums.
- Do not skip, delete or weaken a test to make a change pass. If you think a test is wrong, say so in the pull request.

`composer test` must pass before a pull request is ready. It runs lint, the coding standard, the unit and integration tests and Behat.

## Style

- PHP 7.4 and newer, WP-CLI's coding standard (`composer phpcs`).
- British English in docs and output text.
- No em-dashes or en-dashes anywhere.
- Every query with a dynamic value uses `$wpdb->prepare()`.

## Pull requests

Keep a pull request to one change, and describe what it fixes and how you tested it. I review every contribution before it is merged.
