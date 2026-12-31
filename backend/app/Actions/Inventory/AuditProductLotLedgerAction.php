<?php

namespace App\Actions\Inventory;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\DocumentRevision;
use App\Models\SaleReturnLine;
use App\Models\PurchaseReturnLine;
use App\Models\ProductBatch;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Security\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Replay immutable evidence in insertion order. Only the mutable lot
 * projection is repairable here: aggregate stock/value, original movement
 * rows, invoice history and journals are never changed.
 */
final class AuditProductLotLedgerAction
{
    public function __construct(private readonly TenantContext $context, private readonly StockLedgerLock $lock, private readonly AuditLogger $audit) {}

    public function execute(Product $product, ?array $repair = null): array
    {
        return DB::transaction(function () use ($product,$repair): array {
            $tenant=$this->context->tenantId(); $warehouse=$this->context->warehouse();
            $this->lock->acquire($tenant);
            $product=Product::query()->forTenant($tenant)->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $balance=StockBalance::query()->forTenant($tenant)->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)->lockForUpdate()->first();
            $projected=ProductBatch::query()->forTenant($tenant)->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)->orderBy('ulid')->lockForUpdate()->get()->keyBy('ulid');
            $expected=[]; $identities=[]; $sourceBudgets=[]; $returned=[]; $effective=[]; $quantity='0.000000';
            $activation=null; $last=null; $digest=hash_init('sha256'); $movementCount=0; $revisionCache=[];
            $movements=StockMovement::query()->forTenant($tenant)->where('warehouse_id',$warehouse->id)->where('product_id',$product->id)->orderBy('id');
            foreach ($movements->cursor() as $movement) {
                $movementCount++;
                if ((int)$movement->branch_id !== (int)$warehouse->branch_id) $this->invalid('Movement branch differs from its warehouse.');
                $q=$this->decimal((string)$movement->quantity);
                $data=$movement->lot_allocations;
                $last=$movement;
                hash_update($digest,json_encode([$movement->ulid,$movement->movement_type->value,$movement->reference_type,$movement->reference_ulid,$movement->reference_line_ulid,$q,$data],JSON_THROW_ON_ERROR));
                if ($activation===null && $data===null) {
                    $quantity=bcadd($quantity,$q,6);
                    continue;
                }
                if (! is_array($data) || ($data['version'] ?? null)!==1 || ! is_array($data['entries'] ?? null) || ! array_is_list($data['entries'])) {
                    $this->invalid('Missing or malformed lot movement evidence.');
                }
                $kind=$data['kind'] ?? null;
                $type=$movement->movement_type->value;
                $reference=$movement->reference_type;
                if ($activation===null) {
                    if ($kind!=='activation'||$type!=='lot_reclassification'||$reference!=='inventory_lot_reconciliation'||bccomp($q,'0',6)!==0
                        || bccomp($quantity,'0',6)<0 || (string)$movement->total_cost!=='0.0000' || (string)$movement->unit_cost!=='0.0000') {
                        $this->invalid('The first lot record is not a valid physical activation.');
                    }
                    $activation=$movement;
                    $unclassified='0.000000'; $seenUnknown=false; $sum='0.000000';
                    foreach ($data['entries'] as $row) {
                        if (! is_array($row)) $this->invalid('Invalid activation allocation.');
                        $amount=$this->decimal($row['quantity'] ?? null);
                        if (($row['lot_ulid'] ?? null)===null) {
                            if ($seenUnknown || ($row['unclassified'] ?? false)!==true || bccomp($amount,'0',6)>=0) $this->invalid('Invalid unclassified activation evidence.');
                            $seenUnknown=true; $unclassified=$amount;
                        } else {
                            $ulid=$this->identity($row,$expected,$identities);
                            if (bccomp($amount,'0',6)<=0 || bccomp($expected[$ulid]['quantity'],'0',6)!==0) $this->invalid('Invalid or repeated physical activation lot.');
                            $expected[$ulid]['quantity']=$amount;
                            $sum=bcadd($sum,$amount,6);
                        }
                    }
                    if (bccomp($sum,$quantity,6)!==0 || bccomp(bcadd($unclassified,$quantity,6),'0',6)!==0) $this->invalid('Activation does not match the legacy aggregate quantity.');
                    continue;
                }
                $allowed = match ($kind) {
                    'posting' => match ($reference) {
                        'purchase_invoice'=>['purchase'], 'sale'=>['sale'],
                        'sale_return'=>['sale_return'], 'purchase_return'=>['purchase_return'],
                        'inventory_opening_balance'=>['opening_balance'], 'inventory_adjustment'=>['adjustment_in','adjustment_out'],
                        'inventory_stock_take'=>['adjustment_in','adjustment_out','lot_reclassification'],
                        default=>[],
                    },
                    'revision'=>match($reference) {
                        'purchase_invoice_amendment'=>['purchase_amendment','lot_reclassification'],
                        'sale_amendment'=>['sale_amendment','lot_reclassification'],
                        'inventory_adjustment_amendment'=>['adjustment_in','adjustment_out','lot_reclassification'],
                        default=>[],
                    },
                    'return_revision'=>match($reference) {
                        'sale_return_amendment'=>['sale_return_amendment','lot_reclassification'],
                        'purchase_return_amendment'=>['purchase_return_amendment','lot_reclassification'],
                        default=>[],
                    },
                    default=>[],
                };
                if (! in_array($type,$allowed,true) || ! $this->ulid($movement->reference_ulid) || ($kind==='posting'&&!$this->ulid($movement->reference_line_ulid))) $this->invalid('Unsupported or inconsistent lot movement type.');
                if ($type==='lot_reclassification' && (bccomp($q,'0',6)!==0 || (string)$movement->total_cost!=='0.0000')) $this->invalid('Lot-only correction changes aggregate quantity or valuation.');
                if (($kind==='posting' && match($type) {
                    'purchase','opening_balance','sale_return','adjustment_in'=>bccomp($q,'0',6)<=0,
                    'sale','purchase_return','adjustment_out'=>bccomp($q,'0',6)>=0,
                    default=>false,
                })) $this->invalid('Ordinary movement has an invalid aggregate direction.');
                $isReturn=in_array($reference,['sale_return','purchase_return','sale_return_amendment','purchase_return_amendment'],true);
                $returnSign=str_starts_with($reference,'sale_return')?'1':'-1';
                $documentKey=str_ends_with($reference,'_amendment')?substr($reference,0,-10):$reference;
                $documentKey.=':'.$movement->reference_ulid;
                $originalReturnSource=null;
                if ($isReturn && $kind==='posting') {
                    $lineModel=$reference==='sale_return'?SaleReturnLine::class:PurchaseReturnLine::class;
                    $parent=$reference==='sale_return'?'saleReturn':'purchaseReturn';
                    $originalLine=$lineModel::query()->where('tenant_id',$tenant)->where('product_id',$product->id)
                        ->where('ulid',$movement->reference_line_ulid)
                        ->whereHas($parent,fn($query)=>$query->where('tenant_id',$tenant)->where('warehouse_id',$warehouse->id)->where('ulid',$movement->reference_ulid))->first();
                    if (! $originalLine) $this->invalid('Original return movement does not belong to its recorded document line.');
                    $originalReturnSource=$reference==='sale_return'
                        ? ['document'=>$originalLine->saleReturn->sale?->ulid,'line'=>$originalLine->saleItem?->ulid]
                        : ['document'=>$originalLine->purchaseReturn->purchaseInvoice?->ulid,'line'=>$originalLine->purchaseInvoiceLine?->ulid];
                }
                $net=[]; $sourceNet=[]; $docNet=[]; $sum='0.000000'; $counted=[];
                foreach ($data['entries'] as $row) {
                    if (! is_array($row)) $this->invalid('Malformed lot allocation row.');
                    $amount=$this->decimal($row['quantity'] ?? null);
                    $ulid=$this->identity($row,$expected,$identities);
                    $net[$ulid]=bcadd($net[$ulid] ?? '0',$amount,6);
                    $sum=bcadd($sum,$amount,6);
                    $source=$row['source_movement_ulid'] ?? null; $budget=null;
                    if ($isReturn) {
                        if ($source===null) {
                            if (($row['general_return'] ?? false)!==true || ($row['physical_verified'] ?? false)!==true) $this->invalid('General return lacks verified independent provenance.');
                        } else {
                            if (! is_string($source)||!isset($sourceBudgets[$source][$ulid]) || ($row['general_return'] ?? false)) $this->invalid('Return source is missing, not the original lot, or outside this position.');
                            $budget=$sourceBudgets[$source][$ulid];
                            if ($budget['return_sign']!==$returnSign) $this->invalid('Return source direction is invalid.');
                            $sourceNet[$source][$ulid]=bcadd($sourceNet[$source][$ulid] ?? '0',bcmul($amount,$returnSign,6),6);
                        }
                    } elseif ($source!==null || ($row['general_return'] ?? false)) $this->invalid('Non-return movement contains return provenance.');

                    if ($originalReturnSource!==null &&
                        ($originalReturnSource['document']!==($budget['document_ulid'] ?? null)
                        || $originalReturnSource['line']!==($budget['line_ulid'] ?? null))) $this->invalid('Return provenance differs from its original invoice line.');

                    $docAllocationKey=json_encode([$documentKey,$source,$ulid],JSON_THROW_ON_ERROR);
                    if ($kind==='revision'||$kind==='return_revision') {
                        $previous=$this->decimal($row['previous_effective_quantity'] ?? null);
                        $next=$this->decimal($row['effective_quantity'] ?? null);
                        if (isset($docNet[$docAllocationKey])||!is_int($row['revision_number'] ?? null)||$row['revision_number']<1
                            || bccomp($previous,$effective[$docAllocationKey] ?? '0',6)!==0
                            || bccomp(bcadd($previous,$amount,6),$next,6)!==0) $this->invalid('Revision does not reconcile with preceding document lot evidence.');
                        if ($kind==='return_revision') {
                            $revisionType=$returnSign==='1'?'sale_return':'purchase_return';
                            $revisionKey=$revisionType.':'.$movement->reference_ulid.':'.$row['revision_number'];
                            $revisionCache[$revisionKey] ??= DocumentRevision::query()->forTenant($tenant)
                                ->where('document_type',$revisionType)->where('document_ulid',$movement->reference_ulid)
                                ->where('revision_number',$row['revision_number'])->first();
                            $revision=$revisionCache[$revisionKey];
                            if (! $revision) $this->invalid('Return lot revision has no corresponding immutable document revision.');
                            foreach ([[$revision->before_snapshot,$previous],[$revision->after_snapshot,$next]] as [$snapshot,$signed]) {
                                if (bccomp($signed,'0',6)===0) continue;
                                $this->validateReturnSnapshot($snapshot,$product->ulid,$returnSign,$budget,$row,$signed);
                            }
                        }
                    }
                    $docNet[$docAllocationKey]=bcadd($docNet[$docAllocationKey] ?? '0',$amount,6);

                    if ($reference==='inventory_stock_take') {
                        $old=$this->decimal($row['previous_quantity'] ?? null);
                        $count=$this->decimal($row['counted_quantity'] ?? null);
                        if (isset($counted[$ulid])||($row['physical_verified'] ?? false)!==true||bccomp($count,'0',6)<0
                            ||bccomp($old,$expected[$ulid]['quantity'],6)!==0||bccomp(bcadd($old,$amount,6),$count,6)!==0) $this->invalid('Full physical count evidence is inconsistent.');
                        $counted[$ulid]=true;
                    } elseif ($kind==='posting' && (bccomp($amount,'0',6)!==bccomp($q,'0',6)||bccomp($amount,'0',6)===0)) {
                        $this->invalid('Ordinary lot posting direction is inconsistent.');
                    }
                    if ($reference==='sale'||$reference==='purchase_invoice') {
                        if (isset($sourceBudgets[$movement->ulid][$ulid])) $this->invalid('Original transaction repeats a lot allocation.');
                        $sourceBudgets[$movement->ulid][$ulid]=['quantity'=> $reference==='sale'?bcsub('0',$amount,6):$amount,
                            'return_sign'=>$reference==='sale'?'1':'-1','document_ulid'=>$movement->reference_ulid,'line_ulid'=>$movement->reference_line_ulid];
                    }
                }
                if (bccomp($sum,$q,6)!==0) $this->invalid('Lot allocation does not equal immutable stock movement.');
                if ($reference==='inventory_stock_take' && count($counted)!==count($expected)) $this->invalid('Physical count omitted an existing lot.');
                // Apply net changes only after validating EVERY evidence row.
                foreach ($net as $ulid=>$amount) {
                    $next=bcadd($expected[$ulid]['quantity'],$amount,6);
                    if (bccomp($next,'0',6)<0) $this->invalid('Replay would make a physical lot negative.');
                    $expected[$ulid]['quantity']=$next;
                }
                foreach ($sourceNet as $source=>$rows) foreach ($rows as $ulid=>$amount) {
                    $next=bcadd($returned[$source][$ulid] ?? '0',$amount,6);
                    if (bccomp($next,'0',6)<0 || bccomp($next,$sourceBudgets[$source][$ulid]['quantity'],6)>0) $this->invalid('Replay exceeds original source return capacity.');
                    $returned[$source][$ulid]=$next;
                }
                foreach ($docNet as $key=>$amount) $effective[$key]=bcadd($effective[$key] ?? '0',$amount,6);
                $quantity=bcadd($quantity,$q,6);
            }

            if ($activation===null) {
                if ($projected->isNotEmpty() || $balance?->lot_activation_movement_id) $this->invalid('Projection exists without immutable activation.');
                if ($repair!==null) throw new ApiException('LOT_NOT_ACTIVE','No lot ledger exists for this product and warehouse.',422);
                return ['status'=>'not_active','repairable'=>false,'product_ulid'=>$product->ulid,'warehouse_ulid'=>$warehouse->ulid,
                    'ledger_quantity'=>$quantity,'movement_count'=>$movementCount,'lot_count'=>0,'changes'=>[]];
            }
            if (! $balance || (int)$balance->branch_id!==(int)$warehouse->branch_id || (int)$balance->lot_activation_movement_id!==(int)$activation->id
                ||(int)$balance->last_movement_id!==(int)$last->id ||bccomp((string)$balance->quantity,$quantity,6)!==0) {
                throw new ApiException('LOT_AGGREGATE_RECONCILIATION_REQUIRED','Aggregate stock quantity or movement pointers do not agree with the immutable ledger. Lot repair cannot change aggregate stock or valuation.',409);
            }
            $total='0.000000'; $changes=[]; $actual=[];
            foreach ($projected as $ulid=>$lot) {
                if (! isset($expected[$ulid])) $this->invalid('Orphan lot projection has no immutable identity evidence.');
                $identity=$expected[$ulid];
                if ((int)$lot->branch_id!==(int)$warehouse->branch_id || $lot->batch_number!==$identity['batch_number']||$lot->expiry_date?->toDateString()!==$identity['expiry_date']) $this->invalid('Projected lot identity differs from immutable evidence.');
                $actual[$ulid]=(string)$lot->quantity;
            }
            ksort($expected); ksort($actual);
            foreach ($expected as $ulid=>$identity) {
                $total=bcadd($total,$identity['quantity'],6);
                $current=$actual[$ulid] ?? null;
                if ($current===null && DB::table('product_batches')->where('ulid',$ulid)->exists()) $this->invalid('A recorded lot identity collides with an existing position.');
                if ($current===null || bccomp($current,$identity['quantity'],6)!==0) {
                    $changes[]=['lot_ulid'=>$ulid,'batch_number'=>$identity['batch_number'],'expiry_date'=>$identity['expiry_date'],
                        'current_quantity'=>$current,'expected_quantity'=>$identity['quantity']];
                }
            }
            if (bccomp($total,$quantity,6)!==0) $this->invalid('Replayed lots do not match immutable aggregate quantity.');
            $fingerprint=hash('sha256',json_encode([$tenant,$warehouse->id,$product->id,hash_final($digest),$actual,$expected],JSON_THROW_ON_ERROR));
            if ($repair!==null) {
                if (! hash_equals($fingerprint,$repair['expected_fingerprint'])) throw new ApiException('LOT_AUDIT_STALE','Lot audit changed; check again before repairing.',409);
                foreach ($changes as $change) {
                    $ulid=$change['lot_ulid']; $lot=$projected->get($ulid);
                    if ($lot) {
                        $lot->quantity=$change['expected_quantity']; $lot->save();
                    } else {
                        $lot=new ProductBatch;
                        $lot->forceFill(['ulid'=>$ulid,'tenant_id'=>$tenant,'branch_id'=>$warehouse->branch_id,'warehouse_id'=>$warehouse->id,
                            'product_id'=>$product->id,'batch_number'=>$change['batch_number'],'expiry_date'=>$change['expiry_date'],'quantity'=>$change['expected_quantity']])->save();
                    }
                }
                if ($changes!==[]) $this->audit->record('INVENTORY_LOT_PROJECTION_REPAIRED',[
                    'resource_type'=>'product','resource_ulid'=>$product->ulid,'warehouse_ulid'=>$warehouse->ulid,
                    'last_movement_ulid'=>$last->ulid,'reason'=>$repair['reason'],'fingerprint'=>$fingerprint,
                    'corrected_lots'=>count($changes),'changes'=>$changes,
                ]);
            }
            return ['status'=>$repair!==null?'clean':($changes===[]?'clean':'drift'),'repairable'=>$repair===null&&$changes!==[],
                'product_ulid'=>$product->ulid,'warehouse_ulid'=>$warehouse->ulid,'ledger_quantity'=>$quantity,
                'movement_count'=>$movementCount,'lot_count'=>count($expected),'last_movement_ulid'=>$last->ulid,
                'fingerprint'=>$fingerprint,'changes'=>$changes,'corrected_lots'=>$repair!==null?count($changes):0];
        });
    }

    private function validateReturnSnapshot(mixed $snapshot,string $productUlid,string $sign,?array $budget,array $row,string $signed): void
    {
        $header=$sign==='1'?'original_sale':'original_purchase';
        $field=$sign==='1'?'original_sale_item_ulid':'original_purchase_line_ulid';
        if (! is_array($snapshot) || ($snapshot[$header]['ulid'] ?? null)!==($budget['document_ulid'] ?? null)) {
            $this->invalid('Return revision source differs from immutable document revision.');
        }
        $matches=array_values(array_filter($snapshot['lines'] ?? [],fn($line)=>
            ($line['product']['ulid'] ?? null)===$productUlid && ($line[$field] ?? null)===($budget['line_ulid'] ?? null)));
        if (count($matches)!==1) $this->invalid('Return revision source line differs from immutable document revision.');
        $input=$matches[0]['lot_inputs'] ?? null;
        if (is_array($input)) {
            $qty='0.000000';
            foreach ($input['entries'] ?? [] as $entry) {
                $same=isset($entry['lot_ulid']) ? $entry['lot_ulid']===$row['lot_ulid']
                    : ($entry['batch_number'] ?? null)===($row['batch_number'] ?? null)&&($entry['expiry_date'] ?? null)===($row['expiry_date'] ?? null);
                if ($same) $qty=bcadd($qty,$this->decimal($entry['quantity'] ?? null),6);
            }
            if (bccomp(bcmul($qty,$sign,6),$signed,6)!==0) $this->invalid('Return revision lot amounts differ from immutable document snapshot.');
        }
    }

    private function ulid(mixed $value): bool
    {
        return is_string($value)&&(bool)preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$value);
    }

    private function decimal(mixed $value): string
    {
        if (! is_string($value)||!preg_match('/^-?(?:0|[1-9]\d{0,13})(?:\.\d{1,6})?$/D',$value)) $this->invalid('Malformed decimal in immutable lot evidence.');
        return bcadd($value,'0',6);
    }

    private function identity(array $row,array &$expected,array &$identities): string
    {
        $ulid=$row['lot_ulid'] ?? null; $batch=$row['batch_number'] ?? null; $expiry=$row['expiry_date'] ?? null;
        if (! is_string($ulid)||!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$ulid)
            || ($batch!==null&&(!is_string($batch)||trim($batch)===''||trim($batch)!==$batch||mb_strlen($batch)>100))
            || ($expiry!==null&&(!is_string($expiry)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$expiry)||!checkdate((int)substr($expiry,5,2),(int)substr($expiry,8,2),(int)substr($expiry,0,4))))
            || ($batch===null&&$expiry===null)) $this->invalid('Invalid immutable lot identity.');
        $key=json_encode([$batch,$expiry],JSON_THROW_ON_ERROR);
        if (isset($identities[$key])&&$identities[$key]!==$ulid) $this->invalid('Multiple immutable lot IDs claim the same identity.');
        if (isset($expected[$ulid])&&($expected[$ulid]['batch_number']!==$batch||$expected[$ulid]['expiry_date']!==$expiry)) $this->invalid('Immutable lot ID changes identity.');
        if ($batch!==null) {
            $batchKey='label:'.$batch;
            if (isset($identities[$batchKey])&&$identities[$batchKey]!==$ulid) $this->invalid('An immutable batch label has conflicting expiry identities.');
            $identities[$batchKey]=$ulid;
        }
        $identities[$key]=$ulid;
        $expected[$ulid] ??= ['batch_number'=>$batch,'expiry_date'=>$expiry,'quantity'=>'0.000000'];
        return $ulid;
    }

    private function invalid(string $message): never
    {
        throw new ApiException('LOT_LEDGER_INVALID',$message.' Projection repair is refused.',409);
    }
}
