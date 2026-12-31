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
        $active = StockBalance::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->where('product_id', $product)->whereNotNull('lot_activation_movement_id')->exists();
        if (! $active) $this->assertNoOrphanLedger($tenant,$warehouse,$product);
        return $active;
    }

    public function assertNoOrphanLedger(int $tenant,int $warehouse,int $product): void
    {
        if (StockMovement::query()->forTenant($tenant)->where('warehouse_id',$warehouse)
            ->where('product_id',$product)->whereNotNull('lot_allocations')->exists() || $this->batches($tenant,$warehouse,$product)->exists()) {
            throw new ApiException('LOT_AGGREGATE_RECONCILIATION_REQUIRED','Lot evidence or projection exists but its activation marker is missing.',409);
        }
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
            $this->assertNoOrphanLedger((int)$warehouse->tenant_id,$warehouse->id,$product->id);
            if (! empty($data['lot_selection']) || ! empty($data['lot_inputs'])) {
                throw new ApiException('LOT_NOT_ACTIVE', 'Lot tracking is not active for this product and warehouse.', 422);
            }
            return null;
        }
        $this->assertProjection($balance);
        if (isset($data['lot_return_revision']) &&
            (($data['reference_type'] ?? null) === 'sale_return_amendment' && in_array($type,[StockMovementType::SaleReturnAmendment,StockMovementType::LotReclassification],true)
                || ($data['reference_type'] ?? null) === 'purchase_return_amendment' && in_array($type,[StockMovementType::PurchaseReturnAmendment,StockMovementType::LotReclassification],true))) {
            return $this->applyReturnRevisionDelta($balance,$warehouse,$product,$data['lot_return_revision']['changes'],$quantity,$data['lot_return_revision']['number']);
        }
        if ((($data['reference_type'] ?? null) === 'inventory_adjustment_amendment'
            && in_array($type,[StockMovementType::AdjustmentIn,StockMovementType::AdjustmentOut,StockMovementType::LotReclassification],true)
            || ($data['reference_type'] ?? null) === 'sale_amendment'
            && in_array($type,[StockMovementType::SaleAmendment,StockMovementType::LotReclassification],true))
            && isset($data['lot_revision'])) {
            return $this->applyRevisionDelta($balance,$warehouse,$product,$data['lot_revision']['changes'],$quantity,$data['lot_revision']['number']);
        }
        if ($type === StockMovementType::Purchase) {
            $entries = [$this->receipt($warehouse, $product, $data['lot_identity'] ?? [], $quantity)];
        } elseif ($type === StockMovementType::Sale) {
            if (($data['lot_review_required'] ?? false) && ! ($data['lot_review_confirmed'] ?? false)) {
                throw new ApiException('LOT_SELECTION_REQUIRED', 'Review and apply the lot choice for this activated line. Refresh the product catalog if the lot review is unavailable.', 422);
            }
            $entries = $this->sale($warehouse, $product, bcsub('0', $quantity, 6), $data);
        } elseif (in_array($type, [StockMovementType::SaleReturn, StockMovementType::PurchaseReturn], true)) {
            $entries = ($data['lot_general'] ?? false)
                ? $this->generalReturn($warehouse, $product, $type, $quantity, $data)
                : $this->linkedReturn($warehouse, $product, $type, $quantity, $data);
        } elseif (($data['reference_type'] ?? null) === 'inventory_stock_take'
            && in_array($type, [StockMovementType::AdjustmentIn, StockMovementType::AdjustmentOut, StockMovementType::LotReclassification], true)) {
            $counted = bcadd((string) $balance->quantity, $quantity, 6);
            $input = $this->normalizeInventoryInputs($warehouse, $product, $data['lot_inputs'] ?? null, $counted, 'count');
            if ($input === null) {
                throw new ApiException('LOT_COUNT_REQUIRED', 'Verify a complete physical count of all lots before posting.', 422);
            }
            $entries = $this->applyCount($warehouse, $product, $input);
        } elseif (in_array($type, [StockMovementType::OpeningBalance, StockMovementType::AdjustmentIn, StockMovementType::AdjustmentOut], true)
            && in_array($data['reference_type'] ?? null, ['inventory_opening_balance', 'inventory_adjustment'], true)) {
            $receipt = $type !== StockMovementType::AdjustmentOut;
            $required = $receipt ? $quantity : bcsub('0', $quantity, 6);
            $input = $this->normalizeInventoryInputs($warehouse, $product, $data['lot_inputs'] ?? null, $required, $receipt ? 'receipt' : 'existing');
            if ($input === null) {
                throw new ApiException('LOT_SELECTION_REQUIRED', 'Verify the actual lot quantities before posting this inventory document.', 422);
            }
            $entries = [];
            foreach ($input['entries'] as $row) {
                $entry = $receipt ? $this->receipt($warehouse, $product, $row, $row['quantity'])
                    : $this->change($this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                        ->where('ulid', $row['lot_ulid'])->lockForUpdate()->firstOrFail(), bcsub('0', $row['quantity'], 6));
                $entries[] = [...$entry, 'physical_verified' => true];
            }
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

    /**
     * Apply a server-computed revision delta under the existing tenant lock.
     * Per-lot negatives must remain physically available; positives restore
     * the exact old identity or create an explicitly verified new identity.
     */
    public function applyRevisionDelta(StockBalance $balance, Warehouse $warehouse, Product $product, array $changes, string $expected, int $revision): array
    {
        $this->assertProjection($balance);
        $sum = '0.000000';
        $entries = [];
        foreach ($changes as $row) {
            $quantity = $row['quantity'];
            if (bccomp($quantity,'0',6) < 0) {
                $batch = $this->batches((int) $warehouse->tenant_id,$warehouse->id,$product->id)
                    ->where('batch_number',$row['batch_number'])->where('expiry_date',$row['expiry_date'])->lockForUpdate()->first();
                if (! $batch) {
                    throw new ApiException('LOT_RECONCILIATION_REQUIRED','The corrected original lot is missing.',409);
                }
                $entry = $this->change($batch,$quantity);
            } else {
                $entry = $this->receipt($warehouse,$product,$row,$quantity);
            }
            $entries[] = [...$entry,'previous_effective_quantity'=>$row['previous_effective_quantity'],
                'effective_quantity'=>$row['effective_quantity'],'revision_number'=>$revision,'physical_verified'=>true];
            $sum = bcadd($sum,$quantity,6);
        }
        if (bccomp($sum,$expected,6)!==0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED','Revision allocation does not match the movement.',409);
        }
        return ['version'=>1,'kind'=>'revision','entries'=>$entries];
    }

    /**
     * Source attribution is separate from actual physical quantity. Net the
     * signed corrections per lot before changing stock, so a source-only
     * reclassification never transiently removes already-consumed stock.
     */
    private function applyReturnRevisionDelta(StockBalance $balance, Warehouse $warehouse, Product $product, array $changes, string $expected, int $revision): array
    {
        $this->assertProjection($balance);
        $grouped = [];
        foreach ($changes as $row) {
            $key = json_encode(['batch_number'=>$row['batch_number'],'expiry_date'=>$row['expiry_date']],JSON_THROW_ON_ERROR);
            $grouped[$key]['identity'] = ['batch_number'=>$row['batch_number'],'expiry_date'=>$row['expiry_date']];
            $grouped[$key]['quantity'] = bcadd($grouped[$key]['quantity'] ?? '0',$row['quantity'],6);
            $grouped[$key]['rows'][] = $row;
        }
        $entries = [];
        $total = '0.000000';
        foreach ($grouped as $group) {
            $identity = $group['identity'];
            $qty = $group['quantity'];
            $batch = $this->batches((int)$warehouse->tenant_id,$warehouse->id,$product->id)
                ->where('batch_number',$identity['batch_number'])->where('expiry_date',$identity['expiry_date'])->lockForUpdate()->first();
            if (bccomp($qty,'0',6)>0) {
                $physical = $this->receipt($warehouse,$product,$identity,$qty);
            } elseif ($batch) {
                $physical = $this->change($batch,$qty);
            } else {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','The corrected return lot is missing.',409);
            }
            foreach ($group['rows'] as $row) {
                $entry = [...$identity,'lot_ulid'=>$physical['lot_ulid'],'quantity'=>$row['quantity'],
                    'previous_effective_quantity'=>$row['previous_effective_quantity'],'effective_quantity'=>$row['effective_quantity'],
                    'revision_number'=>$revision,'physical_verified'=>true];
                if ($row['source_movement_ulid'] !== null) {
                    $entry['source_movement_ulid'] = $row['source_movement_ulid'];
                } else {
                    $entry['general_return'] = true;
                }
                $entries[] = $entry;
                $total = bcadd($total,$row['quantity'],6);
            }
        }
        if (bccomp($total,$expected,6)!==0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED','Revised return allocation does not match stock correction.',409);
        }
        return ['version'=>1,'kind'=>'return_revision','entries'=>$entries];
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

    /**
     * Canonical physically verified draft inputs. No lot quantity is reserved
     * in a draft. Repeat scope, evidence and availability checks on posting.
     */
    public function normalizeReturnInputs(Warehouse $warehouse, Product $product, ?array $input, string $required, bool $receipt): ?array
    {
        if ($input === null) {
            return null;
        }
        if (! $this->active((int) $warehouse->tenant_id, $warehouse->id, $product->id)) {
            throw new ApiException('LOT_NOT_ACTIVE', 'Lot tracking is not active for this product and warehouse.', 422);
        }
        if (! in_array($input['verified'] ?? false, [true, 1, '1', 'yes', 'on', 'true'], true)
            || ! is_array($input['entries'] ?? null) || count($input['entries']) < 1 || count($input['entries']) > 100
            || (($input['warehouse_ulid'] ?? $warehouse->ulid) !== $warehouse->ulid)
            || (($input['product_ulid'] ?? $product->ulid) !== $product->ulid)) {
            throw ValidationException::withMessages(['lot_inputs' => 'Verify actual physical lot quantities for this product and warehouse.']);
        }
        $total = '0.000000';
        $entries = [];
        $seen = [];
        foreach ($input['entries'] as $row) {
            $qty = $this->positiveQuantity($row['quantity'] ?? null);
            if ($receipt) {
                if (! empty($row['lot_ulid'])) {
                    throw ValidationException::withMessages(['lot_inputs' => 'Enter the verified physical batch and expiry, not a source lot identifier.']);
                }
                $identity = $this->identity($product, $row);
                $key = json_encode($identity, JSON_THROW_ON_ERROR);
                $entry = [...$identity, 'quantity' => $qty];
            } else {
                $ulid = $row['lot_ulid'] ?? null;
                if (! is_string($ulid) || strlen($ulid) !== 26
                    || ! empty($row['batch_number']) || ! empty($row['expiry_date'])
                    || ! $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)->where('ulid', $ulid)->exists()) {
                    throw new ApiException('LOT_NOT_AVAILABLE', 'Selected lot is invalid for this product and warehouse.', 422);
                }
                $key = $ulid;
                $entry = ['lot_ulid' => $ulid, 'quantity' => $qty];
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['lot_inputs' => 'Select each verified lot only once.']);
            }
            $seen[$key] = true;
            $entries[] = $entry;
            $total = bcadd($total, $qty, 6);
        }
        if (bccomp($total, $required, 6) !== 0) {
            throw new ApiException('LOT_QUANTITY_MISMATCH', 'Verified lot quantities must exactly equal the return base quantity.', 422);
        }

        return ['verified' => true, 'warehouse_ulid' => $warehouse->ulid, 'product_ulid' => $product->ulid, 'entries' => $entries];
    }

    /**
     * Inventory draft evidence uses the same verified receipt/removal format
     * as returns, with a complete counted snapshot for stock takes.
     */
    public function normalizeInventoryInputs(Warehouse $warehouse, Product $product, ?array $input, string $required, string $mode): ?array
    {
        if ($input === null) {
            return null;
        }
        if ($mode !== 'count') {
            $normalized = $this->normalizeReturnInputs($warehouse, $product, $input, $required, $mode === 'receipt');
            if ($mode === 'existing') {
                foreach ($normalized['entries'] as $row) {
                    $available = (string) $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                        ->where('ulid', $row['lot_ulid'])->value('quantity');
                    if (bccomp($available, $row['quantity'], 6) < 0) {
                        throw new ApiException('LOT_INSUFFICIENT_STOCK', 'Selected lot has insufficient remaining stock.', 422);
                    }
                }
            }
            return $normalized;
        }

        $balance = StockBalance::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->first();
        if (! $balance?->lot_activation_movement_id) {
            throw new ApiException('LOT_NOT_ACTIVE', 'Lot tracking is not active for this product and warehouse.', 422);
        }
        if (! in_array($input['verified'] ?? false, [true, 1, '1', 'yes', 'on', 'true'], true)
            || ! is_array($input['entries'] ?? null) || count($input['entries']) > 500
            || (($input['warehouse_ulid'] ?? $warehouse->ulid) !== $warehouse->ulid)
            || (($input['product_ulid'] ?? $product->ulid) !== $product->ulid)) {
            throw ValidationException::withMessages(['lot_inputs' => 'Verify a complete physical count in this warehouse.']);
        }

        $this->assertProjection($balance);
        $last = StockMovement::query()->forTenant((int) $warehouse->tenant_id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->orderByDesc('id')->first();
        if (! $last || $last->ulid !== ($input['expected_last_movement_ulid'] ?? null)
            || (int) $balance->last_movement_id !== (int) $last->id) {
            throw new ApiException('LOT_COUNT_STALE', 'Stock moved after this lot count. Refresh and physically recount before posting.', 409);
        }
        $existing = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)->get()->keyBy('ulid');
        $seen = [];
        $newIdentities = [];
        $entries = [];
        $sum = '0.000000';
        foreach ($input['entries'] as $row) {
            $raw = $row['quantity'] ?? null;
            if (! is_string($raw) || ! preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,6})?$/D', $raw)) {
                throw ValidationException::withMessages(['lot_inputs' => 'Enter a non-negative counted quantity for every lot, including explicit zero.']);
            }
            $qty = bcadd($raw, '0', 6);
            $ulid = $row['lot_ulid'] ?? null;
            if ($ulid !== null) {
                if (! is_string($ulid) || ! $existing->has($ulid) || isset($seen[$ulid])
                    || ! empty($row['batch_number']) || ! empty($row['expiry_date'])) {
                    throw new ApiException('LOT_NOT_AVAILABLE', 'Each counted existing lot must belong to this warehouse and be entered exactly once.', 422);
                }
                $seen[$ulid] = true;
                $entries[] = ['lot_ulid' => $ulid, 'quantity' => $qty];
            } else {
                if (bccomp($qty, '0', 6) <= 0) {
                    throw ValidationException::withMessages(['lot_inputs' => 'A newly discovered physical lot must have a positive count.']);
                }
                $identity = $this->identity($product, $row);
                $key = json_encode($identity, JSON_THROW_ON_ERROR);
                foreach ($existing as $batch) {
                    if (($identity['batch_number'] !== null && $identity['batch_number'] === $batch->batch_number)
                        || ($identity['batch_number'] === $batch->batch_number && $identity['expiry_date'] === $batch->expiry_date?->toDateString())) {
                        throw new ApiException('LOT_IDENTITY_CONFLICT', 'Use the existing lot row rather than adding it again.', 422);
                    }
                }
                if (isset($newIdentities[$key])) {
                    throw ValidationException::withMessages(['lot_inputs' => 'Enter every new lot only once.']);
                }
                $newIdentities[$key] = true;
                $entries[] = [...$identity, 'quantity' => $qty];
            }
            $sum = bcadd($sum, $qty, 6);
        }
        if ($existing->count() !== count($seen) || bccomp($sum, $required, 6) !== 0) {
            throw new ApiException('LOT_QUANTITY_MISMATCH', 'Count every existing lot explicitly, including zero, and ensure total equals the counted base quantity.', 422);
        }
        return ['verified' => true, 'warehouse_ulid' => $warehouse->ulid, 'product_ulid' => $product->ulid,
            'expected_last_movement_ulid' => $last->ulid, 'entries' => $entries];
    }

    private function applyCount(Warehouse $warehouse, Product $product, array $input): array
    {
        $entries = [];
        foreach ($input['entries'] as $row) {
            $counted = $row['quantity'];
            $before = '0.000000';
            if (isset($row['lot_ulid'])) {
                $batch = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                    ->where('ulid', $row['lot_ulid'])->lockForUpdate()->firstOrFail();
                $before = (string) $batch->quantity;
                $entry = $this->change($batch, bcsub($counted, $before, 6));
            } else {
                $entry = $this->receipt($warehouse, $product, $row, $counted);
            }
            $entries[] = [...$entry, 'physical_verified' => true, 'previous_quantity' => $before, 'counted_quantity' => $counted];
        }
        return $entries;
    }

    /** Draft evidence is scoped; amount or product changes clear old choices. */
    public function inventoryDraftInputs(Warehouse $warehouse, Product $product, array $data, mixed $line, string $field, string $quantity, string $mode): ?array
    {
        $previous = $line && (int) $line->product_id === (int) $product->id
            && bccomp((string) $line->{$field}, $quantity, 6) === 0 ? $line->lot_inputs : null;
        // Preserve the saved verification on non-quantity edits, never rebase a
        // stale physical count implicitly. Posting checks the snapshot again.
        if (! array_key_exists('lot_inputs', $data)) {
            return $previous;
        }
        $required = $mode === 'existing' ? bcsub('0', $quantity, 6) : $quantity;
        return $this->normalizeInventoryInputs($warehouse, $product, $data['lot_inputs'], $required, $mode);
    }

    /** Original allocation less all immutable posted returns against that exact source. */
    public function sourceState(Warehouse $warehouse, Product $product, StockMovementType $type, array $source, ?string $excludeReturnUlid = null): ?array
    {
        $sourceType = $type === StockMovementType::SaleReturn ? 'sale' : 'purchase_invoice';
        if (! isset($source['document_ulid'], $source['line_ulid'])) {
            return null;
        }
        $matching = StockMovement::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
            ->where('movement_type', $type === StockMovementType::SaleReturn ? StockMovementType::Sale->value : StockMovementType::Purchase->value)
            ->where('reference_type', $sourceType)->where('reference_ulid', $source['document_ulid'])
            ->where('reference_line_ulid', $source['line_ulid'])->get();
        $original = $matching->count() === 1 ? $matching->first() : null;
        $sourceEntries = $original?->lot_allocations['entries'] ?? [];
        if (! $sourceEntries) {
            return null;
        }
        $already = [];
        $returns = StockMovement::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
            ->whereIn('reference_type', $type === StockMovementType::SaleReturn
                ? ['sale_return','sale_return_amendment'] : ['purchase_return','purchase_return_amendment'])
            ->whereIn('movement_type', [$type->value, $type === StockMovementType::SaleReturn
                ? StockMovementType::SaleReturnAmendment->value : StockMovementType::PurchaseReturnAmendment->value,
                StockMovementType::LotReclassification->value])
            ->when($excludeReturnUlid !== null, fn ($query)=>$query->where('reference_ulid','!=',$excludeReturnUlid))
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
        $sourceTotal = '0.000000';
        $seen = [];
        foreach ($sourceEntries as $row) {
            $amount = $type === StockMovementType::SaleReturn ? bcsub('0', $row['quantity'], 6) : $row['quantity'];
            $sourceTotal = bcadd($sourceTotal, $row['quantity'], 6);
            $ulid = $row['lot_ulid'];
            $returned = $already[$ulid] ?? '0';
            if (isset($seen[$ulid]) || bccomp($amount, '0', 6) <= 0 || bccomp($returned, '0', 6) < 0
                || bccomp($returned, $amount, 6) > 0) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Original lot return evidence does not reconcile.', 409);
            }
            $seen[$ulid] = true;
            $available = bcsub($amount, $returned, 6);
            if (bccomp($available, '0', 6) > 0) {
                $remaining[$ulid] = ['lot_ulid' => $ulid, 'batch_number' => $row['batch_number'],
                    'expiry_date' => $row['expiry_date'], 'quantity' => $available];
                $total = bcadd($total, $available, 6);
            }
        }
        if (bccomp($sourceTotal, (string) $original->quantity, 6) !== 0 || array_diff_key($already, $seen)) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Original lot allocation does not reconcile.', 409);
        }

        return ['original' => $original, 'remaining' => $remaining, 'total' => $total];
    }

    /** Read-only options, no reservation; a return can restore even expired lots. */
    public function returnableLots(Warehouse $warehouse, Product $product, StockMovementType $type, array $source, ?string $excludeReturnUlid = null): array
    {
        if (! $this->active((int) $warehouse->tenant_id, $warehouse->id, $product->id)) {
            return ['lot_tracking_active' => false, 'returnable_lots' => []];
        }
        $state = $this->sourceState($warehouse, $product, $type, $source, $excludeReturnUlid);
        return ['lot_tracking_active' => true, 'returnable_lots' => array_values($state['remaining'] ?? []),
            'lot_source_verified' => $state !== null];
    }

    private function linkedReturn(Warehouse $warehouse, Product $product, StockMovementType $type, string $quantity, array $data): array
    {
        $state = $this->sourceState($warehouse, $product, $type, $data['lot_source'] ?? []);
        if ($state === null) {
            throw new ApiException('LOT_SOURCE_REQUIRED', 'Original transaction has no verified lot allocation.', 422);
        }
        $remaining = $state['remaining'];
        $total = $state['total'];
        $required = $type === StockMovementType::SaleReturn ? $quantity : bcsub('0', $quantity, 6);
        if (bccomp($required, $total, 6) > 0) {
            throw new ApiException('LOT_RETURN_EXCEEDS_SOURCE', 'Return quantity exceeds the original lot allocation.', 422);
        }
        $inputs = $this->normalizeReturnInputs($warehouse, $product, $data['lot_inputs'] ?? null, $required, false);
        if ($inputs !== null) {
            $selected = $inputs['entries'];
        } else {
            if (count($remaining) > 1 && bccomp($required, $total, 6) !== 0) {
                throw new ApiException('LOT_RETURN_SELECTION_REQUIRED', 'Select the physically returned quantities from the original lots.', 422);
            }
            $left = $required;
            $selected = [];
            foreach ($remaining as $row) {
                if (bccomp($left, '0', 6) === 0) {
                    break;
                }
                $take = bccomp($left, $row['quantity'], 6) < 0 ? $left : $row['quantity'];
                $selected[] = ['lot_ulid' => $row['lot_ulid'], 'quantity' => $take];
                $left = bcsub($left, $take, 6);
            }
        }
        $entries = [];
        foreach ($selected as $row) {
            $ulid = $row['lot_ulid'];
            $take = $row['quantity'];
            if (! isset($remaining[$ulid]) || bccomp($take, $remaining[$ulid]['quantity'], 6) > 0) {
                throw new ApiException('LOT_RETURN_EXCEEDS_SOURCE', 'Selected lot was not part of the original transaction or its returnable quantity is exhausted.', 422);
            }
            $batch = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                ->where('ulid', $ulid)->lockForUpdate()->firstOrFail();
            if ($type === StockMovementType::PurchaseReturn) {
                $identity = $this->identity($product, $data['lot_identity'] ?? []);
                if ($identity['batch_number'] !== $batch->batch_number || $identity['expiry_date'] !== $batch->expiry_date?->toDateString()) {
                    throw new ApiException('LOT_IDENTITY_CONFLICT', 'Return batch and expiry must match the original purchased lot.', 422);
                }
            }
            $entries[] = [...$this->change($batch, $type === StockMovementType::SaleReturn ? $take : bcsub('0', $take, 6)),
                'source_movement_ulid' => $state['original']->ulid];
        }

        return $entries;
    }

    private function generalReturn(Warehouse $warehouse, Product $product, StockMovementType $type, string $quantity, array $data): array
    {
        $receipt = $type === StockMovementType::SaleReturn;
        $required = $receipt ? $quantity : bcsub('0', $quantity, 6);
        $input = $this->normalizeReturnInputs($warehouse, $product, $data['lot_inputs'] ?? null, $required, $receipt);
        if ($input === null) {
            throw new ApiException('LOT_RETURN_SELECTION_REQUIRED', 'Physically verify and select the actual return lots before posting.', 422);
        }
        $entries = [];
        foreach ($input['entries'] as $row) {
            if ($receipt) {
                // General customer return is a verified new receipt, NOT a
                // fabricated original invoice allocation.
                $entry = $this->receipt($warehouse, $product, $row, $row['quantity']);
            } else {
                // A general supplier return may include expired stock but
                // must remove the actual selected existing lot, never FEFO.
                $batch = $this->batches((int) $warehouse->tenant_id, $warehouse->id, $product->id)
                    ->where('ulid', $row['lot_ulid'])->lockForUpdate()->firstOrFail();
                $entry = $this->change($batch, bcsub('0', $row['quantity'], 6));
            }
            $entries[] = [...$entry, 'general_return' => true, 'physical_verified' => true];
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
