# BluePOS Reports — RR-13 release-readiness gate (2026-11-08)

**Status: NOT COMMERCIAL RELEASE APPROVED (updated 2026-12-31).** The tested report, inventory pilot and barcode changes are merged to main at `d0302148`; all twelve web feature/fix branches have zero unique commits. Production deployment remains prohibited without approval. The original November scope is preserved below for context.

Current verification: local ALPHA synthetic dataset on `5423f708` returned 44/44 report variants successfully and reconciled the reported net sales, commission and invoice aging; local browser acceptance pending. Actual Chromium populated fixtures verified 54 shared and 70 specialized layouts across 320/375/768/1366/1920 widths, with tested complete PDF output across affected reports. See standalone QA documents for exact evidence. Remaining commercial gates are purchase/inventory GL reconciliation policy, controlled lot activation and operational/physical acceptance, printer/scanner calibration and client reference acceptance. Service UI is on hold.

## Validated automated scope

The GitHub `.github/workflows/reports-validation.yml` workflow runs against a fresh PostgreSQL 16 **`bluepos_test`** database (not any persistent development or production database), PHP 8.3, npm locked dependencies, the UI design check, TypeScript typecheck and Vite production build.

Expanded RR-13 gate includes:
- Product stock status/reorder, product ledger, Product GL, stock activity, daily product reports, dead stock, purchase expiry reference.
- Outstanding balances, inactive customers, salesman commission posted source, party ledger and cross-branch summaries.
- Restricted-role 403 authorization checks for stock status, product ledger, GL, stock activity, dead stock, expiry reference, product profit, salesman commission, outstanding and inactive customer endpoints.
- Earlier six-report family, daily activity summary, Trial Balance and report-heading tests to detect cross-report regressions.
- Workflow triggers on changes to relevant accounting readers, stock movement/balance models, purchase/sale effective snapshot readers, report controllers/tests, report routes, and frontend.

These checks are necessary but do not independently prove all report PDF output matches reference screenshots, actual browser printer alignment, spreadsheet import safety, or all production user roles. Validate the exact current PR head SHA and workflow run before claiming green release readiness.

## Unresolved development blockers — cannot be marked complete

| Area | Blocker | Required resolution |
| --- | --- | --- |
| RR-4 Sales & Stock | Sale/purchase and both return source-linked line values and period revision deltas implemented and regression verified (42 tests / 707 assertions); header-only purchase charges intentionally unallocated | Browser/PDF/print reference acceptance; preserve line value vs whole invoice and stock cost distinctions |
| RR-6 Outstanding Balances | Verified invoice allocations and due-date aging implemented; ALPHA test due 95.50 confirmed | Populated browser/print reference acceptance and additional real-client scenarios |
| RR-9 Salesman Commissions | Net-sales percentage implemented and actual ALPHA commission verified; report only | Any payout/approval/JV rules require separate business approval |
| RR-11 Expiry Stock | Verified lot allocations, FEFO/manual selection, returns, revisions, count and projection repair merged as gated pilot | Keep activation OFF until operational acceptance; unsupported source changes and unknown historical lots remain guarded |
| RR-12 Barcode Printing | Actual Chromium PDF geometry/software decoding and atomic label queue verified | Physical label alignment, printer/scanner acceptance; native printer bridge separate |
| RR-2–RR-10 reference parity | Browser/PDF layout, export pages and exact reference formats not completely user accepted | Guided screenshot/print comparison and focused adjustments, preserving frozen UI |

## Final user acceptance before commercial release

1. Pull latest tested `main` after verifying a clean working tree; run additive safe migrations as applicable.
2. Verify permissions for owner, authorized report role and restricted role; confirm tenant/branch/warehouse switching does not leak cached reports.
3. Compare actual report output to supplied reference screenshots/PDFs, with intentional differences for unavailable source data explicitly labeled.
4. Review sales/return/stock/accounting totals with representative posted, amended and reversed cases; ensure all financial values retain required decimal precision.
5. Test CSV formula escaping, print/PDF pagination, barcode label counts and physical printer margins.
6. Review all changes and remaining release blockers; do **not** deploy or activate production features until explicit user approval and required acceptance.

**Forbidden:** `migrate:fresh`, `db:wipe`, `truncate`, `drop`, rewriting frozen report UIs, force-pushing, unapproved merge or deployments.
