<?php

namespace Tests\Feature;

use App\Actions\Inventory\PostStockMovementAction;
use App\Enums\StockMovementType;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\BusinessSetting;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ProductLotTrackingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_verified_physical_activation_preserves_aggregate_and_never_infers_legacy_lot(): void
    {
        $this->signInOwner('lot-opening')->assertOk();
        $product = $this->product();
        $context = app(TenantContext::class);
        app(PostStockMovementAction::class)->execute([
            'warehouse' => $context->warehouse(), 'product' => $product,
            'movement_type' => StockMovementType::OpeningBalance, 'quantity' => '3',
            'unit_cost' => '10', 'reference_type' => 'legacy_fixture', 'update_average_cost' => true,
        ]);
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $state = $this->getJson($route)->assertOk()->assertJsonPath('active', false)
            ->assertJsonPath('unclassified_quantity', '3.000000')->assertJsonCount(0, 'lots');
        $payload = [
            'expected_last_movement_ulid' => $state->json('last_movement_ulid'),
            'physical_count_verified' => true, 'reason' => 'Physical count of existing cartons',
            'lots' => [['batch_number'=>'A','expiry_date'=>now()->addDays(10)->toDateString(),'quantity'=>'2']],
        ];
        $this->postJson($route.'/activate', $payload, $this->idem('baseline-disabled'))
            ->assertForbidden()->assertJsonPath('error.key', 'LOT_ACTIVATION_DISABLED');
        config(['inventory.lot_activation_enabled' => true]);
        $this->postJson($route.'/activate', $payload, $this->idem('baseline-mismatch'))->assertStatus(422);
        $this->assertSame(0, ProductBatch::query()->count());
        $this->assertSame(1, StockMovement::query()->count());
        $payload['lots'][] = ['batch_number'=>'B','expiry_date'=>now()->addDays(20)->toDateString(),'quantity'=>'1'];
        $this->postJson($route.'/activate', [...$payload, 'expected_last_movement_ulid' => null], $this->idem('baseline-stale'))
            ->assertStatus(409)->assertJsonPath('error.key', 'LOT_RECONCILIATION_REQUIRED');
        $journals = JournalEntry::query()->count();
        $this->postJson($route.'/activate', $payload, $this->idem('baseline'))->assertOk();
        $this->postJson($route.'/activate', $payload, $this->idem('baseline'))->assertOk();
        $state = $this->getJson($route)->assertOk()->assertJsonPath('active', true)
            ->assertJsonPath('quantity', '3.000000')->assertJsonPath('unclassified_quantity', '0.000000')
            ->assertJsonCount(2, 'lots');
        $this->assertNoInternalIds($state->json());
        $balance = StockBalance::query()->where('product_id', $product->id)->sole();
        $this->assertSame('10.0000', (string) $balance->average_cost);
        $this->assertSame('30.0000', (string) $balance->stock_value);
        $this->assertSame($journals, JournalEntry::query()->count());
        $movement = StockMovement::query()->where('movement_type', 'lot_reclassification')->sole();
        $this->assertSame('0.000000', (string) $movement->quantity);
        $this->assertSame('-3.000000', $movement->lot_allocations['entries'][2]['quantity']);
        $this->assertTrue($movement->lot_allocations['entries'][2]['unclassified']);
        $this->assertSame(2, StockMovement::query()->count());
        $this->patchJson('/api/products/'.$product->ulid, ['track_expiry' => false])->assertStatus(422);

        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('lot-other')->assertOk();
        $this->getJson($route)->assertNotFound();
        $this->getJson($route.'/audit')->assertNotFound();
        $this->getJson('/api/reports/products/expiry-stock?horizon_days=30&include_expired=1')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_purchase_fefo_manual_sale_linked_returns_and_actual_expiry_remaining_stock(): void
    {
        $this->signInOwner('lot-flow')->assertOk();
        $this->purchaseClearing();
        config(['inventory.lot_activation_enabled' => true]);
        $product = $this->product();
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate', [
            'expected_last_movement_ulid' => null, 'physical_count_verified' => true,
            'reason' => 'Verified empty shelf', 'lots' => [],
        ], $this->idem('empty'))->assertOk();
        $supplier = $this->postJson('/api/suppliers', ['code'=>'LOT-SUP','name'=>'Lot Supplier'])->assertCreated()->json('ulid');
        $early = now()->addDays(10)->toDateString();
        $late = now()->addDays(20)->toDateString();
        $expired = now()->subDay()->toDateString();
        [$purchase, $purchaseLine] = $this->purchase($product, $supplier, 'EARLY', $early, '4');
        $this->purchase($product, $supplier, 'LATE', $late, '5');
        $this->purchase($product, $supplier, 'EXPIRED', $expired, '2');
        $lots = $this->getJson($route)->assertOk()->assertJsonPath('quantity', '11.000000')->json('lots');
        $lots = collect($lots)->keyBy('batch_number');
        $this->assertFalse($lots['EXPIRED']['eligible']);

        $this->postJson('/api/sales', ['items'=>[['product_ulid'=>$product->ulid,'quantity'=>'1']]],
            $this->idem('no-lot-review'))->assertStatus(422)->assertJsonPath('error.key','LOT_SELECTION_REQUIRED');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','11.000000');
        $sale1 = $this->sale($product, '2', 'auto');
        $this->assertStringContainsString('EARLY', json_encode(StockMovement::query()->where('reference_ulid', $sale1)->sole()->lot_allocations));
        $sale2 = $this->sale($product, '1', 'manual', [['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'1']]);
        $this->assertSame(1, StockMovement::query()->where('reference_ulid', $sale2)->count());
        $this->assertSame($sale2, $this->sale($product, '1', 'manual', [['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'1']]));
        $this->postJson('/api/sales', ['items'=>[['product_ulid'=>$product->ulid,'quantity'=>'1',
            'lot_selection'=>[['lot_ulid'=>$lots['EXPIRED']['ulid'],'quantity'=>'1']]]]], $this->idem('expired-sale'))
            ->assertStatus(422)->assertJsonPath('error.key','LOT_NOT_AVAILABLE');

        $saleItem = $this->getJson('/api/sales/'.$sale2.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $return = $this->postJson('/api/sales-returns', ['sale_ulid'=>$sale2], $this->idem('return'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/lines', ['sale_item_ulid'=>$saleItem,'quantity'=>'1'])->assertCreated();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $restored = StockMovement::query()->where('reference_ulid', $return)->sole();
        $this->assertSame($lots['LATE']['ulid'], $restored->lot_allocations['entries'][0]['lot_ulid']);

        $returnPurchase = $this->postJson('/api/purchase-returns', ['purchase_ulid'=>$purchase,
            'warehouse_ulid'=>app(TenantContext::class)->warehouse()->ulid])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$returnPurchase.'/lines', [
            'purchase_line_ulid'=>$purchaseLine, 'quantity'=>'1',
        ])->assertCreated();
        $this->postJson('/api/purchase-returns/'.$returnPurchase.'/post')->assertOk();
        $this->assertSame('1.000000', (string) ProductBatch::query()->where('batch_number','EARLY')->sole()->quantity);
        $this->assertSame('5.000000', (string) ProductBatch::query()->where('batch_number','LATE')->sole()->quantity);
        $this->assertSame('2.000000', (string) ProductBatch::query()->where('batch_number','EXPIRED')->sole()->quantity);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','8.000000');
        $report = $this->getJson('/api/reports/products/expiry-stock?horizon_days=30&include_expired=1')
            ->assertOk()->assertJsonCount(3,'data')->assertJsonPath('data.0.expired',true)
            ->assertJsonPath('data.1.remaining_quantity','1.000000');
        $this->assertNoInternalIds($report->json());
        $this->getJson('/api/reports/products/expiry-stock?horizon_days=30')
            ->assertOk()->assertJsonCount(2,'data');
        // Browser query parameters arrive as strings; validate then explicitly cast
        // horizon and pagination before passing them to Carbon/the paginator.
        $this->getJson('/api/reports/products/expiry-stock?horizon_days=15&include_expired=0&per_page=1&page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.batch_number', 'EARLY')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.current_page', 1);
        $this->getJson('/api/reports/products/expiry-stock?horizon_days=30&include_expired=1&per_page=1&page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.batch_number', 'EARLY')
            ->assertJsonPath('meta.current_page', 2)->assertJsonPath('meta.last_page', 3);
        $this->getJson('/api/reports/products/expiry-stock?horizon_days=0')->assertStatus(422);
        // Turning off pilot activation cannot turn off protection of existing lots.
        config(['inventory.lot_activation_enabled' => false]);
        $context = app(TenantContext::class);
        try {
            app(PostStockMovementAction::class)->execute([
                'warehouse'=>$context->warehouse(), 'product'=>$product, 'movement_type'=>StockMovementType::AdjustmentIn,
                'quantity'=>'1', 'unit_cost'=>'10', 'reference_type'=>'unsupported_fixture',
            ]);
            $this->fail('Unsupported active movement must not post.');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('LOT_OPERATION_UNSUPPORTED', $e->errorKey);
        }
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','8.000000');
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_partial_multi_lot_and_verified_general_returns_with_source_caps_and_draft_revalidation(): void
    {
        $this->signInOwner('lot-return-splits')->assertOk();
        $this->purchaseClearing();
        config(['inventory.lot_activation_enabled' => true]);
        $product = $this->product();
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate', [
            'expected_last_movement_ulid'=>null, 'physical_count_verified'=>true,
            'reason'=>'Verified zero baseline', 'lots'=>[],
        ], $this->idem('split-activate'))->assertOk();
        $supplier = $this->postJson('/api/suppliers', ['code'=>'SPLIT-SUP','name'=>'Split Supplier'])->assertCreated()->json('ulid');
        $this->purchase($product,$supplier,'EARLY',now()->addDays(10)->toDateString(),'3');
        $this->purchase($product,$supplier,'LATE',now()->addDays(20)->toDateString(),'5');
        $this->purchase($product,$supplier,'UNSOLD',now()->addDays(30)->toDateString(),'2');
        $lots = collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $sale = $this->sale($product,'6','split-sale');
        $source = $this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()
            ->assertJsonPath('data.0.lot_tracking_active',true)->assertJsonCount(2,'data.0.returnable_lots');
        $this->assertNoInternalIds($source->json());
        $item = $source->json('data.0.sale_item_ulid');
        $return = $this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('split-return'))->assertCreated()->json('ulid');
        $line = $this->postJson('/api/sales-returns/'.$return.'/lines',[
            'sale_item_ulid'=>$item,'quantity'=>'1',
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/post')
            ->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_SELECTION_REQUIRED');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','4.000000');
        $this->patchJson('/api/sales-returns/'.$return.'/lines/'.$line,[
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['UNSOLD']['ulid'],'quantity'=>'1']]],
        ])->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_EXCEEDS_SOURCE');
        $this->patchJson('/api/sales-returns/'.$return.'/lines/'.$line,[
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'1']]],
        ])->assertOk()->assertJsonPath('lot_inputs.entries.0.lot_ulid',$lots['LATE']['ulid']);
        $this->getJson('/api/sales-returns/'.$return)->assertOk()->assertJsonPath('lines.0.lot_inputs.verified',true);
        // Physical choice must be cleared by a quantity change without replacement inputs.
        $this->patchJson('/api/sales-returns/'.$return.'/lines/'.$line,['quantity'=>'2'])
            ->assertOk()->assertJsonPath('lot_inputs',null);
        $this->patchJson('/api/sales-returns/'.$return.'/lines/'.$line,[
            'lot_inputs'=>['verified'=>true,'entries'=>[
                ['lot_ulid'=>$lots['EARLY']['ulid'],'quantity'=>'1'],
                ['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'1'],
            ]],
        ])->assertOk();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $movement = StockMovement::query()->where('reference_ulid',$return)->sole();
        $original = StockMovement::query()->where('reference_ulid',$sale)->sole();
        $this->assertCount(2,$movement->lot_allocations['entries']);
        $this->assertSame($original->ulid,$movement->lot_allocations['entries'][0]['source_movement_ulid']);
        $this->assertSame($original->ulid,$movement->lot_allocations['entries'][1]['source_movement_ulid']);
        $remaining = $this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data.0.returnable_lots');
        $this->assertSame('2.000000',collect($remaining)->firstWhere('batch_number','EARLY')['quantity']);
        $this->assertSame('2.000000',collect($remaining)->firstWhere('batch_number','LATE')['quantity']);

        $second = $this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('return-cap'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$second.'/lines',[
            'sale_item_ulid'=>$item,'quantity'=>'3',
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'3']]],
        ])->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_EXCEEDS_SOURCE');
        $this->assertSame(0,StockMovement::query()->where('reference_ulid',$second)->count());
        // Drafts are not reservations. A competing valid return may use the
        // same source before this draft posts; the original per-lot cap is rechecked.
        $third = $this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('return-competing'))->assertCreated()->json('ulid');
        foreach ([$second,$third] as $candidate) {
            $this->postJson('/api/sales-returns/'.$candidate.'/lines',[
                'sale_item_ulid'=>$item,'quantity'=>'2',
                'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['LATE']['ulid'],'quantity'=>'2']]],
            ])->assertCreated();
        }
        $this->postJson('/api/sales-returns/'.$third.'/post')->assertOk();
        $this->postJson('/api/sales-returns/'.$second.'/post')->assertStatus(422)
            ->assertJsonPath('error.key','LOT_RETURN_EXCEEDS_SOURCE');
        $this->assertSame(0,StockMovement::query()->where('reference_ulid',$second)->count());

        // Direct general customer return requires verified physical batch
        // evidence and current warehouse cost, not a fictional sale source.
        $context = app(TenantContext::class);
        $type = AccountType::query()->forTenant($context->tenantId())->firstOrFail();
        $account = Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-RET-CASH',
            'name'=>'Lot return settlement','account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        $general = $this->postJson('/api/sales-returns',['account_ulid'=>$account->ulid],$this->idem('general-lot-sale'))->assertCreated()->json('ulid');
        $generalLine = $this->postJson('/api/sales-returns/'.$general.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'2','unit_price'=>'10',
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$general.'/post')->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_SELECTION_REQUIRED');
        $this->patchJson('/api/sales-returns/'.$general.'/lines/'.$generalLine,[
            'lot_inputs'=>['verified'=>true,'entries'=>[
                ['batch_number'=>'CUSTOMER-PHYSICAL','expiry_date'=>now()->subDay()->toDateString(),'quantity'=>'2'],
            ]],
        ])->assertOk();
        $this->postJson('/api/sales-returns/'.$general.'/post')->assertOk();
        $received = StockMovement::query()->where('reference_ulid',$general)->sole();
        $this->assertArrayNotHasKey('source_movement_ulid',$received->lot_allocations['entries'][0]);
        $this->assertTrue($received->lot_allocations['entries'][0]['physical_verified']);
        $physical = ProductBatch::query()->where('batch_number','CUSTOMER-PHYSICAL')->sole();
        $this->assertSame('2.000000',(string) $physical->quantity);
        $this->assertSame('10.0000',(string) $received->unit_cost);

        // Direct supplier return chooses actual existing stock, even expired;
        // it does not allocate FIFO/FEFO or invent a receipt reference.
        $generalPurchase = $this->postJson('/api/purchase-returns',[
            'supplier_ulid'=>$supplier,'warehouse_ulid'=>$context->warehouse()->ulid,
        ])->assertCreated()->json('ulid');
        $purchaseLine = $this->postJson('/api/purchase-returns/'.$generalPurchase.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'1','unit_cost'=>'10',
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$generalPurchase.'/post')->assertStatus(422)
            ->assertJsonPath('error.key','LOT_RETURN_SELECTION_REQUIRED');
        $this->patchJson('/api/purchase-returns/'.$generalPurchase.'/lines/'.$purchaseLine,[
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$physical->ulid,'quantity'=>'1']]],
        ])->assertOk();
        $this->postJson('/api/purchase-returns/'.$generalPurchase.'/post')->assertOk();
        $out = StockMovement::query()->where('reference_ulid',$generalPurchase)->sole();
        $this->assertArrayNotHasKey('source_movement_ulid',$out->lot_allocations['entries'][0]);
        $this->assertTrue($out->lot_allocations['entries'][0]['general_return']);
        $this->assertSame('1.000000',(string) $physical->fresh()->quantity);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','9.000000');
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_original_documents_amended_after_return_draft_cannot_be_posted(): void
    {
        $this->signInOwner('lot-return-revision')->assertOk();
        $this->purchaseClearing();
        $product = $this->product(); // unactivated, legacy amendments remain supported
        $supplier = $this->postJson('/api/suppliers',['code'=>'REV-SUP','name'=>'Revision Supplier'])->assertCreated()->json('ulid');
        $expiry = now()->addDays(30)->toDateString();
        [$purchase,$line] = $this->purchase($product,$supplier,'REV',$expiry,'10');
        $purchaseReturn = $this->postJson('/api/purchase-returns',['purchase_ulid'=>$purchase,
            'warehouse_ulid'=>app(TenantContext::class)->warehouse()->ulid])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$purchaseReturn.'/lines',['purchase_line_ulid'=>$line,'quantity'=>'1'])->assertCreated();
        $this->patchJson('/api/purchases/'.$purchase.'/amend',[
            'lines'=>[['product_ulid'=>$product->ulid,'unit_ulid'=>$product->baseUnit->ulid,'quantity'=>'11',
                'unit_cost'=>'10','batch_number'=>'REV','expiry_date'=>$expiry]],'revision_reason'=>'Correct purchase',
        ],$this->idem('purchase-revision'))->assertOk();
        $this->postJson('/api/purchase-returns/'.$purchaseReturn.'/post')->assertStatus(409)
            ->assertJsonPath('error.key','PURCHASE_RETURN_SOURCE_AMENDED');
        $sale = $this->sale($product,'3','revision-sale');
        $item = $this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $saleReturn = $this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('revision-return'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$saleReturn.'/lines',['sale_item_ulid'=>$item,'quantity'=>'1'])->assertCreated();
        $this->patchJson('/api/sales/'.$sale.'/amend',[
            'items'=>[['product_ulid'=>$product->ulid,'unit_ulid'=>$product->baseUnit->ulid,'quantity'=>'4']],
            'revision_reason'=>'Correct sale',
        ],$this->idem('sale-revision'))->assertOk();
        $this->postJson('/api/sales-returns/'.$saleReturn.'/post')->assertStatus(409)
            ->assertJsonPath('error.key','SALE_RETURN_SOURCE_AMENDED');
        $this->assertSame(0,StockMovement::query()->whereIn('reference_ulid',[$purchaseReturn,$saleReturn])->count());
    }

    public function test_activated_opening_adjustments_and_zero_net_physical_count_preserve_aggregate_and_cost(): void
    {
        $this->signInOwner('lot-inventory-entry')->assertOk();
        config(['inventory.lot_activation_enabled' => true]);
        $product = $this->product();
        $context = app(TenantContext::class);
        $warehouse = $context->warehouse()->ulid;
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate', [
            'expected_last_movement_ulid'=>null, 'physical_count_verified'=>true, 'reason'=>'Verified empty warehouse', 'lots'=>[],
        ],$this->idem('stock-activate'))->assertOk();
        $expiry = now()->addDays(15)->toDateString();
        $opening = $this->postJson('/api/inventory/opening-balances',['warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $line = $this->postJson('/api/inventory/opening-balances/'.$opening.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'5','unit_cost'=>'10',
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/inventory/opening-balances/'.$opening.'/post')->assertStatus(422)
            ->assertJsonPath('error.key','LOT_SELECTION_REQUIRED');
        $this->patchJson('/api/inventory/opening-balances/'.$opening.'/lines/'.$line,[
            'lot_inputs'=>['verified'=>true,'entries'=>[
                ['batch_number'=>'A','expiry_date'=>$expiry,'quantity'=>'2'],
                ['batch_number'=>'B','expiry_date'=>$expiry,'quantity'=>'3'],
            ]],
        ])->assertOk()->assertJsonPath('lot_inputs.verified',true);
        $this->postJson('/api/inventory/opening-balances/'.$opening.'/post')->assertOk();
        $this->postJson('/api/inventory/opening-balances/'.$opening.'/post')->assertOk();
        $this->assertSame(1,StockMovement::query()->where('reference_ulid',$opening)->count());

        $type = AccountType::query()->forTenant($context->tenantId())->firstOrFail();
        $inventory = Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-INV',
            'name'=>'Lot inventory','account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        $offset = Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-OFF',
            'name'=>'Lot offset','account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        BusinessSetting::query()->forTenant($context->tenantId())->update(['inventory_account_id'=>$inventory->id]);
        $adjustment = $this->postJson('/api/inventory/adjustments',['account_ulid'=>$offset->ulid])->assertCreated()->json('ulid');
        $this->postJson('/api/inventory/adjustments/'.$adjustment.'/lines',[
            'product_ulid'=>$product->ulid,'qty_plus'=>'2',
            'lot_inputs'=>['verified'=>true,'entries'=>[['batch_number'=>'C','expiry_date'=>$expiry,'quantity'=>'2']]],
        ])->assertCreated();
        $this->postJson('/api/inventory/adjustments/'.$adjustment.'/post')->assertOk()->assertJsonPath('net_amount','20.0000');
        $lots = collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $out = $this->postJson('/api/inventory/adjustments',['account_ulid'=>$offset->ulid])->assertCreated()->json('ulid');
        $outLine = $this->postJson('/api/inventory/adjustments/'.$out.'/lines',[
            'product_ulid'=>$product->ulid,'qty_minus'=>'2',
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'2']]],
        ])->assertCreated()->json('ulid');
        $this->patchJson('/api/inventory/adjustments/'.$out.'/lines/'.$outLine,['qty_minus'=>'1'])
            ->assertOk()->assertJsonPath('lot_inputs',null);
        $this->patchJson('/api/inventory/adjustments/'.$out.'/lines/'.$outLine,[
            'qty_minus'=>'2','lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'2']]],
        ])->assertOk();
        $this->postJson('/api/inventory/adjustments/'.$out.'/post')->assertOk()->assertJsonPath('net_amount','-20.0000');
        $position = $this->getJson($route.'?include_zero=1')->assertOk()->assertJsonPath('quantity','5.000000')->json();
        $lots = collect($position['lots'])->keyBy('batch_number');
        $this->assertSame('0.000000',$lots['A']['quantity']);
        $count = $this->postJson('/api/inventory/stock-takes',['warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $countLine = ['product_ulid'=>$product->ulid,'counted_quantity'=>'5'];
        $countEvidence = ['verified'=>true,'expected_last_movement_ulid'=>$position['last_movement_ulid'],'entries'=>[
            ['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'0'],
            ['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'2'],
            ['lot_ulid'=>$lots['C']['ulid'],'quantity'=>'1'],
            ['batch_number'=>'D','expiry_date'=>$expiry,'quantity'=>'2'],
        ]];
        $omitted = $countEvidence;
        array_shift($omitted['entries']);
        $this->postJson('/api/inventory/stock-takes/'.$count.'/lines',[...$countLine,'lot_inputs'=>$omitted])
            ->assertStatus(422)->assertJsonPath('error.key','LOT_QUANTITY_MISMATCH');
        $this->putJson('/api/inventory/stock-takes/'.$count.'/draft',[
            'count_date'=>now()->toDateString(),'lines'=>[[...$countLine,'lot_inputs'=>$countEvidence]],
        ])->assertOk()->assertJsonPath('lines.0.lot_inputs.verified',true);
        $journalCount = JournalEntry::query()->count();
        $this->postJson('/api/inventory/stock-takes/'.$count.'/post')->assertOk()->assertJsonPath('lines.0.variance_quantity','0.000000');
        $this->postJson('/api/inventory/stock-takes/'.$count.'/post')->assertOk();
        $movement = StockMovement::query()->where('reference_ulid',$count)->sole();
        $this->assertSame(StockMovementType::LotReclassification,$movement->movement_type);
        $this->assertSame('0.000000',(string) $movement->quantity);
        $this->assertCount(4,$movement->lot_allocations['entries']);
        $this->assertSame($journalCount,JournalEntry::query()->count());
        $balance = StockBalance::query()->where('product_id',$product->id)->sole();
        $this->assertSame('5.000000',(string) $balance->quantity);
        $this->assertSame('10.0000',(string) $balance->average_cost);
        $this->assertSame('50.0000',(string) $balance->stock_value);
        $this->assertSame('2.000000', (string) ProductBatch::query()->where('batch_number','D')->sole()->quantity);

        // A physical count snapshot cannot post after another movement, even
        // if it did not change aggregate quantity. Recount before posting.
        $next = $this->getJson($route.'?include_zero=1')->assertOk()->json();
        $entries = collect($next['lots'])->map(fn ($lot)=>['lot_ulid'=>$lot['ulid'],'quantity'=>$lot['quantity']])->all();
        $snapshot = ['verified'=>true,'expected_last_movement_ulid'=>$next['last_movement_ulid'],'entries'=>$entries];
        $first = $this->postJson('/api/inventory/stock-takes',['warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $second = $this->postJson('/api/inventory/stock-takes',['warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        foreach ([$first,$second] as $pending) {
            $this->postJson('/api/inventory/stock-takes/'.$pending.'/lines',[...$countLine,'lot_inputs'=>$snapshot])->assertCreated();
        }
        $this->postJson('/api/inventory/stock-takes/'.$first.'/post')->assertOk();
        $this->postJson('/api/inventory/stock-takes/'.$second.'/post')->assertStatus(409)->assertJsonPath('error.key','LOT_COUNT_STALE');
        $this->assertSame(0,StockMovement::query()->where('reference_ulid',$second)->count());
        // Net decrease uses existing stock take variance behavior and explicit zero.
        $after = $this->getJson($route.'?include_zero=1')->assertOk()->json();
        $entries = collect($after['lots'])->map(fn ($lot)=>['lot_ulid'=>$lot['ulid'],'quantity'=>$lot['batch_number']==='D'?'0':$lot['quantity']])->all();
        $line = $this->getJson('/api/inventory/stock-takes/'.$second)->assertOk()->json('lines.0.ulid');
        $this->patchJson('/api/inventory/stock-takes/'.$second.'/lines/'.$line,[
            'counted_quantity'=>'3','lot_inputs'=>['verified'=>true,'expected_last_movement_ulid'=>$after['last_movement_ulid'],'entries'=>$entries],
        ])->assertOk();
        $this->postJson('/api/inventory/stock-takes/'.$second.'/post')->assertOk()->assertJsonPath('lines.0.variance_quantity','-2.000000');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','3.000000');
        $this->assertSame('30.0000',(string) $balance->fresh()->stock_value);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_activated_purchase_revisions_preserve_lot_identity_and_value_corrections(): void
    {
        $this->signInOwner('lot-purchase-revision')->assertOk();
        $this->purchaseClearing();
        config(['inventory.lot_activation_enabled'=>true]);
        $product = $this->product();
        $context = app(TenantContext::class);
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty receipt baseline','lots'=>[]],$this->idem('rev-purchase-active'))->assertOk();
        $supplier = $this->postJson('/api/suppliers',['code'=>'LOT-REV-SUP','name'=>'Revision Supplier'])->assertCreated()->json('ulid');
        $expiry = now()->addDays(60)->toDateString();
        [$purchase] = $this->purchase($product,$supplier,'ORIGINAL',$expiry,'5');
        $original = StockMovement::query()->where('reference_ulid',$purchase)->sole();
        $originalEvidence = $original->lot_allocations;
        $after = ['product_ulid'=>$product->ulid,'unit_ulid'=>$product->baseUnit->ulid,'quantity'=>'5',
            'unit_cost'=>'10','batch_number'=>'CORRECTED','expiry_date'=>$expiry];
        $this->patchJson('/api/purchases/'.$purchase.'/amend',[
            'revision_reason'=>'Correct batch label','lines'=>[$after],
        ],$this->idem('purchase-missing-verification'))->assertStatus(422)->assertJsonPath('error.key','LOT_REVISION_CONFIRMATION_REQUIRED');
        $amend = fn (string $key,array $line) => $this->patchJson('/api/purchases/'.$purchase.'/amend',[
            'revision_reason'=>'Verified physical purchase correction','lot_revision_verified'=>true,'lines'=>[$line],
        ],$this->idem($key));
        $amend('purchase-reclass',$after)->assertOk()->assertJsonPath('revision_number',1);
        $amend('purchase-reclass',$after)->assertOk()->assertJsonPath('revision_number',1);
        $movement = StockMovement::query()->where('reference_ulid',$purchase)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string) $movement->quantity);
        $this->assertSame('0.0000',(string) $movement->total_cost);
        $this->assertCount(2,$movement->lot_allocations['entries']);
        $this->assertSame($originalEvidence,$original->fresh()->lot_allocations);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','5.000000')->assertJsonPath('lots.0.batch_number','CORRECTED');
        $balance = StockBalance::query()->where('product_id',$product->id)->sole();
        $this->assertSame('50.0000',(string) $balance->stock_value);
        $after['quantity']='6'; $after['unit_cost']='12';
        $amend('purchase-quantity',$after)->assertOk()->assertJsonPath('revision_number',2);
        $this->assertSame('72.0000',(string) $balance->fresh()->stock_value);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','6.000000')->assertJsonPath('lots.0.quantity','6.000000');
        $after['unit_cost']='13';
        $amend('purchase-value',$after)->assertOk()->assertJsonPath('revision_number',3);
        $costCorrection = StockMovement::query()->where('reference_ulid',$purchase)->where('movement_type',StockMovementType::PurchaseAmendment->value)
            ->where('quantity','0')->sole();
        $this->assertSame('6.0000',(string) $costCorrection->total_cost);
        $this->assertSame([],$costCorrection->lot_allocations['entries']);
        $this->assertSame('78.0000',(string) $balance->fresh()->stock_value);
        $this->sale($product,'1','revision-downstream-sale');
        $after['batch_number']='UNSAFE';
        $amend('purchase-downstream',$after)->assertStatus(409)->assertJsonPath('error.key','PURCHASE_AMENDMENT_STOCK_ALREADY_MOVED');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','5.000000')->assertJsonPath('lots.0.batch_number','CORRECTED');
        $this->assertSame($originalEvidence,$original->fresh()->lot_allocations);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_activated_adjustment_revisions_use_effective_signed_lots_and_restore_original_withdrawal(): void
    {
        $this->signInOwner('lot-adjustment-revision')->assertOk();
        config(['inventory.lot_activation_enabled'=>true]);
        $product = $this->product();
        $context = app(TenantContext::class);
        $route = '/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('adjustment-revision-active'))->assertOk();
        $expiry=now()->addDays(60)->toDateString();
        $opening=$this->postJson('/api/inventory/opening-balances',['warehouse_ulid'=>$context->warehouse()->ulid])->assertCreated()->json('ulid');
        $this->postJson('/api/inventory/opening-balances/'.$opening.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'8','unit_cost'=>'10','lot_inputs'=>['verified'=>true,'entries'=>[
                ['batch_number'=>'A','expiry_date'=>$expiry,'quantity'=>'3'],['batch_number'=>'B','expiry_date'=>$expiry,'quantity'=>'5'],
            ]],
        ])->assertCreated();
        $this->postJson('/api/inventory/opening-balances/'.$opening.'/post')->assertOk();
        $lots=collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $type=AccountType::query()->forTenant($context->tenantId())->firstOrFail();
        $inventory=Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-REV-INV','name'=>'Revision Inventory',
            'account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        $offset=Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-REV-OFF','name'=>'Revision Offset',
            'account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        BusinessSetting::query()->forTenant($context->tenantId())->update(['inventory_account_id'=>$inventory->id]);
        $adjustment=$this->postJson('/api/inventory/adjustments',['account_ulid'=>$offset->ulid])->assertCreated()->json('ulid');
        $this->postJson('/api/inventory/adjustments/'.$adjustment.'/lines',[
            'product_ulid'=>$product->ulid,'qty_minus'=>'3',
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'3']]],
        ])->assertCreated();
        $this->postJson('/api/inventory/adjustments/'.$adjustment.'/post')->assertOk();
        $original=StockMovement::query()->where('reference_ulid',$adjustment)->sole();
        $originalEvidence=$original->lot_allocations;
        $line=['product_ulid'=>$product->ulid,'qty_minus'=>'2'];
        $amend=fn (string $key,array $row)=>$this->patchJson('/api/inventory/adjustments/'.$adjustment.'/amend',[
            'revision_reason'=>'Verified adjustment revision','account_ulid'=>$offset->ulid,
            'adjustment_date'=>now()->toDateString(),'lines'=>[$row],
        ],$this->idem($key));
        $amend('adjustment-missing-selection',$line)->assertStatus(422)->assertJsonPath('error.key','LOT_SELECTION_REQUIRED');
        $line['lot_inputs']=['verified'=>true,'entries'=>[['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'2']]];
        $amend('adjustment-restore',$line)->assertOk()->assertJsonPath('revision_number',1)
            ->assertJsonPath('lines.0.lot_inputs.entries.0.quantity','2.000000');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','6.000000');
        $this->assertSame('1.000000',(string) ProductBatch::query()->where('batch_number','A')->sole()->quantity);
        $line['lot_inputs']=['verified'=>true,'entries'=>[['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'2']]];
        $amend('adjustment-reclass',$line)->assertOk()->assertJsonPath('revision_number',2);
        $amend('adjustment-reclass',$line)->assertOk()->assertJsonPath('revision_number',2);
        $reclassified=StockMovement::query()->where('reference_ulid',$adjustment)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string) $reclassified->quantity);
        $this->assertSame('0.0000',(string) $reclassified->total_cost);
        $this->assertCount(2,$reclassified->lot_allocations['entries']);
        $this->assertSame('3.000000',(string) ProductBatch::query()->where('batch_number','A')->sole()->quantity);
        $this->assertSame('3.000000',(string) ProductBatch::query()->where('batch_number','B')->sole()->quantity);
        $balance=StockBalance::query()->where('product_id',$product->id)->sole();
        $this->assertSame('60.0000',(string) $balance->stock_value);
        // No lot re-selection required for the unchanged effective quantity.
        unset($line['lot_inputs']);
        $line['notes']='Remark only';
        $amend('adjustment-remarks',$line)->assertOk()->assertJsonPath('revision_number',3);
        $this->assertSame(3,StockMovement::query()->where('reference_ulid',$adjustment)->count());
        $this->assertSame($originalEvidence,$original->fresh()->lot_allocations);
        $this->assertSame('60.0000',(string) $balance->fresh()->stock_value);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_activated_sale_revisions_restore_original_lots_and_require_verified_effective_selection(): void
    {
        $this->signInOwner('lot-sale-revision')->assertOk();
        $this->purchaseClearing();
        config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product();
        $route='/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty before sale','lots'=>[]],$this->idem('sale-revision-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'REV-SALE-SUP','name'=>'Sale Revision Supplier'])->assertCreated()->json('ulid');
        $this->purchase($product,$supplier,'A',now()->addDays(10)->toDateString(),'3');
        $this->purchase($product,$supplier,'B',now()->addDays(20)->toDateString(),'5');
        $this->purchase($product,$supplier,'EXPIRED',now()->subDay()->toDateString(),'1');
        $lots=collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $sale=$this->sale($product,'4','amendable-lot-sale');
        $original=StockMovement::query()->where('reference_ulid',$sale)->sole();
        $originalEvidence=$original->lot_allocations;
        $options=$this->getJson('/api/sales/'.$sale.'/revision-lots')->assertOk()->assertJsonPath('data.0.quantity','4.000000');
        $this->assertNoInternalIds($options->json());
        $before=collect($options->json('data.0.lot_inputs.entries'))->keyBy('lot_ulid');
        $this->assertSame('3.000000',$before[$lots['A']['ulid']]['quantity']);
        $this->assertSame('1.000000',$before[$lots['B']['ulid']]['quantity']);
        $item=['product_ulid'=>$product->ulid,'unit_ulid'=>$product->baseUnit->ulid,'quantity'=>'2'];
        $amend=fn (string $key,array $row,?array $entries)=>$this->patchJson('/api/sales/'.$sale.'/amend',[
            'revision_reason'=>'Verified corrected sale','items'=>[$row],
            ...($entries===null?[]:['lot_revision_inputs'=>[['product_ulid'=>$product->ulid,'lot_inputs'=>['verified'=>true,'entries'=>$entries]]]]),
        ],$this->idem($key));
        $amend('sale-lot-missing',$item,null)->assertStatus(422)->assertJsonPath('error.key','LOT_SELECTION_REQUIRED');
        $amend('sale-lot-expired',$item,[['lot_ulid'=>$lots['EXPIRED']['ulid'],'quantity'=>'1'],['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'1']])
            ->assertStatus(422)->assertJsonPath('error.key','LOT_NOT_AVAILABLE');
        $amend('sale-lot-restore',$item,[['lot_ulid'=>$lots['A']['ulid'],'quantity'=>'1'],['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'1']])
            ->assertOk()->assertJsonPath('revision_number',1);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','7.000000');
        $this->assertSame('2.000000',(string) ProductBatch::query()->where('batch_number','A')->sole()->quantity);
        $this->assertSame('4.000000',(string) ProductBatch::query()->where('batch_number','B')->sole()->quantity);
        $amend('sale-lot-reclass',$item,[['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'2']])->assertOk()->assertJsonPath('revision_number',2);
        $amend('sale-lot-reclass',$item,[['lot_ulid'=>$lots['B']['ulid'],'quantity'=>'2']])->assertOk()->assertJsonPath('revision_number',2);
        $movement=StockMovement::query()->where('reference_ulid',$sale)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string) $movement->quantity);
        $this->assertSame('0.0000',(string) $movement->total_cost);
        $this->assertCount(2,$movement->lot_allocations['entries']);
        $this->assertSame('3.000000',(string) ProductBatch::query()->where('batch_number','A')->sole()->quantity);
        $this->assertSame('3.000000',(string) ProductBatch::query()->where('batch_number','B')->sole()->quantity);
        $this->assertSame($originalEvidence,$original->fresh()->lot_allocations);
        $balance=StockBalance::query()->where('product_id',$product->id)->sole();
        $this->assertSame('70.0000',(string) $balance->stock_value);
        $this->getJson('/api/sales/'.$sale.'/revision-lots')->assertOk()
            ->assertJsonPath('data.0.lot_inputs.entries.0.lot_ulid',$lots['B']['ulid'])
            ->assertJsonPath('data.0.lot_inputs.entries.0.quantity','2.000000');
        $amend('sale-lot-unchanged',$item,null)->assertOk()->assertJsonPath('revision_number',3);
        $this->assertSame(3,StockMovement::query()->where('reference_ulid',$sale)->count());
        $this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('amended-sale-link-return'))->assertStatus(409);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_linked_sale_return_revision_reconciles_actual_source_caps_and_effective_quantities(): void
    {
        $this->signInOwner('lot-return-revision-sale')->assertOk();
        $this->purchaseClearing(); config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product(); $route='/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('sale-return-revision-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'RETURN-REV-SUP','name'=>'Return Revision Supplier'])->assertCreated()->json('ulid');
        $this->purchase($product,$supplier,'A',now()->addDays(10)->toDateString(),'3');
        $this->purchase($product,$supplier,'B',now()->addDays(20)->toDateString(),'5');
        $lots=collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $sale=$this->sale($product,'6','return-revision-original-sale');
        $source=$this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $sourceMovement=StockMovement::query()->where('reference_ulid',$sale)->sole();
        $first=$this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('return-revision-first'))->assertCreated()->json('ulid');
        $second=$this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('return-revision-second'))->assertCreated()->json('ulid');
        $lotInput=fn(array $entries)=>['verified'=>true,'entries'=>$entries];
        $a=fn(string $qty)=>['lot_ulid'=>$lots['A']['ulid'],'quantity'=>$qty];
        $b=fn(string $qty)=>['lot_ulid'=>$lots['B']['ulid'],'quantity'=>$qty];
        $this->postJson('/api/sales-returns/'.$first.'/lines',['sale_item_ulid'=>$source,'quantity'=>'2','lot_inputs'=>$lotInput([$a('1'),$b('1')])])->assertCreated();
        $this->postJson('/api/sales-returns/'.$first.'/post')->assertOk();
        $this->postJson('/api/sales-returns/'.$second.'/lines',['sale_item_ulid'=>$source,'quantity'=>'1','lot_inputs'=>$lotInput([$a('1')])])->assertCreated();
        $this->postJson('/api/sales-returns/'.$second.'/post')->assertOk();
        $original=StockMovement::query()->where('reference_ulid',$first)->sole();
        $evidence=$original->lot_allocations;
        $amend=fn(string $key,array $lines)=>$this->patchJson('/api/sales-returns/'.$first.'/amend',[
            'revision_reason'=>'Verify actual returned lots','lines'=>$lines,
        ],$this->idem($key));
        $line=['sale_item_ulid'=>$source,'quantity'=>'1'];
        $amend('return-revision-missing',[$line])->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_SELECTION_REQUIRED');
        $amend('return-revision-duplicate',[$line,$line])->assertStatus(422);
        $amend('return-revision-cap',[['sale_item_ulid'=>$source,'quantity'=>'3','lot_inputs'=>$lotInput([$a('3')])]])
            ->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_EXCEEDS_SOURCE');
        $amend('return-revision-decrease',[[...$line,'lot_inputs'=>$lotInput([$b('1')])]])
            ->assertOk()->assertJsonPath('revision_number',1)->assertJsonPath('lines.0.lot_inputs.entries.0.quantity','1.000000');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','4.000000');
        $this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->assertJsonPath('data.0.remaining_returnable_quantity','4.000000');
        $amend('return-revision-reclass',[[...$line,'lot_inputs'=>$lotInput([$a('1')])]])->assertOk()->assertJsonPath('revision_number',2);
        $amend('return-revision-reclass',[[...$line,'lot_inputs'=>$lotInput([$a('1')])]])->assertOk()->assertJsonPath('revision_number',2);
        $zero=StockMovement::query()->where('reference_ulid',$first)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string)$zero->quantity);
        $this->assertCount(2,$zero->lot_allocations['entries']);
        foreach ($zero->lot_allocations['entries'] as $entry) $this->assertSame($sourceMovement->ulid,$entry['source_movement_ulid']);
        $this->assertSame($evidence,$original->fresh()->lot_allocations);
        $remaining=$this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data.0.returnable_lots');
        $this->assertSame('1.000000',collect($remaining)->firstWhere('batch_number','A')['quantity']);
        $this->assertSame('3.000000',collect($remaining)->firstWhere('batch_number','B')['quantity']);
        $third=$this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('return-revision-cap-reused'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$third.'/lines',['sale_item_ulid'=>$source,'quantity'=>'4','lot_inputs'=>$lotInput([$a('1'),$b('3')])])->assertCreated();
        $this->postJson('/api/sales-returns/'.$third.'/post')->assertOk();
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','8.000000');
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_purchase_return_revision_restores_exact_source_and_general_returns_have_no_fabricated_source(): void
    {
        $this->signInOwner('lot-return-revision-purchase')->assertOk();
        $this->purchaseClearing(); config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product(); $context=app(TenantContext::class); $warehouse=$context->warehouse()->ulid;
        $route='/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('purchase-return-revision-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'PUR-RET-REV','name'=>'Purchase Return Revision Supplier'])->assertCreated()->json('ulid');
        $expiry=now()->addDays(40)->toDateString();
        [$purchase,$source]=$this->purchase($product,$supplier,'A',$expiry,'5');
        $this->purchase($product,$supplier,'B',$expiry,'5');
        $lots=collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $input=fn(string $batch,string $qty)=>['verified'=>true,'entries'=>[['lot_ulid'=>$lots[$batch]['ulid'],'quantity'=>$qty]]];
        $linked=$this->postJson('/api/purchase-returns',['purchase_ulid'=>$purchase,'warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$linked.'/lines',['purchase_line_ulid'=>$source,'quantity'=>'3'])->assertCreated();
        $this->postJson('/api/purchase-returns/'.$linked.'/post')->assertOk();
        $original=StockMovement::query()->where('reference_ulid',$linked)->sole();
        $sourceMovement=StockMovement::query()->where('reference_ulid',$purchase)->sole();
        $amend=fn(string $document,string $key,?string $invoice,array $line)=>$this->patchJson('/api/purchase-returns/'.$document.'/amend',[
            'revision_reason'=>'Physically verified return correction','purchase_ulid'=>$invoice,'supplier_ulid'=>$supplier,
            'warehouse_ulid'=>$warehouse,'return_date'=>now()->toDateString(),'lines'=>[$line],
        ],$this->idem($key));
        $line=['purchase_line_ulid'=>$source,'quantity'=>'2','lot_inputs'=>$input('A','2')];
        $amend($linked,'purchase-return-missing-selection',$purchase,['purchase_line_ulid'=>$source,'quantity'=>'2'])
            ->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_SELECTION_REQUIRED');
        $amend($linked,'purchase-return-wrong-source',$purchase,[...$line,'lot_inputs'=>$input('B','2')])
            ->assertStatus(422)->assertJsonPath('error.key','LOT_RETURN_EXCEEDS_SOURCE');
        $amend($linked,'purchase-return-restore',$purchase,$line)->assertOk()->assertJsonPath('revision_number',1);
        $movement=StockMovement::query()->where('reference_ulid',$linked)->where('movement_type',StockMovementType::PurchaseReturnAmendment->value)->sole();
        $this->assertSame('1.000000',(string)$movement->quantity);
        $this->assertSame($sourceMovement->ulid,$movement->lot_allocations['entries'][0]['source_movement_ulid']);
        $this->assertSame('-3.000000',(string)$original->fresh()->quantity);
        $remaining=$this->getJson('/api/purchases/'.$purchase.'/returnable-lines')->assertOk()->json('data.0.returnable_lots');
        $this->assertSame('3.000000',$remaining[0]['quantity']);
        $another=$this->postJson('/api/purchase-returns',['purchase_ulid'=>$purchase,'warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$another.'/lines',['purchase_line_ulid'=>$source,'quantity'=>'3'])->assertCreated();
        $this->postJson('/api/purchase-returns/'.$another.'/post')->assertOk();

        $general=$this->postJson('/api/purchase-returns',['supplier_ulid'=>$supplier,'warehouse_ulid'=>$warehouse])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$general.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'2','unit_cost'=>'10','lot_inputs'=>$input('B','2'),
        ])->assertCreated();
        $this->postJson('/api/purchase-returns/'.$general.'/post')->assertOk();
        $amend($general,'general-purchase-restore',null,['product_ulid'=>$product->ulid,'quantity'=>'1','unit_cost'=>'10','lot_inputs'=>$input('B','1')])
            ->assertOk()->assertJsonPath('revision_number',1);
        $generalMovement=StockMovement::query()->where('reference_ulid',$general)->where('movement_type',StockMovementType::PurchaseReturnAmendment->value)->sole();
        $this->assertTrue($generalMovement->lot_allocations['entries'][0]['general_return']);
        $this->assertArrayNotHasKey('source_movement_ulid',$generalMovement->lot_allocations['entries'][0]);

        $type=AccountType::query()->forTenant($context->tenantId())->firstOrFail();
        $account=Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'LOT-RET-REV-CASH','name'=>'Revision Settlement',
            'account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId()]);
        $saleReturn=$this->postJson('/api/sales-returns',['account_ulid'=>$account->ulid],$this->idem('general-sale-return-revision'))->assertCreated()->json('ulid');
        $receipt=fn(string $batch,string $qty)=>['batch_number'=>$batch,'expiry_date'=>$expiry,'quantity'=>$qty];
        $this->postJson('/api/sales-returns/'.$saleReturn.'/lines',[
            'product_ulid'=>$product->ulid,'quantity'=>'2','unit_price'=>'10','lot_inputs'=>['verified'=>true,'entries'=>[$receipt('C','2')]],
        ])->assertCreated();
        $this->postJson('/api/sales-returns/'.$saleReturn.'/post')->assertOk();
        $this->patchJson('/api/sales-returns/'.$saleReturn.'/amend',[
            'revision_reason'=>'Correct physically returned identity','lines'=>[['product_ulid'=>$product->ulid,'quantity'=>'2','unit_price'=>'10',
                'lot_inputs'=>['verified'=>true,'entries'=>[$receipt('C','1'),$receipt('D','1')]]]],
        ],$this->idem('general-sale-return-reclass'))->assertOk()->assertJsonPath('revision_number',1);
        $zero=StockMovement::query()->where('reference_ulid',$saleReturn)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string)$zero->quantity);
        foreach ($zero->lot_allocations['entries'] as $entry) {
            $this->assertTrue($entry['general_return']);$this->assertArrayNotHasKey('source_movement_ulid',$entry);
        }
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','6.000000');
        $physical=collect($this->getJson($route)->assertOk()->json('lots'))->keyBy('batch_number');
        $amend($general,'general-purchase-reclass',null,['product_ulid'=>$product->ulid,'quantity'=>'1','unit_cost'=>'10',
            'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$physical['D']['ulid'],'quantity'=>'1']]]],
        )->assertOk()->assertJsonPath('revision_number',2);
        $reclass=StockMovement::query()->where('reference_ulid',$general)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertSame('0.000000',(string)$reclass->quantity);
        $this->assertSame('0.000000',(string) ProductBatch::query()->where('batch_number','D')->sole()->quantity);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_source_only_return_revision_reattributes_same_lot_without_transient_negative_stock(): void
    {
        $this->signInOwner('lot-return-source-only')->assertOk();
        $this->purchaseClearing(); config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product(); $route='/api/inventory/products/'.$product->ulid.'/lots';
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('source-only-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'SOURCE-ONLY-SUP','name'=>'Source Only Supplier'])->assertCreated()->json('ulid');
        $this->purchase($product,$supplier,'ONE',now()->addDays(20)->toDateString(),'2');
        $lot=$this->getJson($route)->assertOk()->json('lots.0.ulid');
        // Distinct original lines sell the same physical lot.
        $sale=$this->postJson('/api/sales',['items'=>[
            ['product_ulid'=>$product->ulid,'quantity'=>'1','lot_fefo_confirmed'=>true],
            ['product_ulid'=>$product->ulid,'quantity'=>'1','lot_fefo_confirmed'=>true],
        ]],$this->idem('source-only-original'))->assertCreated()->json('ulid');
        $sources=$this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->assertJsonCount(2,'data')->json('data');
        $first=$sources[0]['sale_item_ulid']; $second=$sources[1]['sale_item_ulid'];
        $return=$this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('source-only-return'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/lines',['sale_item_ulid'=>$first,'quantity'=>'1'])->assertCreated();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $this->sale($product,'1','source-only-consumed');
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','0.000000');
        $this->patchJson('/api/sales-returns/'.$return.'/amend',[
            'revision_reason'=>'Correct source line only','lines'=>[['sale_item_ulid'=>$second,'quantity'=>'1',
                'lot_inputs'=>['verified'=>true,'entries'=>[['lot_ulid'=>$lot,'quantity'=>'1']]]]],
        ],$this->idem('source-only-reattribute'))->assertOk();
        $movement=StockMovement::query()->where('reference_ulid',$return)->where('movement_type',StockMovementType::LotReclassification->value)->sole();
        $this->assertCount(2,$movement->lot_allocations['entries']);
        $this->assertSame($lot,$movement->lot_allocations['entries'][0]['lot_ulid']);
        $this->assertSame($lot,$movement->lot_allocations['entries'][1]['lot_ulid']);
        $this->assertNotSame($movement->lot_allocations['entries'][0]['source_movement_ulid'],$movement->lot_allocations['entries'][1]['source_movement_ulid']);
        $this->getJson($route)->assertOk()->assertJsonPath('quantity','0.000000');
        $remaining=collect($this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data'))->keyBy('sale_item_ulid');
        $this->assertSame('1.000000',$remaining[$first]['remaining_returnable_quantity']);
        $this->assertSame('0.000000',$remaining[$second]['remaining_returnable_quantity']);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_lot_projection_repair_replays_exact_evidence_without_touching_aggregate_or_finance(): void
    {
        $this->signInOwner('lot-audit-repair')->assertOk();
        $this->purchaseClearing(); config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product(); $route='/api/inventory/products/'.$product->ulid.'/lots';
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','not_active');
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('audit-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'AUDIT-SUP','name'=>'Audit Supplier'])->assertCreated()->json('ulid');
        $expiry=now()->addDays(15)->toDateString();
        $this->purchase($product,$supplier,'A',$expiry,'3');
        $this->purchase($product,$supplier,'B',$expiry,'4');
        $clean=$this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean')->assertJsonPath('ledger_quantity','7.000000');
        $this->assertNoInternalIds($clean->json());
        $a=ProductBatch::query()->where('batch_number','A')->sole(); $b=ProductBatch::query()->where('batch_number','B')->sole();
        // Equal-total drift would evade an aggregate-only check.
        $a->update(['quantity'=>'4']);$b->update(['quantity'=>'3']);
        $drift=$this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','drift')->assertJsonCount(2,'changes');
        $stale=$drift->json('fingerprint');
        $this->purchase($product,$supplier,'A',$expiry,'1');
        $this->postJson($route.'/repair',['expected_fingerprint'=>$stale,'reason'=>'Rebuild stale projection'])->assertStatus(409)->assertJsonPath('error.key','LOT_AUDIT_STALE');
        $this->assertSame('5.000000',(string)$a->fresh()->quantity);
        // Missing row can be recreated from exact immutable public ID and identity.
        $missingUlid=$b->ulid;
        \Illuminate\Support\Facades\DB::table('product_batches')->where('id',$b->id)->delete();
        $fresh=$this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','drift')->assertJsonCount(2,'changes');
        $this->assertNull(collect($fresh->json('changes'))->firstWhere('lot_ulid',$missingUlid)['current_quantity']);
        $balance=StockBalance::query()->where('product_id',$product->id)->sole();
        $stock=$balance->getRawOriginal();
        $movements=StockMovement::query()->where('product_id',$product->id)->orderBy('id')->get()->map(fn($row)=>$row->getRawOriginal())->all();
        $journals=JournalEntry::query()->count();
        config(['inventory.lot_activation_enabled'=>false]);
        $this->postJson($route.'/repair',['expected_fingerprint'=>$fresh->json('fingerprint'),'reason'=>'Verified evidence projection rebuild'])
            ->assertOk()->assertJsonPath('status','clean')->assertJsonPath('corrected_lots',2);
        $this->assertSame('4.000000',(string)$a->fresh()->quantity);
        $restored=ProductBatch::query()->where('ulid',$missingUlid)->sole();
        $this->assertSame('4.000000',(string)$restored->quantity);
        $this->assertSame('B',$restored->batch_number);
        $this->assertSame($stock,$balance->fresh()->getRawOriginal());
        $this->assertSame($movements,StockMovement::query()->where('product_id',$product->id)->orderBy('id')->get()->map(fn($row)=>$row->getRawOriginal())->all());
        $this->assertSame($journals,JournalEntry::query()->count());
        $this->assertDatabaseHas('audit_logs',['event'=>'INVENTORY_LOT_PROJECTION_REPAIRED','resource_ulid'=>$product->ulid]);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
        // Tenant-wide legacy recalc cannot revalue an activated position from
        // rounded average cost. Its own historical valuation stays separate.
        $balance->fresh()->update(['stock_value'=>'80.0001']);
        $this->postJson('/api/inventory/stock/recalculate')->assertOk();
        $this->assertSame('80.0001',(string)$balance->fresh()->stock_value);
        $a->update(['quantity'=>'3']);
        $drift=$this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','drift');
        $this->restrictCurrentMembershipWithoutPermission('inventory.adjust');
        $this->getJson($route.'/audit')->assertOk();
        $this->postJson($route.'/repair',['expected_fingerprint'=>$drift->json('fingerprint'),'reason'=>'Unauthorized repair'])->assertForbidden();
        $this->assertSame('3.000000',(string)$a->fresh()->quantity);
    }

    public function test_lot_audit_refuses_missing_activation_aggregate_and_corrupt_source_evidence(): void
    {
        $this->signInOwner('lot-audit-corrupt')->assertOk();
        $this->purchaseClearing(); config(['inventory.lot_activation_enabled'=>true]);
        $product=$this->product(); $route='/api/inventory/products/'.$product->ulid.'/lots';
        $context=app(TenantContext::class);
        $this->postJson($route.'/activate',['expected_last_movement_ulid'=>null,'physical_count_verified'=>true,
            'reason'=>'Verified empty baseline','lots'=>[]],$this->idem('audit-corrupt-active'))->assertOk();
        $supplier=$this->postJson('/api/suppliers',['code'=>'AUDIT-CORRUPT','name'=>'Audit Corrupt Supplier'])->assertCreated()->json('ulid');
        $this->purchase($product,$supplier,'AUDIT',now()->addDays(20)->toDateString(),'3');
        $sale=$this->sale($product,'1','audit-sale');
        $otherSale=$this->sale($product,'1','audit-other-sale');
        $source=$this->getJson('/api/sales/'.$sale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $return=$this->postJson('/api/sales-returns',['sale_ulid'=>$sale],$this->idem('audit-return'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/lines',['sale_item_ulid'=>$source,'quantity'=>'1'])->assertCreated();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk();
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
        $balance=StockBalance::query()->where('product_id',$product->id)->sole();
        $marker=$balance->lot_activation_movement_id; $balance->update(['lot_activation_movement_id'=>null]);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_AGGREGATE_RECONCILIATION_REQUIRED');
        $this->getJson($route)->assertStatus(409);
        try {
            app(PostStockMovementAction::class)->execute(['warehouse'=>$context->warehouse(),'product'=>$product,'movement_type'=>StockMovementType::AdjustmentIn,
                'quantity'=>'1','unit_cost'=>'10','reference_type'=>'invalid_orphan_fixture']);
            $this->fail('Missing activation marker must not allow a legacy stock movement.');
        } catch (\App\Exceptions\ApiException $error) {
            $this->assertSame('LOT_AGGREGATE_RECONCILIATION_REQUIRED',$error->errorKey);
        }
        $balance->update(['lot_activation_movement_id'=>$marker]);$balance->update(['quantity'=>'8']);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_AGGREGATE_RECONCILIATION_REQUIRED');
        $balance->update(['quantity'=>'2']);
        $orphan=ProductBatch::query()->create(['tenant_id'=>$context->tenantId(),'branch_id'=>$context->branchId(),'warehouse_id'=>$context->warehouseId(),
            'product_id'=>$product->id,'batch_number'=>'ORPHAN','expiry_date'=>now()->toDateString(),'quantity'=>'0']);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_LEDGER_INVALID');
        $orphan->delete();
        $movement=StockMovement::query()->where('reference_ulid',$return)->sole();
        $original=$movement->lot_allocations;
        // Deliberate corruption ONLY in disposable PostgreSQL test fixtures.
        $db=\Illuminate\Support\Facades\DB::table('stock_movements')->where('id',$movement->id);
        $otherMovement=StockMovement::query()->where('reference_ulid',$otherSale)->sole();
        $wrong=$original;$wrong['entries'][0]['source_movement_ulid']=$otherMovement->ulid;
        $db->update(['lot_allocations'=>json_encode($wrong)]);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_LEDGER_INVALID');
        $bad=$original;$bad['entries'][0]['source_movement_ulid']=(string)\Illuminate\Support\Str::ulid();
        $db->update(['lot_allocations'=>json_encode($bad)]);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_LEDGER_INVALID');
        $db->update(['lot_allocations'=>null]);
        $this->getJson($route.'/audit')->assertStatus(409)->assertJsonPath('error.key','LOT_LEDGER_INVALID');
        $db->update(['lot_allocations'=>json_encode($original)]);
        $this->getJson($route.'/audit')->assertOk()->assertJsonPath('status','clean');
    }

    public function test_lot_audit_uses_same_postgresql_tenant_advisory_lock_as_stock_posting(): void
    {
        $this->signInOwner('lot-audit-lock')->assertOk();
        $product=$this->product();
        $tenant=app(TenantContext::class)->tenantId();
        $key='bluepos:stock:tenant:'.$tenant;
        config(['database.connections.lot_audit_probe'=>config('database.connections.pgsql')]);
        $probe=\Illuminate\Support\Facades\DB::connection('lot_audit_probe');
        try {
            $this->assertTrue((bool)$probe->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?,0)) AS acquired',[$key])->acquired);
            $probe->selectOne('SELECT pg_advisory_unlock(hashtextextended(?,0))',[$key]);
            $this->getJson('/api/inventory/products/'.$product->ulid.'/lots/audit')->assertOk()->assertJsonPath('status','not_active');
            // DatabaseTransactions holds the audit's xact lock until test rollback.
            $this->assertFalse((bool)$probe->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?,0)) AS acquired',[$key])->acquired);
        } finally {
            $probe->disconnect();
            \Illuminate\Support\Facades\DB::purge('lot_audit_probe');
        }
    }

    private function product(): Product
    {
        $unit = collect($this->getJson('/api/units')->assertOk()->json())->firstWhere('code','PCS')['ulid'];
        $ulid = $this->postJson('/api/products', [
            'name'=>'Tracked Stock','base_unit_ulid'=>$unit,'track_batch'=>true,'track_expiry'=>true,
            'prices'=>[['price_type'=>'retail','amount'=>'25.0000']],
        ])->assertCreated()->json('ulid');
        return Product::query()->forTenant(app(TenantContext::class)->tenantId())->where('ulid',$ulid)->firstOrFail();
    }

    private function purchase(Product $product, string $supplier, string $batch, string $expiry, string $qty): array
    {
        $purchase = $this->postJson('/api/purchases', [
            'supplier_ulid'=>$supplier,'warehouse_ulid'=>app(TenantContext::class)->warehouse()->ulid,
        ])->assertCreated()->json('ulid');
        $line = $this->postJson('/api/purchases/'.$purchase.'/lines', [
            'product_ulid'=>$product->ulid,'unit_ulid'=>$product->baseUnit->ulid,'quantity'=>$qty,'unit_cost'=>'10.0000',
            'batch_number'=>$batch,'expiry_date'=>$expiry,
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/purchases/'.$purchase.'/post')->assertOk();
        return [$purchase, $line];
    }

    private function sale(Product $product, string $qty, string $key, array $selection = []): string
    {
        return $this->postJson('/api/sales', ['items'=>[['product_ulid'=>$product->ulid,
            'quantity'=>$qty,'lot_selection'=>$selection,'lot_fefo_confirmed'=>$selection===[]]]], $this->idem($key))->assertCreated()->json('ulid');
    }

    private function idem(string $key): array
    {
        return ['Idempotency-Key'=>'lot-'.$key];
    }

    private function purchaseClearing(): void
    {
        $context = app(TenantContext::class);
        $type = AccountType::query()->forTenant($context->tenantId())->where('code','0060')->firstOrFail();
        $clearing = Account::query()->firstOrCreate(['tenant_id'=>$context->tenantId(),'code'=>'PUR-CLEAR'],[
            'name'=>'Purchase Clearing','account_type_id'=>$type->id,'is_active'=>true,'created_by'=>$context->userId(),
        ]);
        BusinessSetting::query()->forTenant($context->tenantId())->update(['purchase_clearing_account_id'=>$clearing->id]);
    }
}
