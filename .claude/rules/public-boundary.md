# Public and private files

This repository is public. `internal/` is gitignored and private.

- Anything that helps a stranger contribute is public: code, tests, docs, AGENTS.md, `.claude/` agents, rules, skills and hooks.
- Anything about the maintainer's business, clients, prices, websites or unfinished plans belongs in `internal/` and stays there.
- Never copy text from `internal/` into a tracked file, and never link to `internal/` from one.
- `/goal` briefs, status logs and decision drafts are written to `internal/`. Final decisions move into `docs/design.md` in neutral wording.
- Before any commit, check `git diff --cached` for content that reads like private notes.
