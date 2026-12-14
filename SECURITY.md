# Security

## Supported versions

| Version | Supported |
| --- | --- |
| 0.1.x | Yes |

## Reporting a vulnerability

Please do not open a public issue for a security problem. Report it privately through GitHub instead: [Report a vulnerability](https://github.com/marceltannich/undo-command/security/advisories/new).

Please include the WP-CLI, PHP, WordPress and database versions, the commands you ran and what happened. I will confirm that I got your report within a few days, keep you updated, and credit you in the release notes if you want.

## What counts

wp undo keeps copies of database rows and can write them back, so these are the things I care about most:

- An undo that overwrites newer data without reporting a conflict.
- SQL injection through command arguments, table names or recorded data.
- Secrets that reach the journal unmasked, such as passwords or API keys in a command line.
- Anyone without WP-CLI access reading or changing the journal.

The journal lives in the site's own database. Anyone who can already run WP-CLI or read that database can read the journal too; that is by design and described in [docs/limitations.md](docs/limitations.md#privacy).
