<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockBalance;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\BusinessSetting;
use App\Models\Warehouse;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StockActivityBetweenDatesReportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_stock_activity_reconciles_signed_movements_and_warehouse_scope(): void
    {
        $owner = $this->signInOwner('stock-activity-a')->assertOk();
        $context = app(TenantContext::class);
        $product = $this->product('Activity Sample Product');
        $this->movement($product, $context->warehouseId(), '2026-09-30 12:00:00', '10.000000', StockMovementType::OpeningBalance);
        $this->movement($product, $context->warehouseId(), '2026-10-01 12:00:00', '5.000000', StockMovementType::Purchase);
        $this->movement($product, $context->warehouseId(), '2026-10-02 12:00:00', '-1.000000', StockMovementType::PurchaseReturn);
        $this->movement($product, $context->warehouseId(), '2026-10-03 12:00:00', '-4.000000', StockMovementType::Sale);
        $this->movement($product, $context->warehouseId(), '2026-10-04 12:00:00', '2.000000', StockMovementType::SaleReturn);
        $this->movement($product, $context->warehouseId(), '2026-10-05 12:00:00', '-3.000000', StockMovementType::AdjustmentOut);

        $other = Warehouse::query()->create([
            'tenant_id' => $context->tenantId(), 'branch_id' => $context->branchId(),
            'code' => 'ACTIVITY-OTHER', 'name' => 'Other Activity Warehouse',
            'status' => 'active', 'is_default' => false,
        ]);
        $this->movement($product, $other->id, '2026-10-06 12:00:00', '100.000000', StockMovementType::Purchase);

        $result = $this->getJson('/api/reports/products/stock-activity?from_date=2026-10-01&to_date=2026-10-31&q=Activity%20Sample')
            ->assertOk()->assertJsonPath('meta.warehouse.ulid', $owner->json('warehouse.ulid'))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.product.ulid', $product->ulid)
            ->assertJsonPath('data.0.opening', '10.000000')
            ->assertJsonPath('data.0.purchases', '5.000000')
            ->assertJsonPath('data.0.purchase_returns', '1.000000')
            ->assertJsonPath('data.0.sales', '4.000000')
            ->assertJsonPath('data.0.sale_returns', '2.000000')
            ->assertJsonPath('data.0.other_movements', '-3.000000')
            ->assertJsonPath('data.0.closing', '9.000000')
            ->assertJsonPath('data.0.purchase_cost', '5.0000')
            ->assertJsonPath('data.0.purchase_return_cost', '-1.0000')
            ->assertJsonPath('data.0.sale_cost', '-4.0000')
            ->assertJsonPath('data.0.sale_return_cost', '2.0000')
            ->assertJsonPath('data.0.closing_cost', '9.0000')
            ->assertJsonPath('meta.totals.closing', '9.000000')
            ->assertJsonPath('meta.category_totals.0.category', 'Unassigned')
            ->assertJsonPath('meta.category_totals.0.products', 1)
            ->assertJsonPath('meta.category_totals.0.opening', '10.000000')
            ->assertJsonPath('meta.category_totals.0.purchases', '5.000000')
            ->assertJsonPath('meta.category_totals.0.purchase_returns', '1.000000')
            ->assertJsonPath('meta.category_totals.0.sales', '4.000000')
            ->assertJsonPath('meta.category_totals.0.sale_returns', '2.000000')
            ->assertJsonPath('meta.category_totals.0.other_movements', '-3.000000')
            ->assertJsonPath('meta.category_totals.0.closing', '9.000000');
        $this->assertNoInternalIds($result->json());

        $this->getJson('/api/reports/products/stock-activity?from_date=2026-10-31&to_date=2026-10-01')
            ->assertUnprocessable();
    }

    public function test_category_summary_and_grand_totals_cover_all_pages_not_just_first_page(): void
    {
        $this->signInOwner('stock-activity-pages')->assertOk();
        $warehouseId = app(TenantContext::class)->warehouseId();
        $first = $this->product('Activity Page Alpha');
        $second = $this->product('Activity Page Beta');

        $this->movement($first, $warehouseId, '2026-09-30 12:00:00', '5.000000', StockMovementType::OpeningBalance);
        $this->movement($first, $warehouseId, '2026-10-01 12:00:00', '-2.250000', StockMovementType::Sale);
        $this->movement($second, $warehouseId, '2026-09-30 12:00:00', '1.000000', StockMovementType::OpeningBalance);
        $this->movement($second, $warehouseId, '2026-10-02 12:00:00', '3.500000', StockMovementType::Purchase);
        $this->movement($second, $warehouseId, '2026-11-02 12:00:00', '100.000000', StockMovementType::Purchase);

        $base = '/api/reports/products/stock-activity?from_date=2026-10-01&to_date=2026-10-31&q=Activity%20Page&per_page=1';
        foreach ([1, 2] as $number) {
            $response = $this->getJson($base.'&page='.$number)->assertOk()
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('meta.last_page', 2)
                ->assertJsonPath('meta.totals.opening', '6.000000')
                ->assertJsonPath('meta.totals.purchases', '3.500000')
                ->assertJsonPath('meta.totals.sales', '2.250000')
                ->assertJsonPath('meta.totals.closing', '7.250000')
                ->assertJsonPath('meta.category_totals.0.products', 2)
                ->assertJsonPath('meta.category_totals.0.closing', '7.250000');

            $this->assertCount(1, $response->json('data'));
            $this->assertNoInternalIds($response->json());
        }
    }

    public function test_document_view_returns_real_immutable_movements_not_aggregated_document_columns(): void
    {
        $owner = $this->signInOwner('stock-activity-documents')->assertOk();
        $context = app(TenantContext::class);
        $product = $this->product('Document Activity Product');
        $this->movement($product, $context->warehouseId(),
            '2026-10-01 09:00:00', '2.500000', StockMovementType::Purchase);
        $this->movement($product, $context->warehouseId(),
            '2026-10-02 09:00:00', '-1.250000', StockMovementType::Sale);
        $this->movement($product, $context->warehouseId(),
            '2026-11-02 09:00:00', '100.000000', StockMovementType::Purchase);

        $base = '/api/reports/products/stock-activity?view=documents&from_date=2026-10-01&to_date=2026-10-31&q=Document%20Activity&per_page=1';
        $first = $this->getJson($base.'&page=1')->assertOk()
            ->assertJsonPath('meta.view', 'documents')
            ->assertJsonPath('meta.warehouse.ulid', $owner->json('warehouse.ulid'))
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.product.ulid', $product->ulid)
            ->assertJsonPath('data.0.movement_type', 'purchase')
            ->assertJsonPath('data.0.reference_type', 'test')
            ->assertJsonPath('data.0.quantity', '2.500000')
            ->assertJsonPath('data.0.movement_cost', '2.5000');
        $second = $this->getJson($base.'&page=2')->assertOk()
            ->assertJsonPath('data.0.movement_type', 'sale')
            ->assertJsonPath('data.0.quantity', '-1.250000')
            ->assertJsonPath('data.0.movement_cost', '-1.2500');
        $this->assertNotSame($first->json('data.0.movement_ulid'), $second->json('data.0.movement_ulid'));
        $this->assertNoInternalIds($first->json());
        $this->assertNoInternalIds($second->json());

        $this->getJson($base.'&view=invalid')->assertUnprocessable();
    }

    public function test_document_stock_cost_is_hidden_without_inventory_view_permission(): void
    {
        $this->signInOwner('stock-document-cost-guard')->assertOk();
        $product = $this->product('Cost Guard Document Item');
        $this->movement($product, app(TenantContext::class)->warehouseId(),
            '2026-10-07 12:00:00', '-1.250000', StockMovementType::Sale);

        $this->restrictCurrentMembershipWithoutPermission('inventory.view');

        $this->getJson('/api/reports/products/stock-activity?view=documents&from_date=2026-10-01&to_date=2026-10-31&q=Cost%20Guard')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.product.ulid', $product->ulid)
            ->assertJsonPath('data.0.quantity', '-1.250000')
            ->assertJsonPath('data.0.movement_cost', null);

        $this->restrictCurrentMembershipWithoutPermission('reports.inventory');
        $this->getJson('/api/reports/products/stock-activity?view=documents&from_date=2026-10-01&to_date=2026-10-31')
            ->assertForbidden();
    }

    public function test_stock_activity_is_tenant_scoped(): void
    {
        $this->signInOwner('stock-activity-secret')->assertOk();
        $product = $this->product('Secret Activity Stock');
        $this->movement($product, app(TenantContext::class)->warehouseId(),
            '2026-10-03 12:00:00', '3.000000', StockMovementType::Purchase);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('stock-activity-foreign')->assertOk();
        $this->getJson('/api/reports/products/stock-activity?from_date=2026-10-01&to_date=2026-10-31&q=Secret%20Activity')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_sales_stock_uses_posted_revenue_discounts_returns_and_revision_date_deltas(): void
    {
        $this->signInOwner('stock-activity-revenue')->assertOk();
        $context = app(TenantContext::class);
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $alpha = $this->pricedProduct('Reconciled Alpha', '100.0000');
        $beta = $this->pricedProduct('Reconciled Beta', '50.0000');
        foreach ([$alpha, $beta] as $product) {
            StockBalance::query()->updateOrCreate([
                'tenant_id' => $context->tenantId(), 'warehouse_id' => $context->warehouseId(), 'product_id' => $product->id,
            ], ['branch_id' => $context->branchId(), 'quantity' => '20.000000', 'average_cost' => '20.0000', 'stock_value' => '400.0000']);
            $this->movement($product, $context->warehouseId(), now()->subDays(2)->toDateString().' 08:00:00', '20.000000', StockMovementType::OpeningBalance);
        }
        $sale = $this->postJson('/api/sales', [
            'sale_date' => $yesterday, 'invoice_discount_amount' => '25.0000',
            'items' => [
                ['product_ulid' => $alpha->ulid, 'quantity' => '2'],
                ['product_ulid' => $beta->ulid, 'quantity' => '1'],
            ],
        ], ['Idempotency-Key' => 'reconciled-original'])->assertCreated()->assertJsonPath('grand_total', '225.0000');
        $saleUlid = $sale->json('ulid');
        $old = '/api/reports/products/stock-activity?view=sales_stock&from_date='.$yesterday.'&to_date='.$yesterday;
        $first = $this->getJson($old.'&q=Reconciled%20Alpha')->assertOk()
            ->assertJsonPath('data.0.sales', '2.000000')
            ->assertJsonPath('data.0.sale_cost', '-40.0000')
            ->assertJsonPath('data.0.sale_value', '180.0000')
            ->assertJsonPath('data.0.net_sale_value', '180.0000');
        $this->assertNoInternalIds($first->json());
        $docs = $this->getJson('/api/reports/products/stock-activity?view=documents&include_sales_values=1&from_date='.$yesterday.'&to_date='.$yesterday.'&q=Reconciled%20Alpha')
            ->assertOk()->assertJsonPath('data.0.movement_cost', '-40.0000')->assertJsonPath('data.0.net_sales_impact', '180.0000');
        $this->assertNoInternalIds($docs->json());

        // A pure price/discount amendment creates no stock movement, but the
        // monetary delta belongs to the date of the immutable revision.
        $lines = [
            ['product_ulid' => $alpha->ulid, 'unit_ulid' => $sale->json('items.0.unit.ulid'), 'quantity' => '2'],
            ['product_ulid' => $beta->ulid, 'unit_ulid' => $sale->json('items.1.unit.ulid'), 'quantity' => '1'],
        ];
        $this->patchJson('/api/sales/'.$saleUlid.'/amend', [
            'items' => $lines, 'invoice_discount_amount' => '15.0000', 'revision_reason' => 'Discount correction',
        ], ['Idempotency-Key' => 'reconciled-price-delta'])->assertOk()->assertJsonPath('grand_total', '235.0000');
        $lines[0]['quantity'] = '3';
        $this->patchJson('/api/sales/'.$saleUlid.'/amend', [
            'items' => $lines, 'invoice_discount_amount' => '35.0000', 'revision_reason' => 'Quantity correction',
        ], ['Idempotency-Key' => 'reconciled-quantity-delta'])->assertOk()->assertJsonPath('grand_total', '315.0000');
        // The prior day's statement must not use either later revision.
        $this->getJson($old.'&q=Reconciled%20Alpha')->assertOk()->assertJsonPath('data.0.sale_value', '180.0000');
        $this->getJson($old.'&q=Reconciled%20Beta')->assertOk()->assertJsonPath('data.0.sale_value', '45.0000');
        foreach ([1, 2] as $page) {
            $this->getJson($old.'&q=Reconciled&per_page=1&page='.$page)->assertOk()
                ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.totals.sale_value', '225.0000');
        }

        $todayUrl = '/api/reports/products/stock-activity?view=sales_stock&from_date='.$today.'&to_date='.$today;
        $this->getJson($todayUrl.'&q=Reconciled%20Alpha')->assertOk()
            ->assertJsonPath('data.0.sales', '1.000000')->assertJsonPath('data.0.sale_value', '90.0000');
        $this->getJson($todayUrl.'&q=Reconciled%20Beta')->assertOk()
            ->assertJsonPath('data.0.sales', '0.000000')->assertJsonPath('data.0.sale_value', '0.0000');

        $freshSale = $this->postJson('/api/sales', ['sale_date' => $today, 'invoice_discount_amount' => '20.0000',
            'items' => [['product_ulid' => $alpha->ulid, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'reconciled-return-sale'])->assertCreated()->json('ulid');
        $saleItem = $this->getJson('/api/sales/'.$freshSale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $return = $this->postJson('/api/sales-returns', ['sale_ulid' => $freshSale],
            ['Idempotency-Key' => 'reconciled-return'])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/lines', ['sale_item_ulid' => $saleItem, 'quantity' => '1'])->assertCreated();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk()
            ->assertJsonPath('discount_amount', '10.0000')->assertJsonPath('grand_total', '90.0000');
        $this->getJson($todayUrl.'&q=Reconciled%20Alpha')->assertOk()
            ->assertJsonPath('data.0.sale_value', '270.0000')
            ->assertJsonPath('data.0.sale_return_value', '90.0000')
            ->assertJsonPath('data.0.net_sale_value', '180.0000');
        $this->patchJson('/api/sales-returns/'.$return.'/amend', [
            'revision_reason' => 'Returned quantity correction',
            'lines' => [['sale_item_ulid' => $saleItem, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'reconciled-return-amend'])->assertOk()->assertJsonPath('grand_total','180.0000')->assertJsonPath('discount_amount', '20.0000');
        $this->getJson($todayUrl.'&q=Reconciled%20Alpha')->assertOk()
            ->assertJsonPath('data.0.sale_value', '270.0000')
            ->assertJsonPath('data.0.sale_return_value', '180.0000')
            ->assertJsonPath('data.0.net_sale_value', '90.0000');

        $this->restrictCurrentMembershipWithoutPermission('reports.accounting');
        $this->getJson($todayUrl.'&q=Reconciled%20Alpha')->assertOk()
            ->assertJsonPath('data.0.sale_value', null)->assertJsonPath('meta.totals.net_sale_value', null);
    }

    public function test_sales_stock_hides_amount_for_unlinked_movement_without_guessing_cost(): void
    {
        $this->signInOwner('stock-activity-missing-source')->assertOk();
        $product = $this->product('Missing Revenue Source');
        $warehouse = app(TenantContext::class)->warehouseId();
        $this->movement($product, $warehouse, '2026-10-03 12:00:00', '-2.000000', StockMovementType::Sale);
        $this->getJson('/api/reports/products/stock-activity?view=sales_stock&from_date=2026-10-01&to_date=2026-10-31&q=Missing%20Revenue')
            ->assertOk()->assertJsonPath('data.0.sales', '2.000000')
            ->assertJsonPath('data.0.sale_cost', '-2.0000')->assertJsonPath('data.0.sale_value', null)
            ->assertJsonPath('data.0.net_sale_value', null)->assertJsonPath('meta.totals.sale_value', null);
    }

    public function test_purchase_line_values_reconcile_free_units_discounts_cost_edits_and_returns(): void
    {
        $owner = $this->signInOwner('stock-activity-purchase-values')->assertOk();
        $context = app(TenantContext::class);
        $asset = AccountType::query()->forTenant($context->tenantId())->where('code','0060')->firstOrFail();
        $clearing = Account::query()->create(['tenant_id'=>$context->tenantId(),'code'=>'RR4-CLEAR','name'=>'RR4 Purchase Clearing',
            'account_type_id'=>$asset->id,'is_active'=>true,'created_by'=>$context->userId()]);
        BusinessSetting::query()->forTenant($context->tenantId())->update(['purchase_clearing_account_id'=>$clearing->id]);
        $supplier = $this->postJson('/api/suppliers',['code'=>'RR4-SUP','name'=>'RR4 Supplier'])->assertCreated()->json('ulid');
        $product = $this->product('Purchase Value Alpha');
        $unit = $this->unitUlid('PCS');
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $purchase = $this->postJson('/api/purchases', ['supplier_ulid'=>$supplier,'warehouse_ulid'=>$owner->json('warehouse.ulid'),
            'invoice_date'=>$yesterday,'freight_amount'=>'7.0000'])->assertCreated()->json('ulid');
        $this->postJson('/api/purchases/'.$purchase.'/lines', ['product_ulid'=>$product->ulid,'unit_ulid'=>$unit,
            'quantity'=>'10','unit_cost'=>'10.0000','free_pcs'=>'2','discount_amount'=>'5.0000'])->assertCreated();
        $this->postJson('/api/purchases/'.$purchase.'/post')->assertOk()->assertJsonPath('grand_total','102.0000');
        $base='/api/reports/products/stock-activity?view=sales_stock&q=Purchase%20Value%20Alpha';
        $old=$base.'&from_date='.$yesterday.'&to_date='.$yesterday;
        $now=$base.'&from_date='.$today.'&to_date='.$today;
        $this->getJson($old)->assertOk()->assertJsonPath('data.0.purchases','12.000000')
            ->assertJsonPath('data.0.purchase_value','95.0000')->assertJsonPath('data.0.net_purchase_value','95.0000');
        $this->getJson('/api/reports/products/stock-activity?view=documents&include_sales_values=1&q=Purchase%20Value%20Alpha&from_date='.$yesterday.'&to_date='.$yesterday)
            ->assertOk()->assertJsonPath('data.0.net_purchase_impact','95.0000');

        $line=['product_ulid'=>$product->ulid,'unit_ulid'=>$unit,'quantity'=>'10','unit_cost'=>'12.0000','free_pcs'=>'2','discount_amount'=>'5.0000'];
        $this->patchJson('/api/purchases/'.$purchase.'/amend', ['lines'=>[$line],'revision_reason'=>'Correct supplier cost'],
            ['Idempotency-Key'=>'rr4-purchase-cost'])->assertOk();
        $this->getJson($now)->assertOk()->assertJsonPath('data.0.purchases','0.000000')
            ->assertJsonPath('data.0.purchase_value','20.0000')
            ->assertJsonPath('data.0.purchase_cost','20.0000');
        $line['discount_amount']='10.0000';
        $this->patchJson('/api/purchases/'.$purchase.'/amend', ['lines'=>[$line],'revision_reason'=>'Correct supplier discount'],
            ['Idempotency-Key'=>'rr4-purchase-discount'])->assertOk();
        $this->getJson($now)->assertOk()->assertJsonPath('data.0.purchase_value','15.0000')
            ->assertJsonPath('data.0.purchase_cost','20.0000');
        $this->getJson($old)->assertOk()->assertJsonPath('data.0.purchase_value','95.0000');

        $beta = $this->product('Purchase Value Returned');
        $purchase2 = $this->postJson('/api/purchases',['supplier_ulid'=>$supplier,'warehouse_ulid'=>$owner->json('warehouse.ulid')])->assertCreated()->json('ulid');
        $line2=$this->postJson('/api/purchases/'.$purchase2.'/lines',['product_ulid'=>$beta->ulid,'unit_ulid'=>$unit,
            'quantity'=>'10','unit_cost'=>'10.0000'])->assertCreated()->json('ulid');
        $this->postJson('/api/purchases/'.$purchase2.'/post')->assertOk();
        $returned=$this->postJson('/api/purchase-returns',['purchase_ulid'=>$purchase2,'warehouse_ulid'=>$owner->json('warehouse.ulid')])->assertCreated()->json('ulid');
        $this->postJson('/api/purchase-returns/'.$returned.'/lines',['purchase_line_ulid'=>$line2,'quantity'=>'2'])->assertCreated();
        $this->postJson('/api/purchase-returns/'.$returned.'/post')->assertOk();
        $this->patchJson('/api/purchase-returns/'.$returned.'/amend',['lines'=>[['purchase_line_ulid'=>$line2,'quantity'=>'3']],
            'revision_reason'=>'Correct returned quantity'],['Idempotency-Key'=>'rr4-purchase-return-amend'])->assertOk();
        $report=$this->getJson('/api/reports/products/stock-activity?view=sales_stock&q=Purchase%20Value%20Returned&from_date='.$today.'&to_date='.$today)
            ->assertOk()->assertJsonPath('data.0.purchase_value','100.0000')
            ->assertJsonPath('data.0.purchase_return_value','30.0000')->assertJsonPath('data.0.net_purchase_value','70.0000');
        $this->assertNoInternalIds($report->json());
    }

    private function pricedProduct(string $name, string $price): Product
    {
        $ulid = $this->postJson('/api/products', [
            'name' => $name, 'base_unit_ulid' => $this->unitUlid('PCS'),
            'prices' => [['price_type' => 'retail', 'amount' => $price]],
        ])->assertCreated()->json('ulid');
        return Product::query()->where('ulid', $ulid)->firstOrFail();
    }

    private function product(string $name): Product
    {
        $ulid = $this->postJson('/api/products', [
            'name' => $name, 'base_unit_ulid' => $this->unitUlid('PCS'),
        ])->assertCreated()->json('ulid');
        return Product::query()->where('ulid', $ulid)->firstOrFail();
    }

    private function movement(Product $product, int $warehouseId, string $date, string $qty, StockMovementType $type): void
    {
        $context = app(TenantContext::class);
        StockMovement::query()->create([
            'tenant_id' => $context->tenantId(), 'branch_id' => $context->branchId(),
            'warehouse_id' => $warehouseId, 'product_id' => $product->id,
            'movement_type' => $type, 'quantity' => $qty,
            'unit_cost' => '1.0000', 'total_cost' => bcmul($qty, '1.0000', 4),
            'reference_type' => 'test', 'reference_ulid' => (string) Str::ulid(),
            'occurred_at' => $date, 'posted_by' => $context->userId(),
        ]);
    }

    private function unitUlid(string $code): string
    {
        foreach ($this->getJson('/api/units')->assertOk()->json() as $unit) {
            if ($unit['code'] === $code) return $unit['ulid'];
        }
        $this->fail('Missing unit '.$code);
    }
}
