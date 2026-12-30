<?php

namespace App\Reports;

use App\Actions\Sales\BuildSaleEffectiveSnapshotAction;
use App\Actions\Sales\BuildSaleReturnEffectiveSnapshotAction;
use App\Exceptions\ApiException;
use App\Models\DocumentRevision;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Period revenue and return values from immutable original postings and
 * revision deltas. Each quantity is reconciled to its actual movement source.
 * Inventory cost is never treated as revenue.
 */
final class PostedStockTradeValues
{
    private const TYPES = ['sale', 'sale_amendment', 'sale_return', 'sale_return_amendment'];
    private const DOCUMENT_LIMIT = 2000;
    private const MOVEMENT_LIMIT = 20000;

    public function __construct(
        private readonly BuildSaleEffectiveSnapshotAction $sales,
        private readonly BuildSaleReturnEffectiveSnapshotAction $returns,
    ) {}

    /** @return array{products:array<int,array{sale_value:?string,sale_return_value:?string,net_sale_value:?string}>,movement_values:array<string,?string>} */
    public function read(TenantContext $context, CarbonImmutable $from, CarbonImmutable $to, Collection $products): array
    {
        if ($products->isEmpty()) return ['products' => [], 'movement_values' => []];
        $productIds = $products->pluck('id', 'ulid')->all();
        $movements = DB::table('stock_movements')
            ->where('tenant_id', $context->tenantId())
            ->where('branch_id', $context->branchId())
            ->where('warehouse_id', $context->warehouseId())
            ->whereIn('product_id', array_values($productIds))
            ->whereIn('movement_type', self::TYPES)
            ->whereBetween('occurred_at', [$from, $to])
            ->limit(self::MOVEMENT_LIMIT + 1)
            ->get(['id', 'ulid', 'product_id', 'movement_type', 'reference_type', 'reference_ulid', 'reference_line_ulid', 'quantity', 'idempotency_key']);
        $this->guardCount($movements->count(), self::MOVEMENT_LIMIT);

        $byKey = [];
        foreach ($movements as $movement) {
            if ($movement->reference_type !== $movement->movement_type) continue;
            $key = str_ends_with($movement->movement_type, '_amendment')
                ? $movement->idempotency_key
                : $movement->reference_type.':'.$movement->reference_ulid.':'.$movement->reference_line_ulid;
            if (is_string($key) && $key !== '') $byKey[$key][] = $movement;
        }

        $used = [];
        $rows = [];
        $movementValues = [];
        $record = function (string $kind, string $key, int $productId, string $qty, ?string $amount) use (&$rows, &$used, &$movementValues, $byKey): void {
            $matches = $byKey[$key] ?? [];
            $valid = $amount !== null;
            // Original postings and nonzero amendment deltas each write one
            // movement for this exact source key. Zero quantity price-only
            // amendments legitimately do not have a movement.
            if (bccomp($qty, '0', 6) === 0 && str_contains($key, '-amend-stock:')) {
                $valid = $valid && $matches === [];
            } else {
                $movement = count($matches) === 1 ? $matches[0] : null;
                $valid = $valid && $movement !== null && ! isset($used[$movement->id])
                    && $movement->movement_type === ($kind.(str_contains($key, '-amend-stock:') ? '_amendment' : ''))
                    && (int) $movement->product_id === $productId
                    && bccomp((string) $movement->quantity, $kind === 'sale' ? bcsub('0', $qty, 6) : $qty, 6) === 0;
                if ($movement !== null && (int) $movement->product_id === $productId) {
                    $used[$movement->id] = true;
                    $movementValues[$movement->ulid] = $valid
                        ? ($kind === 'sale' ? $amount : bcsub('0', $amount, 4)) : null;
                }
            }
            $this->add($rows, $productId, $kind, $valid ? $amount : null);
        };

        $specs = [
            'sale' => [Sale::class, 'sale_date', 'sale_invoice', $this->sales, 'sale-amend-stock:'],
            'sale_return' => [SaleReturn::class, 'return_date', 'sale_return', $this->returns, 'sale-return-amend-stock:'],
        ];
        foreach ($specs as $kind => [$model, $date, $revisionType, $reader, $amendPrefix]) {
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
            $relations = $kind === 'sale'
                ? ['customer','salesmanParty','branch','warehouse','items.product','items.unit','items.saleScheme']
                : ['sale','customer','settlementAccount','salesmanParty','branch','warehouse','lines.product.category','lines.unit','lines.saleItem','refunds.account'];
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
                    $old = $before[$ulid] ?? ['qty' => '0.000000', 'amount' => '0.0000'];
                    $new = $after[$ulid] ?? ['qty' => '0.000000', 'amount' => '0.0000'];
                    $qty = bcsub($new['qty'], $old['qty'], 6);
                    $amount = $new['amount'] === null || $old['amount'] === null ? null : bcsub($new['amount'], $old['amount'], 4);
                    if ($amount !== null && bccomp($qty, '0', 6) === 0 && bccomp($amount, '0', 4) === 0) continue;
                    $record($kind, $amendPrefix.$revision->document_ulid.':'.$revision->revision_number.':'.$ulid, (int) $productId, $qty, $amount);
                }
            }
        }

        // Standalone, mismatched, duplicate or legacy movements without a
        // verified posted source make the applicable amount unavailable.
        foreach ($movements as $movement) {
            if (! isset($used[$movement->id])) {
                $this->add($rows, (int) $movement->product_id,
                    str_starts_with($movement->movement_type, 'sale_return') ? 'sale_return' : 'sale', null);
            }
        }
        foreach ($rows as &$row) {
            $row['net_sale_value'] = $row['sale_value'] === null || $row['sale_return_value'] === null
                ? null : bcsub($row['sale_value'], $row['sale_return_value'], 4);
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
        foreach (is_array($items) ? $items : [] as $item) {
            $product = $item['product']['ulid'] ?? null;
            $ulid = $item['ulid'] ?? null;
            $qty = $this->decimal($item['stock_quantity'] ?? null, 6);
            $total = $this->decimal($item['line_total'] ?? null, 4);
            $tax = $this->decimal($item['tax_amount'] ?? null, 4);
            if (! is_string($product) || ! is_string($ulid) || $qty === null || $total === null || $tax === null) $valid = false;
            if (! is_string($product) || $product === '') throw new ApiException('REPORT_SOURCE_INCOMPLETE', 'A posted source line has no reliable product reference.', 422);
            if (is_string($ulid)) { if (isset($seen[$ulid])) $valid = false; $seen[$ulid] = true; }
            $amount = $total !== null && $tax !== null ? bcsub($total, $tax, 4) : null;
            if ($amount !== null && bccomp($amount, '0', 4) < 0) $valid = false;
            $index = count($lines);
            $lines[] = ['product' => $product, 'ulid' => is_string($ulid) ? $ulid : '', 'qty' => $qty ?? '0.000000', 'amount' => $amount];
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
        $net = $valid ? bcsub(bcsub($subtotal, $discount, 4), $invoiceDiscount, 4) : '0.0000';
        if ($valid && (bccomp($net, '0', 4) < 0 || bccomp(bcadd($net, $tax, 4), $grand, 4) !== 0 || bccomp($netLines, bcsub($subtotal, $discount, 4), 4) !== 0)) $valid = false;
        $difference = bcsub($net, $netLines, 4);
        if ($valid && bccomp($difference, '0', 4) !== 0) {
            if ($kind !== 'sale' || bccomp($netLines, bcsub($subtotal, $discount, 4), 4) !== 0 || $positive === []) {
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

    private function decimal(mixed $value, int $scale): ?string
    {
        if (! is_string($value) && ! is_int($value)) return null;
        $value = (string) $value;
        return preg_match('/^\d+(?:\.\d{1,'.$scale.'})?$/D', $value) ? bcadd($value, '0', $scale) : null;
    }

    private function byProduct(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $key = $line['product'];
            $row = $rows[$key] ?? ['qty' => '0.000000', 'amount' => '0.0000'];
            $row['qty'] = bcadd($row['qty'], $line['qty'], 6);
            $row['amount'] = $row['amount'] === null || $line['amount'] === null ? null : bcadd($row['amount'], $line['amount'], 4);
            $rows[$key] = $row;
        }
        return $rows;
    }

    private function add(array &$rows, int $id, string $kind, ?string $amount): void
    {
        $rows[$id] ??= ['sale_value' => '0.0000', 'sale_return_value' => '0.0000'];
        $key = $kind === 'sale' ? 'sale_value' : 'sale_return_value';
        $rows[$id][$key] = $rows[$id][$key] === null || $amount === null ? null : bcadd($rows[$id][$key], $amount, 4);
    }

    private function guardCount(int $count, int $max): void
    {
        if ($count > $max) throw new ApiException('REPORT_TOO_LARGE', 'Select a shorter date range or narrow the product search; no monetary rows were truncated.', 422);
    }
}
