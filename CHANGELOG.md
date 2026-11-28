# Changelog

## 1.0.0 — 2026-11-28

- **Ledger schema.** Four tables on SQLite, MariaDB and Postgres: `purser_calls` (one numeric row per physical provider request, attributed by plugin, feature, project, task, user and run), `purser_context` (estimated tokens per context category), `purser_rates` (immutable, versioned rates as decimal strings per million tokens) and `purser_budgets` (soft monthly limits). Money is stored as integer micro-USD. No prompt or response text is stored. Deleting a user keeps their calls and clears the user.
- **The panel.** An admin-only page at `/purser`, linked from the user menu: month-to-date cards (value, calls, tokens, unpriced calls, budget left with its warning level), a daily chart of priced value stacked by vendor, tables by vendor, model, plugin (with its features), project and user, and a context breakdown. Filters for a date range, vendor, plugin and feature. Unpriced calls show as a count, never as $0; local calls show as local ($0). Without AiConnector 1.7.0 or later the panel says so.
