# RR-9 — Salesman commission report (2026-12-31)

**Approved business policy:** configurable percentage per salesman on posted net sales after all discounts, excluding tax; subtract actual invoice-linked posted returns after their own discounts. Report only. No payable, journal voucher, payment, or settlement workflow.

## Local acceptance

After the tested change is merged to main:

```powershell
cd C:\laragon\www\bluepos
git switch main
git pull --ff-only origin main

cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
```

1. Reports → Vendor / Customer Reports → Salesman Commissions → **Configure Rates**. Select an active salesman, enter a percentage between 0 and 100, and Save Rate. New salesman definitions continue under Parties → Vendor / Customer / Accounts.
2. Post a new sale assigned to that salesman. For example, ex-tax gross 200 less line discount 20 and invoice discount 10 = 170, at 5% commission = 8.50. Tax is not commissioned.
3. Return an original invoice item using Sales Returns (invoice mode) and post it. A posted linked return of 90 ex-tax subtracts 4.50 at the original 5%, even if current rate has changed.
4. View the date selection including both entries; select All or a salesman. Confirm signed amounts and full-filter commission totals across pages. Changing the configured rate applies only to new posting; historic rows without recorded rate are Unavailable. Blank means unconfigured, explicit 0 means a zero commission.
5. A report-only accounting role can view the report but not configure rates. Rate editing requires both `reports.accounting` and `settings.financial`. Test with actual tenant roles.

Do not run a repeated frontend build during local acceptance; the release CI/deployment build is separate.

## Evidence and data rules

- Nullable NUMERIC(12,8) columns on existing `party_profiles` (configuration) and `sales` (immutable original rate snapshot), with 0–100 checks. No new tables and no historical rate backfill. Generic party/sale APIs do not reveal these fields. The scoped rate endpoint audits changes and serializes updates with original sale posting through the salesman-row lock.
- Original sale date / return date and signed amendment deltas on immutable revision creation date match RR-4's date policy. A revision keeps the original posted rate and adjusts the original net amount. Original rows remain unchanged. No draft, cancelled, unlinked general return, or future revision is silently attributed to the commission.
- `PostedStockTradeValues::allocate` verifies complete invoice totals and spreads the verified posted sale or return header discount across all positive tax-exclusive lines; last positive line absorbs exact 4dp remainder. Commission calculation uses BCMath cumulative 4dp shares and preserves each document total. Revision products show signed differences of before and after calculated commission.
- Returns derive their salesman/rate from the same tenant, branch and warehouse posted source invoice and verified source line links, not caller-provided or current rates. Return posting already records the proportional original invoice discount in its combined header discount. Reconcile actual posted gross, line discounts, allocated header discount and tax; subtract only its posted ex-tax net amount. For a return-only reporting period, negative commission is a real report amount, not capped. No synthetic return amount or discount.
- Unknown rate or unreconciled source is NULL; overall totals are unknown when any applicable row is unknown. Clearly labeled known subtotals are provided separately. General/unverified unlinked returns are not charged to a salesman. Max 31 days, 500 original documents/revisions, 10,000 rows. Export is current-page rows plus clearly labeled all-filter totals.
- Backend regression: `SalesmanCommissionReportTest` exercises original posting, immutable rate, discounts/tax, actual linked returns and revision dates, general return exclusion, role gating, unknown versus explicit zero, cross-tenant denial, public ULIDs, pagination and no report-generated journals. Included in PostgreSQL `bluepos_test` CI. Local/UI browser acceptance remains separate from backend tests.

No production deployment, real customer records changed, or payout feature approved.
