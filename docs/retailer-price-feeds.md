# Retailer price feeds

`prices:export-retailer-feeds` writes separate CSVs for PCPartPicker UK, Scan,
Box, CCL, moreco, and Overclockers UK into `Price Feeds`. The command is
read-only against the component database. It uses existing active component
PCPartPicker product URLs as its seeds, parses the delivered GBP price, and
confirms in-stock merchant pages before setting `in_stock=true`. Failed stock
confirmation stays explicitly unverified.

PCPartPicker's published robots.txt specifies a 60-second crawl delay; the
exporter waits that long between product-page requests. The output manifest
records the run time, coverage count, VAT/delivery assumptions, row count per
file, and any retailer feed with no matching offers. A header-only CSV is not
evidence of retailer coverage.

The current production catalogue has eight active PCPartPicker URLs, all CPU
products. Until more component product URLs are added, these exports are not a
full-catalogue price feed. Retailer prices and supplier snapshots are not
modified by this exporter.

On Windows, `scripts/run-retailer-price-feeds.ps1` loads the production DB
environment without printing it, ensures the existing Byparr task is listening,
then runs the exporter. Task Scheduler runs it daily at 05:00.
The `PCTG Retailer Price Feeds 5AM` task is registered to run at 05:00 local
time with Start When Available and single-instance execution. It uses the
current Windows user's interactive logon, so the user must be signed in for the
scheduled run; failures are recorded in `storage/logs/retailer-price-feeds.log`.
