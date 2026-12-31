<?php

namespace App\Actions\Inventory;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;

/**
 * Effective document stock is reconstructed from its own immutable movement
 * allocations, never from a mutable quantity or guessed invoice history.
 * Called while the tenant stock ledger lock is held.
 */
final class LotRevisionPlanner
{
    public function __construct(private readonly ProductLotAllocator $lots) {}

    public function purchase(Warehouse $warehouse, Product $product, string $documentUlid, string $before, string $after, array $lines): ?array
    {
        if (! $this->lots->active((int) $warehouse->tenant_id, $warehouse->id, $product->id)) {
            return null;
        }
        $old = $this->effective($warehouse, $product, $documentUlid, ['purchase_invoice','purchase_invoice_amendment'], $before);
        $desired = [];
        foreach ($lines as $line) {
            $identity = $this->lots->identity($product, $line);
            $quantity = bcadd((string) $line['base_quantity'],
                bcmul((string) $line['free_pcs'], (string) $line['conversion_factor'], 6), 6);
            $this->add($desired, $identity, $quantity);
        }
        return $this->plan($old, $desired, $before, $after);
    }

    public function adjustment(Warehouse $warehouse, Product $product, string $documentUlid, string $before, string $after, ?array $input): ?array
    {
        if (! $this->lots->active((int) $warehouse->tenant_id, $warehouse->id, $product->id)) {
            if ($input !== null) {
                throw new ApiException('LOT_NOT_ACTIVE', 'Lot tracking is not active for this product and warehouse.', 422);
            }
            return null;
        }
        $old = $this->effective($warehouse, $product, $documentUlid, ['inventory_adjustment','inventory_adjustment_amendment'], $before);
        $desired = [];
        if (bccomp($after, '0', 6) !== 0) {
            if ($input === null) {
                if (bccomp($before, $after, 6) !== 0) {
                    throw new ApiException('LOT_SELECTION_REQUIRED', 'Verify the complete revised lot quantities, not only the difference.', 422);
                }
                $desired = $old; // unchanged effective line; header or remarks only
            } else {
                $receipt = bccomp($after, '0', 6) > 0;
                $required = $receipt ? $after : bcsub('0', $after, 6);
                // Deliberately do not apply the ordinary removal availability
                // cap to the effective total; the original withdrawal is
                // already reflected in stock. The signed delta is checked.
                $normalized = $this->lots->normalizeReturnInputs($warehouse, $product, $input, $required, $receipt);
                foreach ($normalized['entries'] as $row) {
                    if ($receipt) {
                        $identity = $this->lots->identity($product, $row);
                    } else {
                        $batch = $this->lots->batches((int) $warehouse->tenant_id,$warehouse->id,$product->id)
                            ->where('ulid',$row['lot_ulid'])->firstOrFail();
                        $identity = ['batch_number'=>$batch->batch_number,'expiry_date'=>$batch->expiry_date?->toDateString(),
                            'lot_ulid'=>$batch->ulid];
                    }
                    $qty = $receipt ? $row['quantity'] : bcsub('0',$row['quantity'],6);
                    $this->add($desired,$identity,$qty);
                }
            }
        }
        return $this->plan($old,$desired,$before,$after);
    }

    /** Effective sold quantity is negative; restoration always uses exact own lots. */
    public function sale(Warehouse $warehouse, Product $product, string $documentUlid, string $beforeSold, string $afterSold, ?array $input, string $saleDate): ?array
    {
        if (! $this->lots->active((int) $warehouse->tenant_id,$warehouse->id,$product->id)) {
            if ($input !== null) {
                throw new ApiException('LOT_NOT_ACTIVE','Lot tracking is not active for this product and warehouse.',422);
            }
            return null;
        }
        $before = bcsub('0',$beforeSold,6);
        $after = bcsub('0',$afterSold,6);
        $old = $this->effective($warehouse,$product,$documentUlid,['sale','sale_amendment'],$before);
        $desired = [];
        if (bccomp($afterSold,'0',6)>0) {
            if ($input === null) {
                if (bccomp($beforeSold,$afterSold,6)!==0) {
                    throw new ApiException('LOT_SELECTION_REQUIRED','Verify complete revised sold lot quantities, including any free stock.',422);
                }
                $desired = $old;
            } else {
                $normalized = $this->lots->normalizeReturnInputs($warehouse,$product,$input,$afterSold,false);
                foreach ($normalized['entries'] as $row) {
                    $batch = $this->lots->batches((int) $warehouse->tenant_id,$warehouse->id,$product->id)
                        ->where('ulid',$row['lot_ulid'])->firstOrFail();
                    $this->add($desired,['batch_number'=>$batch->batch_number,'expiry_date'=>$batch->expiry_date?->toDateString(),
                        'lot_ulid'=>$batch->ulid],bcsub('0',$row['quantity'],6));
                }
            }
        } elseif ($input !== null) {
            throw new ApiException('LOT_QUANTITY_MISMATCH','A removed product must not have revised sold lot inputs.',422);
        }
        $plan = $this->plan($old,$desired,$before,$after);
        $minimum = max(now()->toDateString(),$saleDate);
        foreach ($plan['changes'] as $row) {
            if (bccomp($row['quantity'],'0',6)<0 && $row['expiry_date']!==null && $row['expiry_date']<$minimum) {
                throw new ApiException('LOT_NOT_AVAILABLE','An amended sale cannot newly withdraw expired stock.',422);
            }
        }
        return $plan;
    }

    public function saleSelection(Warehouse $warehouse, Product $product, string $documentUlid, string $sold): ?array
    {
        if (! $this->lots->active((int) $warehouse->tenant_id,$warehouse->id,$product->id)) {
            return null;
        }
        $old = $this->effective($warehouse,$product,$documentUlid,['sale','sale_amendment'],bcsub('0',$sold,6),false);
        return $this->selection($warehouse,$product,['desired'=>array_values($old)],bcsub('0',$sold,6));
    }

    private function effective(Warehouse $warehouse, Product $product, string $documentUlid, array $types, string $expected, bool $lock = true): array
    {
        $balance = StockBalance::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)->when($lock, fn ($query)=>$query->lockForUpdate())->firstOrFail();
        $this->lots->assertProjection($balance);
        $rows = StockMovement::query()->forTenant((int) $warehouse->tenant_id)
            ->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)
            ->where('reference_ulid',$documentUlid)->whereIn('reference_type',$types)->orderBy('id')->get();
        $effective = [];
        $movementTotal = '0.000000';
        foreach ($rows as $movement) {
            $allocation = $movement->lot_allocations;
            if (! is_array($allocation) || ! is_array($allocation['entries'] ?? null)) {
                throw new ApiException('LOT_REVISION_SOURCE_UNVERIFIED', 'This document has no complete immutable lot history. Do not infer old lot allocations.', 422);
            }
            $sum = '0.000000';
            foreach ($allocation['entries'] as $row) {
                $batch = $this->lots->batches((int) $warehouse->tenant_id,$warehouse->id,$product->id)->where('ulid',$row['lot_ulid'] ?? '')->first();
                if (! $batch || $batch->batch_number !== ($row['batch_number'] ?? null)
                    || $batch->expiry_date?->toDateString() !== ($row['expiry_date'] ?? null)) {
                    throw new ApiException('LOT_RECONCILIATION_REQUIRED','Original lot revision evidence does not reconcile.',409);
                }
                $this->add($effective,['batch_number'=>$batch->batch_number,'expiry_date'=>$batch->expiry_date?->toDateString(),'lot_ulid'=>$batch->ulid],$row['quantity']);
                $sum = bcadd($sum,$row['quantity'],6);
            }
            if (bccomp($sum,(string) $movement->quantity,6) !== 0) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Original lot revision movement does not reconcile.',409);
            }
            $movementTotal = bcadd($movementTotal,(string) $movement->quantity,6);
        }
        if (bccomp($movementTotal,$expected,6) !== 0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED','Original document quantity differs from immutable lot history.',409);
        }
        $effective = $this->nonzero($effective);
        foreach ($effective as $row) {
            if (bccomp($row['quantity'],'0',6) !== bccomp($expected,'0',6)) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Effective document lot quantities have conflicting signs.',409);
            }
        }
        return $effective;
    }

    private function add(array &$map,array $identity,string $quantity): void
    {
        $key = json_encode(['batch_number'=>$identity['batch_number'],'expiry_date'=>$identity['expiry_date']], JSON_THROW_ON_ERROR);
        if (! isset($map[$key])) {
            $map[$key] = [...$identity,'quantity'=>'0.000000'];
        }
        $map[$key]['quantity'] = bcadd($map[$key]['quantity'],$quantity,6);
    }

    private function nonzero(array $map): array
    {
        return array_filter($map,fn ($row)=>bccomp($row['quantity'],'0',6)!==0);
    }

    private function plan(array $old,array $desired,string $before,string $after): array
    {
        $desired = $this->nonzero($desired);
        $changes = [];
        $total = '0.000000';
        foreach (array_unique([...array_keys($old),...array_keys($desired)]) as $key) {
            $oldQty = $old[$key]['quantity'] ?? '0.000000';
            $newQty = $desired[$key]['quantity'] ?? '0.000000';
            $delta = bcsub($newQty,$oldQty,6);
            $total = bcadd($total,$delta,6);
            if (bccomp($delta,'0',6)!==0) {
                $identity = $desired[$key] ?? $old[$key];
                $changes[] = ['batch_number'=>$identity['batch_number'],'expiry_date'=>$identity['expiry_date'],
                    'quantity'=>$delta,'previous_effective_quantity'=>$oldQty,'effective_quantity'=>$newQty];
            }
        }
        if (bccomp($total,bcsub($after,$before,6),6)!==0) {
            throw new ApiException('LOT_RECONCILIATION_REQUIRED','Revised lot totals do not match the stock correction.',409);
        }
        return ['changes'=>$changes,'desired'=>array_values($desired)];
    }

    /** Public, non-sensitive effective selection for revision snapshots/UI. */
    public function selection(Warehouse $warehouse, Product $product, array $plan, string $effectiveQty): array
    {
        $receipt = bccomp($effectiveQty,'0',6)>0;
        $entries = [];
        foreach ($plan['desired'] as $row) {
            if ($receipt) {
                $entries[] = ['batch_number'=>$row['batch_number'],'expiry_date'=>$row['expiry_date'],'quantity'=>$row['quantity']];
            } else {
                $batch = $this->lots->batches((int) $warehouse->tenant_id,$warehouse->id,$product->id)
                    ->where('batch_number',$row['batch_number'])->where('expiry_date',$row['expiry_date'])->firstOrFail();
                $entries[] = ['lot_ulid'=>$batch->ulid,'quantity'=>bcsub('0',$row['quantity'],6)];
            }
        }
        return ['verified'=>true,'entries'=>$entries];
    }
}
