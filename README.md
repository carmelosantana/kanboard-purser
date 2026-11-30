# Purser

Purser is an admin ledger of the AI calls Kanboard makes through AiConnector. Each physical provider request becomes one
numeric row: vendor, model, tokens, the rate version it was priced with, and its cost in micro-USD. It never stores
prompt or response text.

## Requirements

- Kanboard 1.2.47 or later
- PHP 8.4 or later
- Recommended: AiConnector 1.7.0 or later, which records Kanboard's own AI calls
- Recommended: Harbor 2.0.0 or later, for the tokens and theme of the Purser pages

Without AiConnector 1.7.0, Purser installs and records nothing.

## Installation

Place the plugin in Kanboard's `plugins/Purser` directory, or install it from ModMenu. Kanboard creates Purser's tables
on the next page load.

## Usage

Admins open **Purser** from the user menu (`/purser`). The cards cover the current month in the application timezone;
the chart, tables and context breakdown follow the filters. The chart spans the chosen date range, up to a year, or
the last 90 days. Unpriced calls (no rate for the model yet) are counted, never shown as $0; local calls (a local Ollama) show
as local ($0).

**Rates** (`/purser/rates`) lists every rate version, in USD per million tokens, and adds new ones: input, cache read,
cache write and output, with optional long-context rates above a token threshold. Versions are append-only; a call is
priced with the version in effect when it was made. **Import seed rates** loads the bundled `Data/rates.seed.json`
(each entry names its source and the date it was checked), all or nothing, and never over a stored version. Purser
does not import them by itself. **Reprice unpriced calls** prices the calls stored before their model had a rate.

**Budgets** (`/purser/budgets`) sets a soft monthly limit for all calls or for one vendor, with two warning levels
(80% and 95% by default). The month card shows what is left and the warning level reached. A budget never blocks a
call.

## License

MIT. See [LICENSE](LICENSE).
