# RR13 report scope/cache regression

The existing authenticated branch switch updated the session and immediately refetched all non-authentication queries. Reports that lacked the active tenant, branch, warehouse and membership in their keys could briefly display the previous location's result. Even keyed reports could race: the old active observer could refetch after the server changed branch, before React mounted the new location key.

## Fix

- Scope report data, report-only pickers and rate dialog to the current authenticated tenant, branch, warehouse and membership. Do not run these requests without an authenticated session. Keep the report scope marker on previously corrected RR5 and remaining report pages too.
- Cancel report requests before the branch switch; on success mark the report cache stale without refetching an old-location observer. The new query key triggers the correct location request, and normal nonreport invalidation behavior is unchanged. A failed switch refetches the active report in the unchanged scope. Pass AbortSignal to report requests, including chunked ledger balances and manually opened, paginated Vendor/Customer Ledger modal requests.
- Preview selection snapshots belong to the current tenant and membership, so another member cannot reuse the previous member's saved selection; same-member branch changes preserve the selected date/mode/filter and fetch new branch data. Existing unscoped preview snapshots are intentionally ignored: reopen Selection Options and Preview once after updating. In-memory selected labels, IDs and report-heading drafts are reset on identity changes, and the manual ledger modal is disposed on location change.
- All existing modes, authorization and calculation bases remain unchanged; this is a frontend display/cache lifecycle correction, not a change to posted values or history. No migration or new table.

## Main affected paths

- Reports → Accounts Reports: Balance Sheet, Cash Book, General Journal, Income Statement, daily/monthly/yearly Income Statement, Trial Balance, Total Turnover.
- Reports → Daily Reports: Daily Business Activity Account wise, Daily Activity Report, existing product daily reports and dependent selectors.
- Reports → Product Reports: Product Ledger, Stock Status plus already-scoped price list, stock activity, product GL and lot/expiry reports.
- Reports → Sales / Vendor / Customer Reports: Top / Special, Vendor/Customer Ledger and Salesman Commission including Configure Rates; existing outstanding, inactive and other next reports.
- Report Headings editor and associated settings picker.

## Regression tests

The existing `npm run ui:check` command now includes two additional tests using actual React Query QueryClient/QueryObserver and preview storage: cancellation before a simulated server location change, stale marking without a wrong-location refetch, correct cached round-trip values; tenant/membership, unauthenticated and legacy preview isolation. This does not require another dependency. TypeScript / UI checks passed. Browser acceptance uses a controlled API fixture, never real private tenant records.

Actual Chromium 158 (controlled API fixture): 1366px dark Income Statement and Balance Sheet, and 320px dark Daily Activity Report all passed pointer-driven branch A→B→A. A's row disappears before delayed B loads; starting a delayed B refresh and switching back to A never renders late B in A; observed report requests were B, B-refresh, A only. A different membership in the same browser session cannot open the previous member's stored preview. The 320px fixture also exposed a responsive shell regression: the last-imported density CSS forced a fixed desktop titlebar height even when branch controls wrap. Restoring auto height only at <=1024px prevents the ribbon from covering the branch selector, while leaving desktop geometry unchanged. Final pointer-based 320px switching passed. Internal production build passed with the existing nonblocking Vite chunk size warning.
