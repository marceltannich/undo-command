@AGENTS.md

## Working with Claude Code in this repository

- Larger pieces of work run through `/goal <what should be true afterwards>`. It writes a brief, sends the work to the agents in `.claude/agents/` and closes the goal only when tests, review and docs are done. See `.claude/skills/goal/SKILL.md`.
- Small fixes (a typo, one failing test) do not need `/goal`.
- Agents and the session never commit or push without the maintainer's OK.
- `internal/` is gitignored and holds the maintainer's private notes and the working files of `/goal` (briefs, status log). It may not exist in your clone. Never copy its content into a tracked file, and never link to it from one.
- Hooks in `.claude/settings.json` reject edits that contain em-dashes or en-dashes, or terms from `internal/.denylist` in tracked files, and run `phpcs` on changed PHP files. Fix the content; do not work around the hook.
