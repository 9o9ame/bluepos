<?php

namespace App\Reports;

use App\Actions\Purchases\BuildPurchaseEffectiveSnapshotAction;
use App\Actions\Purchases\BuildPurchaseReturnEffectiveSnapshotAction;
use App\Actions\Sales\BuildSaleEffectiveSnapshotAction;
use App\Actions\Sales\BuildSaleReturnEffectiveSnapshotAction;
use App\Exceptions\ApiException;
use App\Models\DocumentRevision;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Period sales and purchase product-line values from immutable original postings and
 * revision deltas. Each quantity is reconciled to its actual movement source.
 * Inventory cost is never treated as revenue.
 */
final class PostedStockTradeValues
{
    private const TYPES = ['sale', 'sale_amendment', 'sale_return', 'sale_return_amendment', 'purchase', 'purchase_amendment', 'purchase_return', 'purchase_return_amendment'];
    private const DOCUMENT_LIMIT = 2000;
    private const MOVEMENT_LIMIT = 20000;

    public function __construct(
        private readonly BuildSaleEffectiveSnapshotAction $sales,
        private readonly BuildSaleReturnEffectiveSnapshotAction $returns,
        private readonly BuildPurchaseEffectiveSnapshotAction $purchases,
        private readonly BuildPurchaseReturnEffectiveSnapshotAction $purchaseReturns,
    ) {}

    /** @return array{products:array<int,array<string,?string>>,movement_values:array<string,?string>} */
    public function read(TenantContext $context, CarbonImmutable $from, CarbonImmutable $to, Collection $products, array $kinds = ['sale', 'sale_return', 'purchase', 'purchase_return']): array
    {
        if ($products->isEmpty() || $kinds === []) return ['products' => [], 'movement_values' => []];
        $productIds = $products->pluck('id', 'ulid')->all();
        // Daily product-profit readers only need sales and sale returns.
        // Avoid reading unrelated purchase sources or applying their limits.
        $types = array_values(array_filter(self::TYPES, static fn ($type) =>
            in_array(str_replace('_amendment', '', $type), $kinds, true)));
        $movements = DB::table('stock_movements')
            ->where('tenant_id', $context->tenantId())
            ->where('branch_id', $context->branchId())
            ->where('warehouse_id', $context->warehouseId())
            ->whereIn('product_id', array_values($productIds))
            ->whereIn('movement_type', $types)
            ->whereBetween('occurred_at', [$from, $to])
            ->limit(self::MOVEMENT_LIMIT + 1)
            ->get(['id', 'ulid', 'product_id', 'movement_type', 'reference_type', 'reference_ulid', 'reference_line_ulid', 'quantity', 'total_cost', 'idempotency_key']);
        $this->guardCount($movements->count(), self::MOVEMENT_LIMIT);

        $byKey = [];
        foreach ($movements as $movement) {
            $expectedReference = match ($movement->movement_type) {
                'purchase' => 'purchase_invoice',
                'purchase_amendment' => 'purchase_invoice_amendment',
                default => $movement->movement_type,
            };
            if ($movement->reference_type !== $expectedReference) continue;
            $key = str_ends_with($movement->movement_type, '_amendment')
                ? $movement->idempotency_key
                : $movement->movement_type.':'.$movement->reference_ulid.':'.$movement->reference_line_ulid;
            if (is_string($key) && $key !== '') $byKey[$key][] = $movement;
        }

        $used = [];
        $rows = [];
        $movementValues = [];
        $record = function (string $kind, string $key, int $productId, string $qty, ?string $amount, bool $requiresMovement = true, ?string $costDelta = null) use (&$rows, &$used, &$movementValues, $byKey): void {
            $matches = $byKey[$key] ?? [];
            $valid = $amount !== null;
            // Original postings and nonzero amendment deltas each write one
            // movement for this exact source key. Zero quantity price-only
            // amendments legitimately do not have a movement.
            if (! $requiresMovement) {
                $valid = $valid && $matches === [];
            } else {
                $movement = count($matches) === 1 ? $matches[0] : null;
                $valid = $valid && $movement !== null && ! isset($used[$movement->id])
                    && $movement->movement_type === ($kind.(str_contains($key, '-amend-stock:') ? '_amendment' : ''))
                    && (int) $movement->product_id === $productId
                    && bccomp((string) $movement->quantity, in_array($kind,['sale','purchase_return'],true) ? bcsub('0', $qty, 6) : $qty, 6) === 0
                    && ($costDelta === null || ($movement->total_cost !== null && bccomp((string)$movement->total_cost,$costDelta,4) === 0));
                if ($movement !== null && (int) $movement->product_id === $productId) {
                    $used[$movement->id] = true;
                    $movementValues[$movement->ulid] = $valid
                        ? (str_ends_with($kind,'_return') ? bcsub('0', $amount, 4) : $amount) : null;
                }
            }
            $this->add($rows, $productId, $kind, $valid ? $amount : null);
        };

        $specs = [
            'sale' => [Sale::class, 'sale_date', 'sale_invoice', $this->sales, 'sale-amend-stock:'],
            'sale_return' => [SaleReturn::class, 'return_date', 'sale_return', $this->returns, 'sale-return-amend-stock:'],
            'purchase' => [PurchaseInvoice::class, 'invoice_date', 'purchase_invoice', $this->purchases, 'purchase-amend-stock:'],
            'purchase_return' => [PurchaseReturn::class, 'return_date', 'purchase_return', $this->purchaseReturns, 'purchase-return-amend-stock:'],
        ];
        foreach ($specs as $kind => [$model, $date, $revisionType, $reader, $amendPrefix]) {
            if (! in_array($kind, $kinds, true)) continue;
            $scope = $model::query()->forTenant($context->tenantId())
                ->where('branch_id', $context->branchId())
                ->where('warehouse_id', $context->warehouseId())
                ->where('status', 'posted');
            $relation = $kind === 'sale' ? 'items' : 'lines';
            $originals = (clone $scope)->whereBetween($date, [$from->toDateString(), $to->toDateString()])
                ->whereHas($relation, fn ($q) => $q->whereIn('product_id', array_values($productIds)));
            $this->guardCount((clone $originals)->count(), self::DOCUMENT_LIMIT);
            // Original lines remain immutable after amendment. Intentionally
            // load the original snapshot, not the future latest revision.
            $relations = match ($kind) {
                'sale' => ['customer','salesmanParty','branch','warehouse','items.product','items.unit','items.saleScheme'],
                'sale_return' => ['sale','customer','settlementAccount','salesmanParty','branch','warehouse','lines.product.category','lines.unit','lines.saleItem','refunds.account'],
                'purchase' => ['supplier','branch','warehouse','purchaseOrder','lines.product','lines.unit','lines.purchaseOrderLine'],
                'purchase_return' => ['supplier','branch','warehouse','purchaseInvoice','lines.product','lines.unit','lines.purchaseInvoiceLine'],
            };
            foreach ($originals->with($relations)->orderBy('id')->lazyById(100) as $document) {
                $document->setRelation('latestRevision', null);
                foreach ($this->allocate($kind, $reader->current($document)) as $line) {
                    $productId = $productIds[$line['product']] ?? null;
                    if ($productId === null) continue;
                    $record($kind, $kind.':'.$document->ulid.':'.$line['ulid'], (int) $productId, $line['qty'], $line['amount']);
                }
            }

            $revisions = DocumentRevision::query()->forTenant($context->tenantId())
                ->where('branch_id', $context->branchId())
                ->where('warehouse_id', $context->warehouseId())
                ->where('document_type', $revisionType)
                ->whereBetween('created_at', [$from, $to]);
            $this->guardCount((clone $revisions)->count(), self::DOCUMENT_LIMIT);
            $revisionRows = $revisions->orderBy('id')->get();
            $verified = (clone $scope)->whereIn('ulid',$revisionRows->pluck('document_ulid')->unique()->all())->pluck('ulid')->flip();
            foreach ($revisionRows as $revision) {
                // Do not trust the JSON snapshot to establish document scope.
                if (! $verified->has($revision->document_ulid)) continue;
                $before = $this->byProduct($this->allocate($kind, $revision->before_snapshot ?? []));
                $after = $this->byProduct($this->allocate($kind, $revision->after_snapshot ?? []));
                foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $ulid) {
                    $productId = $productIds[$ulid] ?? null;
                    if ($productId === null) continue;
                    $old = $before[$ulid] ?? ['qty' => '0.000000', 'amount' => '0.0000', 'raw_stock_value' => '0.0000'];
                    $new = $after[$ulid] ?? ['qty' => '0.000000', 'amount' => '0.0000', 'raw_stock_value' => '0.0000'];
                    $qty = bcsub($new['qty'], $old['qty'], 6);
                    $amount = $new['amount'] === null || $old['amount'] === null ? null : bcsub($new['amount'], $old['amount'], 4);
                    // Purchase price revisions can write a zero-quantity
                    // stock-value delta. Match it exactly when required; a
                    // discount-only amendment has no stock movement.
                    $costDelta = $kind === 'purchase' && $old['raw_stock_value'] !== null && $new['raw_stock_value'] !== null
                        ? bcsub($new['raw_stock_value'],$old['raw_stock_value'],4) : null;
                    if ($kind === 'purchase' && $costDelta === null) $amount = null;
                    $requiresMovement = bccomp($qty,'0',6) !== 0 || ($costDelta !== null && bccomp($costDelta,'0',4) !== 0);
                    if (!$requiresMovement && $amount !== null && bccomp($amount, '0', 4) === 0) continue;
                    $record($kind, $amendPrefix.$revision->document_ulid.':'.$revision->revision_number.':'.$ulid,
                        (int) $productId, $qty, $amount, $requiresMovement, $requiresMovement ? $costDelta : null);
                }
            }
        }

        // Standalone, mismatched, duplicate or legacy movements without a
        // verified posted source make the applicable amount unavailable.
        foreach ($movements as $movement) {
            if (! isset($used[$movement->id])) {
                $this->add($rows, (int) $movement->product_id,
                    str_replace('_amendment','',$movement->movement_type), null);
            }
        }
        foreach ($rows as &$row) {
            $row['net_sale_value'] = $row['sale_value'] === null || $row['sale_return_value'] === null
                ? null : bcsub($row['sale_value'], $row['sale_return_value'], 4);
            $row['net_purchase_value'] = $row['purchase_value'] === null || $row['purchase_return_value'] === null
                ? null : bcsub($row['purchase_value'], $row['purchase_return_value'], 4);
        }
        unset($row);
        return ['products' => $rows, 'movement_values' => $movementValues];
    }

    /** Apply the invoice-level discount across ALL positive tax-exclusive
     * lines, not just the selected products. The last line takes the exact
     * 4dp remainder. Snapshot totals must reconcile before publishing values.
     */
    public function allocate(string $kind, array $snapshot): array
    {
        $items = $snapshot[$kind === 'sale' ? 'items' : 'lines'] ?? [];
        if (! is_array($items) || $items === []) throw new ApiException('REPORT_SOURCE_INCOMPLETE', 'A posted source snapshot has no reliable product lines.', 422);
        $lines = [];
        $seen = [];
        $valid = true;
        $netLines = '0.0000';
        $positive = [];
        $positiveTotal = '0.0000';
        // Sale-return posting calculates totals from line gross/discount/tax,
        // then adds the actual proportional original invoice discount to its
        // header discount. Unlike Sale, a return has no separate header field.
        $returnGross = '0.0000';
        $returnLineDiscount = '0.0000';
        $returnTax = '0.0000';
        foreach (is_array($items) ? $items : [] as $item) {
            $product = $item['product']['ulid'] ?? null;
            $ulid = $item['ulid'] ?? null;
            $purchase = str_starts_with($kind,'purchase');
            $qty = $this->decimal($item[$purchase ? 'base_quantity' : 'stock_quantity'] ?? null, 6);
            $rawStockValue = '0.0000';
            if ($kind === 'purchase') {
                $free = $this->decimal($item['free_pcs'] ?? null,6);
                $conversion = $this->decimal($item['conversion_factor'] ?? null,8);
                $paid = $this->decimal($item['quantity'] ?? null,6);
                $cost = $this->decimal($item['unit_cost'] ?? null,4);
                $rawStockValue = $paid === null || $cost === null ? null : bcmul($paid,$cost,4);
                $qty = $qty === null || $free === null || $conversion === null ? null : bcadd($qty,bcmul($free,$conversion,6),6);
                if ($rawStockValue === null) $valid = false;
            }
            $total = $this->decimal($item['line_total'] ?? null, 4);
            $tax = $this->decimal($item['tax_amount'] ?? null, 4);
            $furtherTax = $kind === 'purchase' ? $this->decimal($item['further_tax_amount'] ?? null,4) : '0.0000';
            if (! is_string($product) || ! is_string($ulid) || $qty === null || $total === null || $tax === null || $furtherTax === null) $valid = false;
            if (! is_string($product) || $product === '') throw new ApiException('REPORT_SOURCE_INCOMPLETE', 'A posted source line has no reliable product reference.', 422);
            if (is_string($ulid)) { if (isset($seen[$ulid])) $valid = false; $seen[$ulid] = true; }
            $amount = $total !== null && $tax !== null && $furtherTax !== null ? bcsub(bcsub($total, $tax, 4),$furtherTax,4) : null;
            if ($kind === 'sale_return') {
                $gross = $this->decimal($item['gross_amount'] ?? null, 4);
                $lineDiscount = $this->decimal($item['discount_amount'] ?? null, 4);
                if ($gross === null || $lineDiscount === null || $tax === null) {
                    $valid = false;
                    $amount = null;
                } else {
                    // Match RecalculateSaleReturnTotalsAction::calculateTotals;
                    // independently prorated line_total can round differently.
                    $amount = bcsub($gross, $lineDiscount, 4);
                    $returnGross = bcadd($returnGross, $gross, 4);
                    $returnLineDiscount = bcadd($returnLineDiscount, $lineDiscount, 4);
                    $returnTax = bcadd($returnTax, $tax, 4);
                }
            }
            if ($amount !== null && bccomp($amount, '0', 4) < 0) $valid = false;
            $index = count($lines);
            $lines[] = ['product' => $product, 'ulid' => is_string($ulid) ? $ulid : '', 'qty' => $qty ?? '0.000000', 'amount' => $amount, 'raw_stock_value' => $rawStockValue];
            if ($amount !== null) {
                $netLines = bcadd($netLines, $amount, 4);
                if (bccomp($amount, '0', 4) > 0) {
                    $positive[] = $index;
                    $positiveTotal = bcadd($positiveTotal, $amount, 4);
                }
            }
        }
        $subtotal = $this->decimal($snapshot['subtotal'] ?? null, 4);
        $discount = $this->decimal($snapshot['discount_amount'] ?? null, 4);
        $invoiceDiscount = $kind === 'sale' ? $this->decimal($snapshot['invoice_discount_amount'] ?? null, 4) : '0.0000';
        $tax = $this->decimal($snapshot['tax_amount'] ?? null, 4);
        $grand = $this->decimal($snapshot['grand_total'] ?? null, 4);
        if (in_array(null, [$subtotal, $discount, $invoiceDiscount, $tax, $grand], true)) $valid = false;
        if ($valid && $kind === 'sale_return') {
            // Separate the posted combined header discount into line and
            // invoice portions, without recalculating from today's sale data.
            if (bccomp($returnGross, $subtotal, 4) !== 0
                || bccomp($returnTax, $tax, 4) !== 0
                || bccomp($discount, $returnLineDiscount, 4) < 0) {
                $valid = false;
            } else {
                $invoiceDiscount = bcsub($discount, $returnLineDiscount, 4);
                $discount = $returnLineDiscount;
            }
        }
        $net = $valid ? bcsub(bcsub($subtotal, $discount, 4), $invoiceDiscount, 4) : '0.0000';
        // Purchases intentionally report product line value, not the invoice
        // header freight/loading/charges/other discount/trade offer/tax.
        // Reconcile the entire header, but do not invent per-product allocation.
        if ($valid) {
            $expectedGrand = bcadd($net,$tax,4);
            if ($kind === 'purchase') {
                foreach (['further_tax_amount','freight_amount','loading_amount','other_charges','other_discount','trade_offer','advance_tax_amount','round_off'] as $field) {
                    $value = $this->decimal($snapshot[$field] ?? null,4,in_array($field,['advance_tax_amount','round_off'],true));
                    if ($value === null) { $valid = false; break; }
                    $expectedGrand = in_array($field,['other_discount','trade_offer'],true)
                        ? bcsub($expectedGrand,$value,4) : bcadd($expectedGrand,$value,4);
                }
            }
            if (bccomp($net,'0',4)<0 || bccomp($expectedGrand,$grand,4)!==0
                || bccomp($netLines,bcsub($subtotal,$discount,4),4)!==0) $valid=false;
        }
        $difference = bcsub($net, $netLines, 4);
        if ($valid && bccomp($difference, '0', 4) !== 0) {
            if (! in_array($kind, ['sale', 'sale_return'], true) || bccomp($netLines, bcsub($subtotal, $discount, 4), 4) !== 0 || $positive === []) {
                $valid = false;
            } else {
                $remaining = $difference;
                $last = end($positive);
                foreach ($positive as $index) {
                    $allocation = $index === $last ? $remaining
                        : bcdiv(bcmul($difference, $lines[$index]['amount'], 8), $positiveTotal, 4);
                    $lines[$index]['amount'] = bcadd($lines[$index]['amount'], $allocation, 4);
                    $remaining = bcsub($remaining, $allocation, 4);
                    if (bccomp($lines[$index]['amount'], '0', 4) < 0) $valid = false;
                }
            }
        }
        if (! $valid) foreach ($lines as &$line) $line['amount'] = null;
        unset($line);
        return $lines;
    }

    private function decimal(mixed $value, int $scale, bool $signed = false): ?string
    {
        if (! is_string($value) && ! is_int($value)) return null;
        $value = (string) $value;
        return preg_match('/^'.($signed ? '-?' : '').'\d+(?:\.\d{1,'.$scale.'})?$/D', $value) ? bcadd($value, '0', $scale) : null;
    }

    private function byProduct(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $key = $line['product'];
            $row = $rows[$key] ?? ['qty' => '0.000000', 'amount' => '0.0000', 'raw_stock_value' => '0.0000'];
            $row['qty'] = bcadd($row['qty'], $line['qty'], 6);
            $row['amount'] = $row['amount'] === null || $line['amount'] === null ? null : bcadd($row['amount'], $line['amount'], 4);
            $row['raw_stock_value'] = $row['raw_stock_value'] === null || $line['raw_stock_value'] === null
                ? null : bcadd($row['raw_stock_value'],$line['raw_stock_value'],4);
            $rows[$key] = $row;
        }
        return $rows;
    }

    private function add(array &$rows, int $id, string $kind, ?string $amount): void
    {
        $rows[$id] ??= ['sale_value' => '0.0000', 'sale_return_value' => '0.0000', 'purchase_value' => '0.0000', 'purchase_return_value' => '0.0000'];
        $key = $kind.'_value';
        $rows[$id][$key] = $rows[$id][$key] === null || $amount === null ? null : bcadd($rows[$id][$key], $amount, 4);
    }

    private function guardCount(int $count, int $max): void
    {
        if ($count > $max) throw new ApiException('REPORT_TOO_LARGE', 'Select a shorter date range or narrow the product search; no monetary rows were truncated.', 422);
    }
}
