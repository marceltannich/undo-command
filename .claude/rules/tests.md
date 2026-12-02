---
paths:
  - "tests/**"
  - "features/**"
---

# Tests

Full context: docs/testing.md.

- A change starts with a test that fails without it.
- Every supported command has a round-trip scenario: checksum, command, assert the checksum changed, `wp undo last --yes`, assert the checksum is back to the original.
- Every new statement shape gets a file in `tests/corpus/statements/` with its `.expected.json`.
- Never skip, delete or weaken a test to make a change pass. If a test is wrong, say so in the report and let the maintainer decide.
- Test names describe behaviour: `test_update_with_limit_records_only_limited_rows`, not `test_update_2`.
- No docblocks needed in tests.
