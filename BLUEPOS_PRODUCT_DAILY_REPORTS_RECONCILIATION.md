# RR5 – Posted product daily report reconciliation

## Report paths and accounting basis

- Reports → Daily Reports → Detail Sale + Stock + Profit Loss Report
- Reports → Daily Reports → Business By Group
- Reports → Daily Reports → Profit & Loss Report (also Product Reports → Daily / Monthly P/L)

These three reports now share the verified posted stock trade value reader used by Stock Activity Between Dates. Revenue is the signed tax-exclusive document line amount after both line and allocated invoice discount; posted returns subtract their actual amounts. Original transactions belong to their document date; amendments contribute only their signed delta at the revision date, rather than restating older periods. Net quantities are signed stock movements in base units, and purchases include free received units. Product purchase amounts are tax-exclusive line amounts; invoice-level freight and charges are not allocated to these operational reports.

Example: a two-unit posted sale with 200 gross ex-tax, 20 discount and 30 tax has a 210 invoice total but 180 net product sales; a posted one-unit linked return with 105 total and 90 net ex-tax reduces net sales by 90. The report uses actual return discount allocation, not the stale raw line value. Cost is derived from immutable signed movement cost at posting; missing evidence reports **Unavailable**, not a fabricated zero or current product rate. Amount-only revisions with verified sources may show positive or negative net sales without quantity or movement cost changes. Group/product filters preserve invoice-level discount allocation across all original document lines.

Missing source evidence nulls affected values and aggregate amounts instead of silently presenting incomplete sums. Existing bounded reader limits and scoped permissions remain; use a narrower period or category if a limit is reached. Reports are tenant/branch/warehouse scoped and display operational gross profit, not accounting net income. This report correction does not change stock costing, general ledger inventory control, posted documents, or any historical data; separate accounting posting policy changes are outside RR5 scope. No new migration or table.

## Preview usability

A compact shared Previous/Page/Next control replaces misplaced large form button grids across Salesman Commissions, Dead Stock, Inactive Customers, Outstanding Balances, Price List, Product GL, Purchase Expiry Reference, Stock Activity Between Dates, and Expiry Stock (Verified Lots). Existing BluePOS design remains. Preview and picker query keys include tenant/location/membership scope as applicable so a changed branch or user does not reuse another scope's cached results. Purchase Expiry Reference remains a historical document reference, not verified remaining lots.

## Verification

- PostgreSQL 17.12, disposable `bluepos_test`: ProductDailyReportsTest + StockActivityBetweenDatesReportTest + SalesmanCommissionReportTest passed **22 tests / 523 assertions**. Includes real posted sale/return with invoice discounts, date-separated amount-only revisions, category filtering of full-document discounts, purchase free quantities, missing evidence, signed return-only amounts, and shared-reader regression.
- Frontend design checks (6/6 popup checks), TypeScript and internal production build passed. Existing Vite chunk-size warning is non-blocking.
- Actual Chromium 158 with controlled API fixture: desktop light Salesman Commission and 320px dark Expiry Stock page navigation stay compact on one row; Previous/Next and bounds work. Daily P/L delayed branch-switch confirms the previous scope's preview is removed while loading and the new branch result is displayed.

For populated Alpha acceptance, run the reports for the same date and product filters as the reconciled posted source (including linked returns); compare against posted invoice/return ex-tax values and signed movement cost. Do not require exact equality to accounting inventory GL until that separate policy and posting implementation is reconciled. This local test suite does not claim actual Alpha data acceptance.
