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
the last 90 days. Unpriced calls (no rate for the model yet) are counted, never shown as $0.

## License

MIT. See [LICENSE](LICENSE).
