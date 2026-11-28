# Supplier price feeds

The local importer reads these files from `Price Feeds`:

| Supplier | File | Cost column | Stock column |
| --- | --- | --- | --- |
| FiveTech | `New Fivetech Price List *.xlsx` (exactly one current workbook) | Trade Price 1-49 Units | Qty |
| Caseking | `b2b_ftp_price3_new.csv` | Reseller Price | Stock |
| Westcoast | `PCT700STOCK.csv` | SELL_PRICE | QTY |

Trade prices exclude VAT. Unit costs include 20% VAT before comparison. Supplier delivery is GBP 10 **including VAT per supplier order**, regardless of whether that order contains one or five components. Delivery is added once for each supplier actually used, before the existing system margin and payment-processing calculation. The existing build/customer-delivery allowance remains separate from inbound supplier delivery.

The sourcing service searches all seven supplier combinations, so consolidating parts at a slightly higher unit cost can beat splitting orders. It chooses the lowest whole-build supplier cost, including inbound delivery. Unmatched catalogue parts retain their existing retail prices. Supplier costs do not overwrite the retail catalogue or its PCPartPicker refresh handles.

Preview with `php artisan prices:ingest-suppliers`. Activate a local file snapshot with `php artisan prices:ingest-suppliers --write`. For hosted pricing, run the supplier snapshot migration, then use `php artisan prices:ingest-suppliers --write --database` against the production database. An optional `--directory` selects another local folder. Imports are manual snapshots; no supplier download credentials or refresh schedule are configured.

The importer uses both the separate catalogue `mpn` column and identifiers in `specs`. Names alone are reported for review and never activate a supplier offer. Ambiguous identifiers are rejected by the existing matcher. Unknown stock, due stock, nonpositive prices and recognised refurbished/open-box products are excluded. Feed dates must be within seven days. FiveTech's date comes from its filename; the CSV dates use filesystem modification times, so copying an old CSV must not be treated as evidence of a fresh supplier export.

Matched offers are saved atomically to `storage/app/private/supplier-offers.json`, outside public responses and source control. Imports replace the snapshot only after all three feeds parse successfully. Offers expire after seven days and then the unchanged retail catalogue is used. New build/order snapshots include the selected supplier delivery allocation, so their totals reconcile and later recalculation does not add delivery twice.

The working checkout uses a configured catalogue of 2,708 active components. The first import on 30 October 2026 found 24 usable FiveTech offers, 40 Caseking offers and 47 Westcoast offers across 93 distinct catalogue components. The remaining products require more identifiers or additional supplier coverage. This does not establish that all 2,708 products have supplier stock.

The explicit production connection uses a different catalogue: 2,703 active components. The production import on 30 October 2026 found 16 usable FiveTech offers, 39 Caseking offers and 45 Westcoast offers across 82 distinct components. All 82 production-linked components have real product photos, verified on both `pctechguy.app` and `www.pctechguy.app`. Feed products that have no trusted catalogue match have not been added as new components.

Latest refresh (3 November 2026): the Neon dry run validated all three feeds, then saved 218 trusted in-stock offers across 182 of 201 active components. FiveTech contributed 76 offers, Caseking 22 and Westcoast 120. The Caseking CSV was 95.5 hours old at import, within the seven-day limit. The live `/premium` page was verified to show all 43 systems with supplier-backed prices. Compared with the previous snapshot, 31 system prices increased by GBP 16.24 and 12 increased by GBP 47.90. Component retail prices, Shopify products and publication status were not changed.

Raw feeds are excluded from Git and deployment uploads. Hosted pricing reads the active snapshot from the private `supplier_feed_snapshots` database table, shared with the local importer. It survives deployments and does not depend on writable function storage. The file snapshot remains a local fallback. No public endpoint exposes supplier names or trade costs. New feed exports still need to be imported when prices and stock change.

VAT reference: https://www.gov.uk/charge-reclaim-record-vat
