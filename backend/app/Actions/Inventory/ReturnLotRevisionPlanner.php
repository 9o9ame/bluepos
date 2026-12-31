<?php

namespace App\Actions\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;

/** Return revisions conserve both actual physical quantity and each source line's immutable lot budget. */
final class ReturnLotRevisionPlanner
{
    public function __construct(private readonly ProductLotAllocator $lots) {}

    public function execute(Warehouse $warehouse, Product $product, string $returnUlid, bool $sale,
        ?string $beforeSource, ?string $afterSource, array $beforeLines, array $afterLines): ?array
    {
        if (! $this->lots->active((int)$warehouse->tenant_id,$warehouse->id,$product->id)) {
            foreach ($afterLines as $line) {
                if (($line['lot_inputs'] ?? null) !== null) {
                    throw new ApiException('LOT_NOT_ACTIVE','Lot tracking is not active for this product and warehouse.',422);
                }
            }
            return null;
        }
        // General/linked conversion or another invoice is a distinct
        // business operation: do not silently reattribute an activated return.
        if ($beforeSource !== $afterSource && $beforeLines !== []) {
            throw new ApiException('LOT_RETURN_SOURCE_CHANGE_UNSUPPORTED','Keep the verified original return source and mode. A different invoice or general return needs a separate verified document.',422);
        }
        $type = $sale ? StockMovementType::SaleReturn : StockMovementType::PurchaseReturn;
        $field = $sale ? 'stock_quantity' : 'base_quantity';
        $sourceField = $sale ? 'original_sale_item_ulid' : 'original_purchase_line_ulid';
        $sourceModel = $sale ? 'sale_item' : 'purchase_line';
        $sign = $sale ? '1' : '-1';
        $balance = StockBalance::query()->forTenant((int)$warehouse->tenant_id)
            ->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)->lockForUpdate()->firstOrFail();
        $this->lots->assertProjection($balance);
        $expectedOld = [];
        $states = [];
        foreach ($beforeLines as $line) {
            $state = $this->state($warehouse,$product,$type,$beforeSource,$line[$sourceField] ?? null,$returnUlid);
            $key = $state ? $state['original']->ulid : '';
            $states[$key] = $state;
            $expectedOld[$key] = bcadd($expectedOld[$key] ?? '0',bcmul((string)$line[$field],$sign,6),6);
        }
        $old = [];
        $sourceTotals = [];
        $types = $sale ? ['sale_return','sale_return_amendment'] : ['purchase_return','purchase_return_amendment'];
        $movements = StockMovement::query()->forTenant((int)$warehouse->tenant_id)
            ->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)
            ->where('reference_ulid',$returnUlid)->whereIn('reference_type',$types)->orderBy('id')->get();
        foreach ($movements as $movement) {
            $allocations = $movement->lot_allocations['entries'] ?? null;
            if (! is_array($allocations)) {
                throw new ApiException('LOT_REVISION_SOURCE_UNVERIFIED','Return lacks complete immutable lot evidence; do not infer historical lot allocations.',422);
            }
            $total = '0.000000';
            foreach ($allocations as $row) {
                $source = $row['source_movement_ulid'] ?? null;
                $key = $source ?? '';
                if ($source===null && ! ($row['general_return'] ?? false)) {
                    throw new ApiException('LOT_RECONCILIATION_REQUIRED','Return evidence has no verified source or general receipt marker.',409);
                }
                $batch = $this->lots->batches((int)$warehouse->tenant_id,$warehouse->id,$product->id)
                    ->where('ulid',$row['lot_ulid'] ?? '')->first();
                if (! $batch || $batch->batch_number!==($row['batch_number'] ?? null) || $batch->expiry_date?->toDateString()!==($row['expiry_date'] ?? null)) {
                    throw new ApiException('LOT_RECONCILIATION_REQUIRED','Return lot identity does not reconcile.',409);
                }
                $this->add($old,$key,['batch_number'=>$batch->batch_number,'expiry_date'=>$batch->expiry_date?->toDateString(),'lot_ulid'=>$batch->ulid],$row['quantity']);
                $sourceTotals[$key]=bcadd($sourceTotals[$key] ?? '0',$row['quantity'],6);
                $total=bcadd($total,$row['quantity'],6);
            }
            if (bccomp($total,(string)$movement->quantity,6)!==0) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Return movement does not reconcile with its lot evidence.',409);
            }
        }
        foreach (array_unique([...array_keys($expectedOld),...array_keys($sourceTotals)]) as $key) {
            if (bccomp($sourceTotals[$key] ?? '0',$expectedOld[$key] ?? '0',6)!==0) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Effective return source differs from immutable lot evidence.',409);
            }
        }
        $old = array_filter($old,fn($row)=>bccomp($row['quantity'],'0',6)!==0);
        foreach ($old as $row) {
            if (bccomp($row['quantity'],'0',6)!==(int)$sign) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Effective return allocation has inconsistent signs.',409);
            }
            $originalState=$states[$row['source_movement_ulid'] ?? ''] ?? null;
            if ($row['source_movement_ulid']!==null && (! $originalState ||
                ! isset($originalState['remaining'][$row['lot_ulid']]) ||
                bccomp(bcmul($row['quantity'],$sign,6),$originalState['remaining'][$row['lot_ulid']]['quantity'],6)>0)) {
                throw new ApiException('LOT_RECONCILIATION_REQUIRED','Existing return exceeds its verified original lot budget.',409);
            }
        }

        $desired=[];
        $selections=[];
        foreach ($afterLines as $index=>$line) {
            $sourceLine=$line[$sourceModel]?->ulid;
            $state=$this->state($warehouse,$product,$type,$afterSource,$sourceLine,$returnUlid);
            $key=$state ? $state['original']->ulid : '';
            $required=(string)$line[$field];
            $signed=bcmul($required,$sign,6);
            $input=$line['lot_inputs'] ?? null;
            $receipt=$sale && $state===null;
            if ($input===null) {
                if (bccomp($signed,$expectedOld[$key] ?? '0',6)!==0) {
                    throw new ApiException('LOT_RETURN_SELECTION_REQUIRED','Verify complete effective return lot quantities before saving a correction.',422);
                } else {
                    foreach ($old as $row) {
                        if ($row['source_movement_ulid']===($key===''?null:$key)) {
                            $this->add($desired,$key,$row,$row['quantity']);
                        }
                    }
                }
            }
            if ($input!==null) {
                $normalized=$this->lots->normalizeReturnInputs($warehouse,$product,$input,$required,$receipt);
                foreach ($normalized['entries'] as $row) {
                    if ($receipt) {
                        $identity=$this->lots->identity($product,$row);
                    } else {
                        $batch=$this->lots->batches((int)$warehouse->tenant_id,$warehouse->id,$product->id)->where('ulid',$row['lot_ulid'])->firstOrFail();
                        $identity=['batch_number'=>$batch->batch_number,'expiry_date'=>$batch->expiry_date?->toDateString(),'lot_ulid'=>$batch->ulid];
                    }
                    $this->add($desired,$key,$identity,bcmul($row['quantity'],$sign,6));
                }
            }
            $entries=[];
            $total='0.000000';
            foreach ($desired as $row) {
                if ($row['source_movement_ulid']!==($key===''?null:$key)) continue;
                $abs=bcmul($row['quantity'],$sign,6);
                $total=bcadd($total,$abs,6);
                if ($state && (! isset($state['remaining'][$row['lot_ulid']]) ||
                    bccomp($abs,$state['remaining'][$row['lot_ulid']]['quantity'],6)>0)) {
                    throw new ApiException('LOT_RETURN_EXCEEDS_SOURCE','Revised quantity exceeds the original verified source lot budget.',422);
                }
                if (! $sale && $state) {
                    $identity=$this->lots->identity($product,$line);
                    if ($identity['batch_number']!==$row['batch_number'] || $identity['expiry_date']!==$row['expiry_date']) {
                        throw new ApiException('LOT_IDENTITY_CONFLICT','Purchase return batch and expiry must match its original source lot.',422);
                    }
                }
                $entries[]=$receipt?['batch_number'=>$row['batch_number'],'expiry_date'=>$row['expiry_date'],'quantity'=>$abs]:
                    ['lot_ulid'=>$row['lot_ulid'],'quantity'=>$abs];
            }
            if (bccomp($total,$required,6)!==0) {
                throw new ApiException('LOT_QUANTITY_MISMATCH','The revised return lot quantity is not the exact effective line quantity.',422);
            }
            $selections[$index]=['verified'=>true,'entries'=>$entries];
        }
        $changes=[];
        foreach (array_unique([...array_keys($old),...array_keys($desired)]) as $key) {
            $before=$old[$key]['quantity'] ?? '0.000000';
            $after=$desired[$key]['quantity'] ?? '0.000000';
            $delta=bcsub($after,$before,6);
            if (bccomp($delta,'0',6)!==0) {
                $row=$desired[$key] ?? $old[$key];
                $changes[]=['batch_number'=>$row['batch_number'],'expiry_date'=>$row['expiry_date'],
                    'source_movement_ulid'=>$row['source_movement_ulid'],'quantity'=>$delta,
                    'previous_effective_quantity'=>$before,'effective_quantity'=>$after];
            }
        }
        return ['changes'=>$changes,'selections'=>$selections];
    }

    private function state(Warehouse $warehouse,Product $product,StockMovementType $type,?string $document,?string $line,string $returnUlid): ?array
    {
        if ($document===null) {
            if ($line!==null) throw new ApiException('LOT_SOURCE_REQUIRED','General return must not claim an invoice line.',422);
            return null;
        }
        if ($line===null) throw new ApiException('LOT_SOURCE_REQUIRED','Select the original verified invoice line.',422);
        $state=$this->lots->sourceState($warehouse,$product,$type,['document_ulid'=>$document,'line_ulid'=>$line],$returnUlid);
        if (! $state) throw new ApiException('LOT_SOURCE_REQUIRED','Original transaction has no verified lot allocation.',422);
        return $state;
    }

    private function add(array &$map,string $source,array $identity,string $quantity): void
    {
        $key=json_encode([$source,$identity['batch_number'],$identity['expiry_date']],JSON_THROW_ON_ERROR);
        $map[$key] ??= ['batch_number'=>$identity['batch_number'],'expiry_date'=>$identity['expiry_date'],
            'lot_ulid'=>$identity['lot_ulid'] ?? null,'source_movement_ulid'=>$source===''?null:$source,'quantity'=>'0.000000'];
        $map[$key]['quantity']=bcadd($map[$key]['quantity'],$quantity,6);
    }
}
