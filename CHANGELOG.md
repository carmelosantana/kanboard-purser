# Changelog

## 1.1.0 — 2026-12-19

- **MCP tools for app admins.** With McpServer 0.7.0 or later, agents can read AI spending (`purser_spending`: this month's summary with budget status, a breakdown by vendor, model, plugin, feature, project or user, and daily cost) and set a monthly budget (`purser_budget`). Unpriced calls are counted, never shown as $0. Rates stay on the Rates page.

## 1.0.1 — 2026-12-11

- Pill navigation, row headers that read as part of their row, and a chart baseline.

## 1.0.0 — 2026-11-30

- **Ledger schema.** Four tables on SQLite, MariaDB and Postgres: `purser_calls` (one numeric row per physical provider request, attributed by plugin, feature, project, task, user and run), `purser_context` (estimated tokens per context category), `purser_rates` (immutable, versioned rates as decimal strings per million tokens) and `purser_budgets` (soft monthly limits). Money is stored as integer micro-USD. No prompt or response text is stored. Deleting a user keeps their calls and clears the user.
- **The panel.** An admin-only page at `/purser`, linked from the user menu: month-to-date cards (value, calls, tokens, unpriced calls, budget left with its warning level), a daily chart of priced value stacked by vendor, tables by vendor, model, plugin (with its features), project and user, and a context breakdown. Filters for a date range, vendor, plugin and feature. Unpriced calls show as a count, never as $0; local calls show as local ($0). Without AiConnector 1.7.0 or later the panel says so.
- **Rates and budgets.** A Rates page adds append-only rate versions (USD per million tokens, with optional long-context rates and a long-context cache-read rate), imports the bundled seed rates verified 2026-11-28, and reprices calls stored as unpriced, in batches, at the rate in effect when each call was made. A Budgets page sets soft monthly limits for all calls or one vendor, with two warning levels. Every form checks the CSRF token; all three pages are admin-only.
