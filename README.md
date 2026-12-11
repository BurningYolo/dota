# Dota Observer

## Project layout

```text
public/
  assets/constants/   Local hero, item, and ability name mappings
  index.php           Collector dashboard
  cleanup.php         Protected cleanup preview and action
  data.php            Raw JSON and SQLite browser
  match.php           Parsed match research report
data/
  collector.sqlite
  live/                 Per-match JSONL snapshots captured while games run
  final/
script.php            Final-match collector
status.php            CLI status report
cleanup.php           CLI cleanup utility (dry run unless --apply)
deploy/               Ubuntu/Debian systemd service and installer
tests/                Offline feature tests for the web app and collector
Dockerfile            PHP CLI image with cURL and SQLite extensions
compose.yaml           Collector and SSH-tunneled UI containers
```

## View the frontend

From this project directory, run:

```powershell
php -S localhost:8000 -t public
```

Then open <http://localhost:8000>. The web pages read the sibling `data/` directory. Set `DATA_DIR` if the collector stores its files elsewhere.

The collector remains a separate CLI process. Run it continuously with:

```powershell
php script.php
```

For cron, run one discovery/fetch/parse cycle and exit:

```powershell
php script.php --once
```

The collector lock prevents overlapping continuous or cron runs from making duplicate requests.
The collector saves changed live-game states to `data/live/<match_id>.jsonl` while the match appears in `/live`, then fetches final match JSON after it ends. Use **Download all data** to archive the SQLite database, live snapshots, and final match JSON files.

The collector discovers all lobby types by default. Set `LOBBY_TYPES=7` to limit discovery to ranked matches. The Collector settings page lets you choose game modes and lobby types by name; saved filter settings take precedence over the environment defaults.
Open **API usage** on the dashboard for daily request totals, daily-budget usage, and recorded one-shot endpoint counts. OpenDota does not expose billing totals through the API, so this page does not estimate monetary cost.
Open **MMR monitor** to view the collector's latest MMR snapshots. It writes one timestamped summary every 15 minutes from the existing `/live` response, including the configured threshold and live-feed MMR counts/range; it does not make additional API calls.
Open **Cleanup** on the dashboard to review and remove match records without usable final player data. Enable the page by creating a private token in the active data directory (at least 32 characters), then enter it on the page and confirm the deletion. For the default local data directory, generate one with `php -r "file_put_contents('data/cleanup.token', bin2hex(random_bytes(32)) . PHP_EOL);"` and view it with `Get-Content data\cleanup.token`. Keep the token file private; the web page does not run cleanup until it is configured and unlocked.
Open **Match summary** to view ranked-match-only Radiant/Dire win rates, hero picks and wins, item win rates with hero/item artwork, average match duration, and mode totals. It includes every indexed ranked final match saved at least two hours ago and excludes files saved more recently. Item rates are based on items in the final six inventory slots (counted once per player) and matches with known results. Time-series availability is based on whether saved advantage or player gold/XP data can produce a match graph, not on the collector status alone. Summary graph-data coverage uses the same two-hour cutoff; dashboard coverage and per-match availability continue to show all tracked matches. The first visit indexes existing files in batches and caches the results locally.

The match report uses local name mappings from [OpenDota's dotaconstants](https://github.com/odota/dotaconstants). Icons load from Valve's Steam CDN. Opening a match report does not call the OpenDota API.

For Hostinger shared-hosting or VPS deployment instructions, see [deploy/README.md](deploy/README.md).

Run the offline feature tests with:

```powershell
php tests\header_home_links_test.php
php tests\web_features_test.php
php tests\cleanup_web_test.php
php tests\cli_tools_test.php
php tests\collector_features_test.php
```
