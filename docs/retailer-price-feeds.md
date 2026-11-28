# Retailer price feeds

Two read-only commands write price evidence CSVs into `Price Feeds`:

- `prices:scrape-retailer-feeds` is the full-catalogue collector. It starts from
  **every active component** and searches PCPartPicker, Scan, Amazon.co.uk, CCL,
  AWD-IT and Overclockers UK, plus PCPartPicker offer rows for Box and moreco.
  It writes `pcpartpicker_prices.csv`, `scan_prices.csv`, `box_prices.csv`,
  `ccl_prices.csv`, `moreco_prices.csv`, `amazon_prices.csv`,
  `awd_it_prices.csv` and `overclockers_prices.csv`.
- `prices:export-retailer-feeds` is the legacy exporter. It only follows the
  small set of existing PCPartPicker product URLs and is retained for
  comparison/rollback.

Both commands are read-only against the component database. They never change
`price`, `stock`, `source_url` or `price_checked_at`. All 15 CSV columns and the
existing filenames are preserved; Amazon and AWD-IT simply add two files with
the same header.

## Identity and stock rules

A scraped result is accepted only when it passes fail-closed identity matching
in this order:

1. GTIN/EAN/UPC;
2. exact MPN visible in that result's own markup;
3. a catalogue name that is unique on both sides (retailer titles may append
   descriptions after the full catalogue name). A name that appears on more
   than one active component is excluded from this tier entirely.

Search rank, query wording and "first result" are never identity evidence.
AWD-IT rows are written for visibility only; AWD-IT remains an untrusted source
for catalogue price evidence and is never treated as trusted by
`PcppPriceService`.
B-grade, refurbished, open-box, renewed, bundle, spare-part and accessory-style
rows are rejected. A matched price gets `in_stock=true` only after the actual
merchant page confirms a buy signal; otherwise the row is explicitly marked
unverified or `not_confirmed`. Search pages that show a bot challenge are
classified as `blocked_or_challenge` and never produce a price row.

## Throttling and resuming

PCPartPicker's published `Crawl-delay` is 60 seconds, so the collector waits
60 seconds between PCPartPicker requests by default. Other hosts use 1.5
seconds. Delays are per host, not global, so a slow PCPartPicker run does not
stall unrelated retailers.

A full pass is roughly 2,500 searches plus product confirmations, so the
collector checkpoints every completed `(retailer, component)` task:

```powershell
php artisan prices:scrape-retailer-feeds --resume --max-requests=300
```

`--checkpoint` overrides the default
`storage/app/private/retailer-feed-scrape/checkpoint.json`. `--retailer`,
`--limit`, `--offset`, `--delay`, `--pcpp-delay` and `--dry-run` allow smaller
controlled runs. A checkpoint started with a retailer subset can be resumed
with a superset; the reverse is rejected so completed work is never silently
dropped. For example, run direct retailers first, then resume with all
retailers to add PCPartPicker/Box/moreco offers. When the request budget is hit, the manifest records
`complete: false` and the remaining tasks are marked `skipped_no_budget`; a
later `--resume` finishes only those tasks. Checkpoint state includes the
matched rows, so later runs rebuild the CSVs without re-fetching completed
work.

`--skip-confirm` is available with `--dry-run` only, for fast local inspection
of parsers and query URLs. It cannot be used for a run that writes feeds.

## Manifest

`retailer-price-feed-manifest.json` records the run time, scope, coverage,
VAT/delivery assumptions, delays, request count, per-status failure counts,
completeness, row count per file, and any retailer with no offers. A
header-only CSV is not evidence of retailer coverage.

On Windows, `scripts/run-retailer-price-feeds.ps1` loads the production DB
environment without printing it, ensures the existing Byparr task is listening,
then runs the collector in resumable chunks. Task Scheduler runs it daily at
05:00. The `PCTG Retailer Price Feeds 5AM` task is registered to run at 05:00
local time with Start When Available and single-instance execution. It uses the
current Windows user's interactive logon, so the user must be signed in;
failures are recorded in `storage/logs/retailer-price-feeds.log`.
