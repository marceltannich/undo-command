---
paths:
  - "src/**/*.php"
  - "undo-command.php"
---

# SQL safety

Applies to production code. Full context: AGENTS.md ("Rules that are never broken") and docs/design.md.

- Values in queries go through `$wpdb->prepare()`. No exceptions, also not for "trusted" values read from the database: a stored before-image is user data.
- Table and column names go through the identifier helper only. Never concatenate an identifier that came from parsed SQL, a `SHOW` result or a filter.
- A statement that the classifier does not understand makes the entry partial. It is never skipped silently.
- Queries the package makes itself must not be recorded. Check the re-entrancy guard when you add a query inside the recorder.
- Restores compare before writing (conflict detection) and verify after writing. Do not add a restore path that skips either.
- Binary-safe: column values may hold arbitrary bytes. Do not pass them through string functions that assume UTF-8.
