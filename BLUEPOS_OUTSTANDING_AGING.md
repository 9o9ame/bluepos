# RR-6 — Posted invoice balances and editable FIFO settlement

Branch: `feature/outstanding-aging`. No production deployment or historical backfill.

## Workflow
- Sales with a selected customer store the agreed due date at creation. The default is invoice date plus that customer's credit-limit days; operators can edit it before posting. Historical undated sales stay undated. Existing purchase due dates and dated revision evidence are respected.
- Receiving voucher customer detail lines and payment voucher vendor detail lines can open **Invoice Allocation**. FIFO orders by invoice date and ULID. The operator can change allocations or leave all or part on account.
- Draft allocations do not affect accounting. On posting, selected invoice rows are locked in a deterministic order and each allocation is checked against both the voucher-date and latest posted position. A stale allocation rejects posting atomically. No extra financial journal is created. A true journal reversal releases its allocations as of its reversal date.
- The existing direct sale collection/purchase payment paths, invoice resources, sale due-only list and amendment guards include posted allocations. Ordinary credit-payment markers retain their historical checkout semantics; the aging report only recognizes actual posted accounting evidence. Voucher allocations do not infer a cash refund method.
- Outstanding Balances > Current / Future Due shows dated current and future amounts, undated open invoices, explicitly linked invoice detail, and signed unallocated balance (opening debt, unlinked receipts, overpayments, unsupported historic sources). The signed ledger balance equals known current + future + undated + unallocated. Unknown-only due buckets remain blank. No old receipts are retroactively allocated, and no date is fabricated.
- All lookups are scoped by tenant, branch and exact party account; public references are ULIDs. A bounded query fails closed rather than truncating a balance.

## Schema
Additive migration `2026_12_30_120000_add_invoice_settlement_allocations_and_sale_due_date.php`: nullable `sales.due_date` and `invoice_voucher_allocations` (positive four-decimal amount, one invoice target, unique voucher line/invoice, tenant and branch). Rollback refuses to destroy used due-date/allocation evidence. No posted journal or legacy transaction data is rewritten.

## Verification
Dedicated PostgreSQL 17 test: 2 passed / 67 assertions (actual customer and supplier posted journals, default and editable due date, FIFO, manually adjusted amounts, draft exclusion, exact balance reconciliation, stale post, direct overpayment, wrong party, line limit, repeated post/create, reversal, and due-only filter). UI design check, TypeScript build/typecheck, Vite production build passed. Existing broader regression and GitHub CI are tracked separately. Real browser/print acceptance remains pending.

Local Windows checkout (after verified remote push):
```powershell
cd C:\laragon\www\bluepos
if (git status --porcelain) { throw 'Local changes found' }
git fetch origin
git switch main
git pull --ff-only origin main
cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
php artisan bluepos:migrate-safe --env=testing
php artisan test tests/Feature/InvoiceVoucherAllocationTest.php tests/Feature/OutstandingBalancesReportTest.php tests/Feature/VoucherTest.php
cd C:\laragon\www\bluepos\frontend
npm run ui:check
npm run typecheck
npm run build
```
Only use the migration command on local `bluepos_dev` / `bluepos_test`. Do not use migrate:fresh/reset, production credentials, or historical backfill. RR-4 and RR-6 were merged into main on December 30; local main supports both report changes.
