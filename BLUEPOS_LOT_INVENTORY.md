# BluePOS RR-11 — verified batch/expiry inventory (bounded pilot)

**Release status: bounded pilot, verified returns added; new activation remains OFF by default.** Do not enable on normal tenant stock or production until all required tracked operations, real database tests and physical/browser acceptance are complete. No existing product/warehouse is activated by the migration, even when older product flags are enabled. Legacy purchase validation and unclassified stock remain unchanged.

## User paths (when feature is enabled for pilot testing)

- Definition → **Batch & Expiry Setup**: select product in the active warehouse, inspect real on-hand quantity, explicitly configure product tracking fields if necessary, physically verify the actual batch labels, expiry dates and base-unit counts, give a reason, confirm count. The activation requires the exact last-movement identity and full physical quantity, and is audited/idempotent. Negative or inconsistent historical stock is refused. No invoice history is used to guess a lot. Product tracking flags apply across warehouses; activation is warehouse-specific.
- Daily Entries → Purchase Invoice: existing batch/expiry fields are used for inbound known lots, including converted free units.
- Daily Entries → Sales Invoice → Finalize → **Review suggested / manual batches**: eligible FEFO amounts suggested by expiry date, authorized inventory-view users may edit and must apply actual selected base quantities for activated paid lines. Server checks tenant/warehouse/product, lot availability, expiry and conversion again within stock posting. Unconfirmed/expired/stale manual quantities are not silently accepted. Free lines are still posted to stock by server FEFO; held invoices do not reserve lot quantities. Existing sales without activated lots retain their aggregate behavior.
- Linked Purchase Return: original verified received lot and original quantity budget; no recategorization. Linked Sales Return: original verified source allocations restored; single-lot partial or complete remaining multi-lot return supported. Partial returns across multiple source lots require explicit verified quantities against the original sold lots (Verify lots on the return line). General Sales Return: physically verified receipt batch/expiry; General Purchase Return: physically verified existing lot and available quantity in the active warehouse, including expired stock. Select Verify lots on the line and apply exact base quantities; posting revalidates original caps, stock and draft scope. General returns never assert an invented invoice source. Drafts persist verified selections (quantity/product/source changes clear them); drafts do not reserve stock. An amended source cannot be posted against an old return draft.
- Reports → Product Reports → **Expiry Stock (Verified Lots)**: current positive quantities in activated, reconciled expiry lots; include already expired and 7/15/30/60/90-day lookahead. Existing Purchase Expiry Reference is a separate historical reference and must not be mistaken for remaining stock.

- Definition → Printing / Lists → Opening Stock; select a tracked product, quantity/cost, **Verify lots** before Add/Update. Verified incoming batch/expiry quantities must exactly equal the opening entry.
- Daily Entries → Adjustments of Items; on a selected draft line, enter Qty + or Qty −, **Verify lots** and stage the line using the normal entry controls. Receipts use actual physical identities; removals select actual existing lots (expired eligible for removal). Existing cost and adjustment journal unchanged.
- Definition → Definitions → Stock Taking: select a tracked product, enter total counted quantity, **Verify physical lots** (all recorded lots shown, including zero; explicitly count each one, add physically discovered lots if needed). Save draft then Post. The exact last movement must remain unchanged, even for an unchanged aggregate. A zero-net reclassification records signed lot deltas on a single immutable zero movement with no new journal or valuation change. Counts are limited to 500 lot rows per product in this pilot; larger counts fail closed.

- Posted Purchase Invoice amendment: correct existing verified batch/expiry fields and confirm physical verification. The original source must have complete immutable lot evidence and no existing forbidden downstream stock activity; original rows remain unchanged. A batch identity-only correction appends a zero-net movement separately from any valued quantity/cost correction. Conflicting expiry for an existing batch label remains refused; do not edit the lot identity in place.
- Posted Adjustments of Items amendment: enter complete effective corrected lot quantities via Verify lots (not the difference); exact signed deltas restore/remove physical lots, and an unchanged allocation needs no new selection. Current availability is rechecked for the signed correction. The existing revision/journal workflow remains intact. Historical source lacking verified lot evidence is refused.

- Posted Sales Invoice → Update: verify the complete effective sold lot quantities per product, including free goods, using the original sold identities plus live on-hand quantities. Restoring stock returns it only to exact verified own lots; any additional withdrawal is checked for quantity and expiry. A zero-net correction appends a separate zero-value reclassification; quantity correction preserves existing COGS. Original sale/return linkage protections remain: a new linked return against an amended source is not yet released.

## Storage and safeguards

One new table, `product_batches`, is the non-negative operational lot quantity projection. Existing `stock_movements.lot_allocations` JSONB stores immutable signed decimal base quantities plus exact source movement reference on returns. Existing `stock_balances.lot_activation_movement_id` marks explicit verified activation. The original aggregate movement grain, signed quantities, average COGS/valuation, journals and report identity are unchanged. Do not split aggregate movements or infer lot unit cost. Activation appends an audited ZERO quantity/value movement and an explicit unclassified-to-verified allocation with net zero; does not change aggregate quantity, cost, value or GL. Original movement rows stay immutable. Rollback refuses to remove recorded lot evidence.

New activation uses `inventory.lot_activation_enabled`, disabled by default; turning this off blocks further activation only, never removes protections for already activated stock. Every stock write uses the existing tenant advisory transaction lock before stock rows. Known lot amounts may never be negative, even if the tenant allows generic negative stock. Non-expired FEFO uses the later of the server date and sale date (backdating does not bypass expired stock). Exact manual selections are authorized and checked. No historical or unclassified quantity is labeled as remaining expiry stock.

## Remaining blockers — not released

- Posted sale and purchase return amendments still require lot-specific UI and source allocation logic. Any affected active posting currently fails closed and rolls back (including same-quantity amendments). Existing unactivated operations continue normally.
- Stock recalculation refuses inconsistent activated positions; a dedicated immutable allocation projection repair/reconciliation workflow is pending. Do not manually edit balances.
- Transfer/claim/write-off features are not implemented in the existing posting domain; they must preserve lot lineage if added later. No production activation/deployment.
- Real browser, populated data, concurrency and physical barcode/lot acceptance are pending. PostgreSQL CI tests exercise backend activation, purchase/FEFO/manual sale/partial multi-lot and general returns, opening/adjustment/count/reclassification safety, report scoping and legacy posting regression. Local type and design checks are separate; do not claim full deployment readiness.

## Local safe update

```powershell
cd C:\laragon\www\bluepos
git pull --ff-only origin main
cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
```
No repeated frontend build required for ordinary local updates. Build at approved deployment time. Do not enable the pilot on a persistent or production database while the blockers above remain.
