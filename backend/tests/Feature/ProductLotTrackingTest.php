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

        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('lot-other')->assertOk();
        $this->getJson($route)->assertNotFound();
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
