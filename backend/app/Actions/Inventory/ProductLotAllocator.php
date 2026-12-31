<?php

namespace App\Actions\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Known lot quantities are only a projection of immutable movement evidence.
 * All mutations occur under the caller's tenant stock advisory transaction lock.
 */
final class ProductLotAllocator
{
    public function batches(int $tenant, int $warehouse, int $product): Builder
    {
        return ProductBatch::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->where('product_id', $product);
    }

    public function active(int $tenant, int $warehouse, int $product): bool
    {
        return StockBalance::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->where('product_id', $product)->whereNotNull('lot_activation_movement_id')->exists();
    }

    public function assertUnsupported(int $tenant, int $warehouse, array $productUlids): void
    {
        if (StockBalance::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->whereNotNull('lot_activation_movement_id')
            ->whereIn('product_id', Product::query()->forTenant($tenant)->whereIn('ulid', $productUlids)->select('id'))
            ->exists()) {
            throw new ApiException('LOT_OPERATION_UNSUPPORTED',
                'This operation needs lot-specific evidence and is not yet supported for activated inventory.', 422);
        }
    }

    public function assertProjection(StockBalance $balance): void
    {
        $sum = (string) $this->batches((int) $balance->tenant_id, (int) $balance->warehouse_id,
            (int) $balance->product_id)->sum('quantity');
        if (bccomp($sum, (string) $balance->quantity, 6) !== 0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Lot and aggregate quantities differ; review inventory before posting.', 409);
        }
    }

    /** @return array{batch_number: ?string, expiry_date: ?string} */
    public function identity(Product $product, array $data): array
    {
        $rawBatch = $data['batch_number'] ?? null;
        $batch = is_string($rawBatch) && trim($rawBatch) !== '' ? trim($rawBatch) : null;
        $expiry = $data['expiry_date'] ?? null;
        if ($expiry instanceof \DateTimeInterface) {
            $expiry = $expiry->format('Y-m-d');
        }
        if ($batch !== null && mb_strlen($batch) > 100) {
            throw ValidationException::withMessages(['batch_number' => 'Batch number exceeds the supported length.']);
        }
        if ($expiry !== null && (! is_string($expiry) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expiry)
            || ! checkdate((int) substr($expiry, 5, 2), (int) substr($expiry, 8, 2), (int) substr($expiry, 0, 4)))) {
            throw ValidationException::withMessages(['expiry_date' => 'Enter a valid expiry date.']);
        }
        if (($product->track_batch && $batch === null) || ($product->track_expiry && $expiry === null)
            || ($batch === null && $expiry === null)) {
            throw ValidationException::withMessages(['lot' => 'Required batch number and expiry date must be verified.']);
        }

        return ['batch_number' => $batch, 'expiry_date' => $expiry];
    }

    public function receipt(Warehouse $warehouse, Product $product, array $identity, string $quantity): array
    {
        $identity = $this->identity($product, $identity);
        $query = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id);
        $batch = (clone $query)->where('batch_number', $identity['batch_number'])
            ->where('expiry_date', $identity['expiry_date'])->lockForUpdate()->first();
        if (! $batch) {
            // Do not silently assign conflicting expiry dates to a physical batch label.
            if ($identity['batch_number'] !== null && (clone $query)->where('batch_number', $identity['batch_number'])->exists()) {
                throw new ApiException('LOT_IDENTITY_CONFLICT', 'This batch number already has a different recorded expiry date.', 422);
            }
            $batch = ProductBatch::query()->create([
                'tenant_id' => $warehouse->tenant_id, 'branch_id' => $warehouse->branch_id,
                'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
                ...$identity, 'quantity' => '0.000000',
            ]);
        }

        return $this->change($batch, $quantity);
    }

    public function allocate(StockBalance $balance, Warehouse $warehouse, Product $product, StockMovementType $type, string $quantity, array $data): ?array
    {
        if (! $balance->lot_activation_movement_id) {
            if (! empty($data['lot_selection'])) {
                throw new ApiException('LOT_NOT_ACTIVE', 'Lot tracking is not active for this product and warehouse.', 422);
            }
            return null;
        }
        $this->assertProjection($balance);
        if ($type === StockMovementType::Purchase) {
            $entries = [$this->receipt($warehouse, $product, $data['lot_identity'] ?? [], $quantity)];
        } elseif ($type === StockMovementType::Sale) {
            if (($data['lot_review_required'] ?? false) && ! ($data['lot_review_confirmed'] ?? false)) {
                throw new ApiException('LOT_SELECTION_REQUIRED', 'Review and apply the lot choice for this activated line. Refresh the product catalog if the lot review is unavailable.', 422);
            }
            $entries = $this->sale($warehouse, $product, bcsub('0', $quantity, 6), $data);
        } elseif (in_array($type, [StockMovementType::SaleReturn, StockMovementType::PurchaseReturn], true)) {
            $entries = $this->linkedReturn($warehouse, $product, $type, $quantity, $data);
        } else {
            throw new ApiException('LOT_OPERATION_UNSUPPORTED', 'This posting operation requires lot-specific evidence and cannot yet post activated stock.', 422);
        }
        $sum = '0.000000';
        foreach ($entries as $entry) {
            $sum = bcadd($sum, $entry['quantity'], 6);
        }
        if (bccomp($sum, $quantity, 6) !== 0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Lot allocation does not match the stock movement.', 409);
        }

        return ['version' => 1, 'kind' => 'posting', 'entries' => $entries];
    }

    /** FEFO recommendation: expired lots excluded even on backdated sales. */
    public function eligible(Warehouse $warehouse, Product $product, string $date, bool $lock = false): Builder
    {
        return $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
            ->where('quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $date))
            ->orderByRaw('expiry_date ASC NULLS LAST')->orderBy('ulid')
            ->when($lock, fn ($q) => $q->lockForUpdate());
    }

    private function sale(Warehouse $warehouse, Product $product, string $required, array $data): array
    {
        $documentDate = CarbonImmutable::parse($data['occurred_at'] ?? now())->toDateString();
        $date = max(now()->toDateString(), $documentDate);
        $query = $this->eligible($warehouse, $product, $date, true);
        $selection = $data['lot_selection'] ?? [];
        $entries = [];
        $left = $required;
        if ($selection !== []) {
            // Selection input is only accepted through the authorized sale action.
            if (! ($data['lot_manual_authorized'] ?? false)) {
                throw new ApiException('FORBIDDEN', 'Manual lot selection is not permitted.', 403);
            }
            $byUlid = (clone $query)->whereIn('ulid', array_column($selection, 'lot_ulid'))->get()->keyBy('ulid');
            $seen = [];
            foreach ($selection as $row) {
                $ulid = $row['lot_ulid'];
                $qty = $this->positiveQuantity($row['quantity'] ?? null);
                if (isset($seen[$ulid]) || ! $byUlid->has($ulid)) {
                    throw new ApiException('LOT_NOT_AVAILABLE', 'A selected lot is invalid or unavailable in this warehouse.', 422);
                }
                $seen[$ulid] = true;
                $left = bcsub($left, $qty, 6);
                if (bccomp($left, '0', 6) < 0) {
                    throw new ApiException('LOT_QUANTITY_MISMATCH', 'Selected quantities exceed the sale quantity.', 422);
                }
                $entries[] = $this->change($byUlid->get($ulid), bcsub('0', $qty, 6));
            }
        } else {
            foreach ($query->get() as $batch) {
                if (bccomp($left, '0', 6) === 0) {
                    break;
                }
                $take = bccomp($left, (string) $batch->quantity, 6) < 0 ? $left : (string) $batch->quantity;
                $entries[] = $this->change($batch, bcsub('0', $take, 6));
                $left = bcsub($left, $take, 6);
            }
        }
        if (bccomp($left, '0', 6) !== 0) {
            throw new ApiException('LOT_INSUFFICIENT_STOCK', 'Insufficient eligible lot stock or selected quantity mismatch.', 422);
        }

        return $entries;
    }

    private function linkedReturn(Warehouse $warehouse, Product $product, StockMovementType $type, string $quantity, array $data): array
    {
        $source = $data['lot_source'] ?? null;
        $sourceType = $type === StockMovementType::SaleReturn ? 'sale' : 'purchase_invoice';
        if (! $source || ! isset($source['document_ulid'], $source['line_ulid'])) {
            throw new ApiException('LOT_SOURCE_REQUIRED', 'A verified original lot allocation is required for this return.', 422);
        }
        $matching = StockMovement::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
            ->where('reference_type', $sourceType)->where('reference_ulid', $source['document_ulid'])
            ->where('reference_line_ulid', $source['line_ulid'])->get();
        $original = $matching->count() === 1 ? $matching->first() : null;
        $sourceEntries = $original?->lot_allocations['entries'] ?? [];
        if (! $sourceEntries) {
            throw new ApiException('LOT_SOURCE_REQUIRED', 'Original transaction has no verified lot allocation.', 422);
        }
        // Calculate remaining returnable quantities from immutable return movements,
        // avoiding any mutable "returned" counter or source overwrite.
        $already = [];
        $returns = StockMovement::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
            ->where('movement_type', $type->value)
            ->whereRaw('lot_allocations @> ?::jsonb', [json_encode(['entries' => [['source_movement_ulid' => $original->ulid]]], JSON_THROW_ON_ERROR)])
            ->get(['lot_allocations']);
        foreach ($returns as $return) {
            foreach ($return->lot_allocations['entries'] as $row) {
                if (($row['source_movement_ulid'] ?? null) === $original->ulid) {
                    $amount = $type === StockMovementType::SaleReturn ? $row['quantity'] : bcsub('0', $row['quantity'], 6);
                    $already[$row['lot_ulid']] = bcadd($already[$row['lot_ulid']] ?? '0', $amount, 6);
                }
            }
        }
        $remaining = [];
        $total = '0.000000';
        foreach ($sourceEntries as $row) {
            $amount = $type === StockMovementType::SaleReturn ? bcsub('0', $row['quantity'], 6) : $row['quantity'];
            $amount = bcsub($amount, $already[$row['lot_ulid']] ?? '0', 6);
            if (bccomp($amount, '0', 6) > 0) {
                $remaining[$row['lot_ulid']] = $amount;
                $total = bcadd($total, $amount, 6);
            }
        }
        $required = $type === StockMovementType::SaleReturn ? $quantity : bcsub('0', $quantity, 6);
        if (bccomp($required, $total, 6) > 0) {
            throw new ApiException('LOT_RETURN_EXCEEDS_SOURCE', 'Return quantity exceeds the original lot allocation.', 422);
        }
        if (count($remaining) > 1 && bccomp($required, $total, 6) !== 0) {
            throw new ApiException('LOT_RETURN_SELECTION_REQUIRED', 'A partial return across multiple original lots requires physical lot selection; it cannot yet be posted.', 422);
        }
        $entries = [];
        foreach ($remaining as $ulid => $available) {
            if (bccomp($required, '0', 6) === 0) {
                break;
            }
            $take = bccomp($required, $available, 6) < 0 ? $required : $available;
            $batch = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                ->where('ulid', $ulid)->lockForUpdate()->firstOrFail();
            if ($type === StockMovementType::PurchaseReturn) {
                $identity = $this->identity($product, $data['lot_identity'] ?? []);
                if ($identity['batch_number'] !== $batch->batch_number || $identity['expiry_date'] !== $batch->expiry_date?->toDateString()) {
                    throw new ApiException('LOT_IDENTITY_CONFLICT', 'Return batch and expiry must match the original purchased lot.', 422);
                }
            }
            $entries[] = [...$this->change($batch, $type === StockMovementType::SaleReturn ? $take : bcsub('0', $take, 6)),
                'source_movement_ulid' => $original->ulid];
            $required = bcsub($required, $take, 6);
        }

        return $entries;
    }

    public function positiveQuantity(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,6})?$/D', $value)
            || bccomp($value, '0', 6) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Enter a positive base-unit quantity with up to six decimal places.']);
        }
        return bcadd($value, '0', 6);
    }

    private function change(ProductBatch $batch, string $quantity): array
    {
        $after = bcadd((string) $batch->quantity, $quantity, 6);
        if (bccomp($after, '0', 6) < 0) {
            throw new ApiException('LOT_INSUFFICIENT_STOCK', 'Selected lot has insufficient remaining stock.', 422);
        }
        $batch->quantity = $after;
        $batch->save();
        return ['lot_ulid' => $batch->ulid, 'batch_number' => $batch->batch_number,
            'expiry_date' => $batch->expiry_date?->toDateString(), 'quantity' => bcadd($quantity, '0', 6)];
    }
}
