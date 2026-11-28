# Changelog

## 1.0.0 — 2026-11-28

- **Ledger schema.** Four tables on SQLite, MariaDB and Postgres: `purser_calls` (one numeric row per physical provider request, attributed by plugin, feature, project, task, user and run), `purser_context` (estimated tokens per context category), `purser_rates` (immutable, versioned rates as decimal strings per million tokens) and `purser_budgets` (soft monthly limits). Money is stored as integer micro-USD. No prompt or response text is stored. Deleting a user keeps their calls and clears the user.
