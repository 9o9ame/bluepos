<?php

namespace App\Actions\Inventory;

use App\Enums\StockMovementType;
use App\Enums\WarehouseStatus;
use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Security\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ActivateProductLotTrackingAction
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedgerLock $lock,
        private readonly ProductLotAllocator $lots,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Product $product, array $data, string $key): void
    {
        if (! config('inventory.lot_activation_enabled')) {
            throw new ApiException('LOT_ACTIVATION_DISABLED', 'New lot activation is disabled pending full workflow acceptance.', 403);
        }
        if ($key === '' || strlen($key) > 120) {
            throw new ApiException('IDEMPOTENCY_KEY_REQUIRED', 'Provide an Idempotency-Key for activation.', 422);
        }
        $tenant = $this->context->tenantId();
        $warehouse = $this->context->warehouse();
        $key = 'lot-activation:'.hash('sha256', $key);
        DB::transaction(function () use ($product, $data, $key, $tenant, $warehouse) {
            $this->lock->acquire($tenant);
            $product = Product::query()->forTenant($tenant)->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if (! $product->is_active || (! $product->track_batch && ! $product->track_expiry)
                || $warehouse->status !== WarehouseStatus::Active) {
                throw ValidationException::withMessages(['product' => 'Choose an active batch/expiry-tracked product in an active warehouse.']);
            }
            $balance = StockBalance::query()->forTenant($tenant)->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product->id)->lockForUpdate()->first();
            $existing = StockMovement::query()->forTenant($tenant)->where('idempotency_key', $key)->first();
            if ($existing) {
                if ((int) $existing->warehouse_id !== (int) $warehouse->id || (int) $existing->product_id !== (int) $product->id
                    || (int) $balance?->lot_activation_movement_id !== (int) $existing->id) {
                    throw new ApiException('IDEMPOTENCY_CONFLICT', 'The activation key belongs to another position.', 409);
                }
                return;
            }
            if ($balance?->lot_activation_movement_id) {
                throw new ApiException('LOT_ALREADY_ACTIVE', 'Lot tracking is already active for this position.', 409);
            }
            $this->lots->assertNoOrphanLedger($tenant,$warehouse->id,$product->id);
            if ($this->lots->batches($tenant, $warehouse->id, $product->id)->exists()) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Unexpected lot records exist before activation.', 409);
            }
            $aggregate = $balance ? (string) $balance->quantity : '0.000000';
            $ledger = StockMovement::query()->forTenant($tenant)->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product->id);
            $last = (clone $ledger)->orderByDesc('id')->first();
            if (($data['expected_last_movement_ulid'] ?? null) !== $last?->ulid
                || ($balance?->last_movement_id === null ? null : (int) $balance->last_movement_id) !== ($last ? (int) $last->id : null)
                || bccomp($aggregate, (string) $ledger->sum('quantity'), 6) !== 0
                || bccomp($aggregate, '0', 6) < 0) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED', 'Stock changed or does not reconcile. Refresh and resolve before activation.', 409);
            }
            $seen = [];
            $total = '0.000000';
            $entries = [];
            foreach ($data['lots'] ?? [] as $row) {
                $identity = $this->lots->identity($product, $row);
                $identityKey = json_encode($identity, JSON_THROW_ON_ERROR);
                if (isset($seen[$identityKey])) {
                    throw ValidationException::withMessages(['lots' => 'Enter each physical lot once.']);
                }
                $seen[$identityKey] = true;
                $qty = $this->lots->positiveQuantity($row['quantity']);
                $total = bcadd($total, $qty, 6);
                $entries[] = $this->lots->receipt($warehouse, $product, $identity, $qty);
            }
            if (bccomp($total, $aggregate, 6) !== 0) {
                throw ValidationException::withMessages(['lots' => 'Total physically verified lot quantity must exactly equal existing on-hand quantity.']);
            }
            if (bccomp($aggregate, '0', 6) > 0) {
                // This is a reclassification of previously unknown stock,
                // not another receipt, a stock increase, or a new historic lot.
                $entries[] = ['lot_ulid' => null, 'quantity' => bcsub('0', $aggregate, 6), 'unclassified' => true];
            }
            $movement = StockMovement::query()->create([
                'tenant_id' => $tenant, 'branch_id' => $warehouse->branch_id, 'warehouse_id' => $warehouse->id,
                'product_id' => $product->id, 'movement_type' => StockMovementType::LotReclassification,
                'quantity' => '0.000000', 'unit_cost' => '0.0000', 'total_cost' => '0.0000',
                'reference_type' => 'inventory_lot_reconciliation', 'reference_ulid' => (string) Str::ulid(),
                'occurred_at' => now(), 'posted_by' => $this->context->userId(), 'idempotency_key' => $key,
                'notes' => $data['reason'],
                'lot_allocations' => ['version' => 1, 'kind' => 'activation', 'entries' => $entries],
            ]);
            if (! $balance) {
                $balance = StockBalance::query()->create([
                    'tenant_id' => $tenant, 'branch_id' => $warehouse->branch_id, 'warehouse_id' => $warehouse->id,
                    'product_id' => $product->id, 'quantity' => '0.000000', 'average_cost' => null, 'stock_value' => null,
                ]);
            }
            $balance->lot_activation_movement_id = $movement->id;
            $balance->last_movement_id = $movement->id;
            $balance->save(); // deliberately preserve aggregate quantity, stock value and average cost
            $this->lots->assertProjection($balance);
            $this->audit->record('INVENTORY_LOT_TRACKING_ACTIVATED', [
                'resource_type' => 'product', 'resource_ulid' => $product->ulid,
                'warehouse_ulid' => $warehouse->ulid, 'movement_ulid' => $movement->ulid,
                'verified_quantity' => $aggregate,
            ]);
        });
    }
}
