# BluePOS Async Bulk Import — Implementation and Deployment

**Branch:** `feature/administration`. **Status:** Safer bounded source processing and indexed duplicate-name checks implemented; real production queue availability/performance and 100k-row support remain unverified. **Never deploy directly to production without focused test DB validation.**

## 2026-12-31 import safety and bounded progress

- PostgreSQL tenant + normalized name expression indexes on four existing tables eliminate the unindexed per-row normalized name scan. The checks normalize runs of PostgreSQL whitespace and trim before applying database-collation uppercase to both stored/source values. Existing same-code identities, prior outcomes, prices, stock and historical duplicates are retained. These indexes are **non-unique**; no tables or business data are added/rewritten. Index creation can lock writes on large tables; choose an appropriate maintenance window for approved production migration.
- Stage to a private temporary file and atomically publish it under the tenant/batch lock; a same-source retry replaces a damaged/missing staged file without rewriting existing row outcomes. Worker verifies the canonical original fingerprint before writing any rows.
- Resume by actual persisted source-row checkpoints (bounded current 10,000-row maximum), not the highest source number. Close gaps from interrupted/legacy imports. Same fingerprint preserves original warehouse even via the synchronous compatibility route; do not alter existing opening stock.
- One grouped query for progress/outcome/stock counters replaces separate aggregate scans; counters use the same snapshot. Added existing PostgreSQL CI gate for the entire import feature suite, including these regressions.
- This change **does not** increase XLSX/CSV row limits, bypass posting actions, or promise end-to-end throughput. Test a representative 4,477-row import with the queue worker on a disposable database before production release.

## Implemented

- `POST /api/platform/tenants/{tenantUlid}/imports/async`: platform authorization + recent MFA; validated XLSX/CSV/PDF source is parsed once, canonical fingerprint matched against earlier import, stored in private local disk path, and queued. Re-uploading the same source resumes its checkpointed import rather than reposting opening stock.
- `GET /api/platform/tenants/{tenantUlid}/imports/active`: last ongoing batch for the authenticated authorized platform user.
- `GET /api/platform/tenants/{tenantUlid}/imports/{importUlid}`: tenant-scoped read-only aggregated progress. Exposes only ULID, counters, limited recent warnings; does not return all rows or SQL/internal IDs.
- Background queue `ProcessTenantImport` on dedicated `imports` queue, serialized by overlapping lock; 120 rows/40s bounded service execution, then schedules another job if incomplete.
- Existing `TenantImportService` retains row-level locks, canonical product/party matching, append-only stock movement posting, double-entry protections, validation and source-row checkpoint idempotency. Background path skips expensive all-history response and resumes from persisted source-row checkpoints; per-file duplicate/conflict checks staged once.
- New React UI uploads one time and polls status. Closing the modal no longer stops background work; reopen to reconnect to active batch.
- Non-destructive additive migration: `platform_tenant_imports.source_path` (nullable string), `total_rows` (nullable unsigned integer), `last_error` (nullable string). `down()` reverses only these added columns.
- Focused tests added to `PlatformTenantImportTest.php` for queue dispatch, worker completion, same-file replay, warehouse stock exactly once, tenant isolation, PII-safe failed-worker recovery and refusal to run with a synchronous queue.

## Duplicate-name import protection (2026-11-06)

- Before creating a new **product**, skip a source row when the selected tenant already contains a product with the same whitespace-normalized/case-insensitive name, even when the CODE differs. No price or opening stock is posted for the skipped row.
- Before creating an **account, supplier or customer**, skip a source row when any account/party category in the selected tenant already contains the same whitespace-normalized/case-insensitive name, even if the source CODE differs. Existing party and ledger records remain unchanged.
- Exact existing source CODE identities retain the original read-only `reused` outcome (no mutations); name collisions with *different* codes are counted as `skipped` and receive a descriptive warning. This policy may intentionally skip legitimate same-name but distinct items; review skipped rows after import.
- No tenant-global unique-name constraint or destructive rename/deduplication migration was added. Focused regression test candidates cover duplicate product names, stock/price immutability, duplicate account names across party categories, tenant isolation and mixed unique rows.
- GitHub connector cannot execute PHP tests. Run updated `PlatformTenantImportTest.php` on `bluepos_test` before approval or production deployment.

## 2026-12-31 measured synthetic worker benchmark

Disposable PostgreSQL 17.12 and PHP 8.4.29; exact main source 5423f708. Authenticated async upload of a synthetic 4,477-source-row XLSX (198,879 bytes, 250 positive opening-stock rows); two actual database queue jobs processed 240 checkpoints, worker stopped cleanly, same source re-upload retained its original batch and checkpoints, restarted worker finished, completed re-upload proved unchanged results.

- End-to-end 235.905 seconds; sum of worker elapsed time 228.153 seconds; sampled peak worker RSS approximately 73.4 MiB.
- Exactly 4,475 created, 1 reused same source code, 1 skipped duplicate name, 0 failed; 250 opening postings exactly once, quantity 750.000000 and stock value 9,375.0000. Repeat source did not add rows, stock, journals or duplicate products; 0 failed and residual queue jobs. 43 assertions passed.
- Synthetic fixture and disposable environment only; actual customer input, full positive opening stock, production queue hosting and 10k/100k throughput not measured. No throughput SLA or 100k capability implied.

## Production prerequisites

1. Apply additive migration after deployment and backup review, without refreshing/truncating production DB.
2. `QUEUE_CONNECTION=database` (or a tested supported asynchronous driver). `QUEUE_CONNECTION=sync` is deliberately rejected on the new route.
3. Ensure shared private storage path is visible to both PHP web process and queue worker. A multi-server deployment must use shared storage or a controlled shared filesystem; default `local` is single-server only.
4. Configure a durable worker under Supervisor/systemd/hosting process manager:
   ```bash
   php artisan queue:work database --queue=imports --sleep=1 --tries=5 --timeout=75
   ```
   Queue `retry_after` must exceed timeout (default database retry_after=90). Do not run multiple uncontrolled copies without validating shared cache locks.
5. Cache driver backing `WithoutOverlapping` must support atomic locks across workers.
6. Keep sensitive staged files out of public webroot and log PII-safe messages. Do not change already posted financial/stock rows.
7. If production uses cron-only hosting, review provider-specific worker availability and permissions first. Do not silently fall back to `sync`.
8. Previous 4,477-product import may have partial committed progress; reuse the **identical original file** and chosen tenant/warehouse. Do not run multiple independent versions simultaneously.

## Focused validation

From PowerShell, only on the isolated `bluepos_test`:

```powershell
cd C:\laragon\www\bluepos\backend
$env:APP_ENV = 'testing'
$env:DB_DATABASE = 'bluepos_test'
try {
    php artisan migrate --env=testing --force
    php artisan test tests/Feature/PlatformTenantImportTest.php
} finally {
    Remove-Item Env:APP_ENV -ErrorAction SilentlyContinue
    Remove-Item Env:DB_DATABASE -ErrorAction SilentlyContinue
}
```

The migrate command is additive and test-DB only, **never run it against `bluepos_dev` by mistake**. For production use an approved migration/release procedure instead. Frontend local checks: `cd C:\laragon\www\bluepos\frontend` then `npm run typecheck`; run the full build at deployment. Browser/staging: stage, poll, close/reopen, reload same source, compare warehouse stock and product counts.

## Remaining scalability work — NOT IMPLEMENTED

- Existing `SimpleXlsx::readMatrix` enforces ~10,000 source rows and an expanded-size cap; **100,000-row XLSX is not yet supported**.
- XLSX parse is still synchronous within first upload request; this is expected to be manageable for a few thousand rows but needs streaming worker-side validation for huge workbooks.
- Domain-ledger opening-stock posting remains per product, potentially the dominant processing cost. Do not bypass accounting or manufacture product balances to speed it up.
- Profile before selecting batch-aggregation strategy. 100,000 product rows require streaming parse and staged chunk files/DB rows rather than one in-memory JSON array. No throughput/ETA guarantees until benchmark.
- Permanent worker exhaustion sets a PII-safe `last_error`, shown as `attention_required` in the progress response and dialog. Re-uploading the same source clears the worker error and resumes row checkpoints; queue worker availability must still be verified.
- This is a staged throughput improvement (request/parse overhead removed and progress detached from the browser), **not** a verified 100k-row bulk import engine.

## Source changes

Added: `AsyncTenantImportService.php`, `ProcessTenantImport.php`, `2026_11_05_180000_add_async_fields_to_platform_tenant_imports.php`.

Changed: `TenantImportService.php`, `TenantImportController.php`, `routes/platform.php`, `frontend/src/api/platform.ts`, `frontend/src/components/platform/TenantImportModal.tsx`, `PlatformTenantImportTest.php`.
