<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ProductDailyReportsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_stock_movements_reconcile_opening_period_closing_and_isolate_warehouse(): void
    {
        $this->signInOwner('daily-stock-facts')->assertOk();
        $product = $this->product('Daily Stock Reconciliation', '80.0000');
        $this->movement($product, '2026-10-31', '5.000000', '10.0000', StockMovementType::OpeningBalance);
        $this->movement($product, '2026-11-04', '2.000000', '11.0000', StockMovementType::Purchase);
        $this->movement($product, '2026-11-04', '-1.000000', '10.0000', StockMovementType::Sale);
        $context = app(TenantContext::class);
        $warehouse = Warehouse::query()->create([
            'tenant_id' => $context->tenantId(), 'branch_id' => $context->branchId(),
            'code' => 'DAILY-OTHER', 'name' => 'Other warehouse',
            'status' => 'active', 'is_default' => false,
        ]);
        $this->movement($product, '2026-11-04', '100.000000', '20.0000',
            StockMovementType::Purchase, (int) $warehouse->id);
        $otherBranch = Branch::factory()->create(['tenant_id' => $context->tenantId()]);
        $otherBranchWarehouse = Warehouse::query()->create([
            'tenant_id' => $context->tenantId(), 'branch_id' => $otherBranch->id,
            'code' => 'DAILY-BRANCH', 'name' => 'Other branch warehouse',
            'status' => 'active', 'is_default' => false,
        ]);
        $this->movement($product, '2026-11-04', '300.000000', '20.0000',
            StockMovementType::Purchase, (int) $otherBranchWarehouse->id, (int) $otherBranch->id);

        $response = $this->getJson('/api/reports/daily/detail-sale-stock-profit?from=2026-11-01&to=2026-11-05')
            ->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.product.ulid', $product->ulid)
            ->assertJsonPath('rows.0.opening_quantity', '5.000000')
            ->assertJsonPath('rows.0.movements.purchase', '2.000000')
            ->assertJsonPath('rows.0.movements.sale', '-1.000000')
            ->assertJsonPath('rows.0.period_change', '1.000000')
            ->assertJsonPath('rows.0.closing_quantity', '6.000000')
            ->assertJsonPath('rows.0.cost_of_sales', '10.0000');
        $this->assertNoInternalIds($response->json());
    }

    public function test_grouped_stock_change_matches_ungrouped_and_profit_is_not_invented(): void
    {
        $this->signInOwner('daily-group-facts')->assertOk();
        $product = $this->product('Daily Group Product', '100.0000');
        $this->movement($product, '2026-11-02', '3.000000', '10.0000', StockMovementType::Purchase);
        $this->movement($product, '2026-11-03', '-1.000000', '10.0000', StockMovementType::Sale);

        $grouped = $this->getJson(
            '/api/reports/daily/business-by-groups?from=2026-11-01&to=2026-11-05&group_by=category'
        )->assertOk()->assertJsonPath('totals.stock_change', '2.000000')
            ->assertJsonPath('totals.sale_amount', null)
            ->assertJsonPath('totals.purchase_amount', null)
            ->assertJsonPath('totals.sale_quantity', '1.000000')
            ->assertJsonPath('totals.purchase_quantity', '3.000000');
        $this->assertNoInternalIds($grouped->json());

        $this->getJson('/api/reports/daily/profit-loss?from=2026-11-01&to=2026-11-05')
            ->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.sale_amount', null)
            ->assertJsonPath('rows.0.gross_profit', null)
            ->assertJsonPath('totals.sale_amount', null)
            ->assertJsonPath('totals.gross_profit', null);
    }

    public function test_product_profit_supports_full_calendar_month_without_inventing_cost(): void
    {
        $this->signInOwner('monthly-product-profit')->assertOk();
        $this->getJson('/api/reports/daily/profit-loss?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('from', '2026-11-01')
            ->assertJsonPath('to', '2026-11-30');
        $this->getJson('/api/reports/daily/profit-loss?from=2026-10-01&to=2026-11-30')
            ->assertUnprocessable();
    }

    public function test_posted_sale_uses_actual_movement_cost_for_product_gross_profit(): void
    {
        $this->signInOwner('daily-profit-facts')->assertOk();
        $product = $this->product('Daily Profit Product', '100.0000');
        $context = app(TenantContext::class);
        StockBalance::query()->updateOrCreate([
            'tenant_id' => $context->tenantId(), 'warehouse_id' => $context->warehouseId(),
            'product_id' => $product->id,
        ], [
            'branch_id' => $context->branchId(),
            'quantity' => '10.000000',
            'average_cost' => '10.0000',
            'stock_value' => '100.0000',
        ]);

        $this->postJson('/api/sales', [
            'sale_date' => '2026-11-04',
            'items' => [['product_ulid' => $product->ulid, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'daily-profit-facts-sale'])->assertCreated();

        $response = $this->getJson('/api/reports/daily/profit-loss?from=2026-11-04&to=2026-11-04')
            ->assertOk()->assertJsonPath('rows.0.product.ulid', $product->ulid)
            ->assertJsonPath('rows.0.sale_quantity', '2.000000')
            ->assertJsonPath('rows.0.sale_amount', '200.0000')
            ->assertJsonPath('rows.0.cost_amount', '20.0000')
            ->assertJsonPath('rows.0.sale_rate', '100.0000')
            ->assertJsonPath('rows.0.cost_rate', '10.0000')
            ->assertJsonPath('rows.0.gross_profit', '180.0000')
            ->assertJsonPath('totals.gross_profit', '180.0000')
            ->assertJsonPath('totals.sale_rate', '100.0000')
            ->assertJsonPath('totals.cost_rate', '10.0000')
            ->assertJsonPath('totals.margin_percent', '90.0000');
        $this->assertNoInternalIds($response->json());

        $grouped = $this->getJson(
            '/api/reports/daily/business-by-groups?from=2026-11-04&to=2026-11-04&group_by=category'
        )->assertOk()->assertJsonPath('totals.sale_amount', '200.0000')
            ->assertJsonPath('totals.sale_quantity', '2.000000');
        $this->assertNoInternalIds($grouped->json());
    }

    public function test_other_tenant_cannot_read_first_tenant_stock_or_profit(): void
    {
        $this->signInOwner('daily-tenant-a')->assertOk();
        $product = $this->product('Private First Tenant Stock', '100.0000');
        $this->movement($product, '2026-11-04', '4.000000', '20.0000', StockMovementType::Purchase);

        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('daily-tenant-b')->assertOk();
        $this->getJson('/api/reports/daily/detail-sale-stock-profit?from=2026-11-01&to=2026-11-05')
            ->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson('/api/reports/daily/business-by-groups?from=2026-11-01&to=2026-11-05&group_by=brand')
            ->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson('/api/reports/daily/profit-loss?from=2026-11-01&to=2026-11-05')
            ->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_dates_filters_and_permission_are_enforced(): void
    {
        $this->signInOwner('daily-product-guards')->assertOk();
        $url = '/api/reports/daily/detail-sale-stock-profit';
        $this->getJson($url.'?from=2026-12-05&to=2026-12-01')->assertUnprocessable();
        $this->getJson($url.'?from=2026-01-01&to=2026-12-01')->assertUnprocessable();
        $this->getJson($url.'?from=2026-11-01&to=2026-11-05&category_ulid=01ARZ3NDEKTSV4RRFFQ69G5FAV')
            ->assertUnprocessable();
        $this->getJson('/api/reports/daily/business-by-groups?from=2026-11-01&to=2026-11-05&group_by=invalid')
            ->assertUnprocessable();

        $this->restrictCurrentMembershipWithoutPermission('reports.inventory');
        $this->getJson($url.'?from=2026-11-01&to=2026-11-05')->assertForbidden();
        $this->getJson('/api/reports/daily/profit-loss?from=2026-11-01&to=2026-11-05')
            ->assertForbidden();
    }

    public function test_missing_cost_snapshot_does_not_create_fake_profit(): void
    {
        $this->signInOwner('daily-profit-no-cost')->assertOk();
        $product = $this->product('Daily Cost Unavailable', '90.0000');
        $context = app(TenantContext::class);
        StockBalance::query()->updateOrCreate([
            'tenant_id' => $context->tenantId(), 'warehouse_id' => $context->warehouseId(),
            'product_id' => $product->id,
        ], [
            'branch_id' => $context->branchId(),
            'quantity' => '10.000000',
            'average_cost' => null,
            'stock_value' => null,
        ]);
        $this->postJson('/api/sales', [
            'sale_date' => '2026-11-04',
            'items' => [['product_ulid' => $product->ulid, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'daily-profit-no-cost-sale'])->assertCreated();
        $response = $this->getJson('/api/reports/daily/profit-loss?from=2026-11-04&to=2026-11-04')
            ->assertOk()
            ->assertJsonPath('rows.0.sale_amount', '180.0000')
            ->assertJsonPath('rows.0.cost_verified', false)
            ->assertJsonPath('rows.0.cost_amount', null)
            ->assertJsonPath('rows.0.gross_profit', null)
            ->assertJsonPath('totals.gross_profit', null)
            ->assertJsonPath('totals.cost_rate', null)
            ->assertJsonPath('totals.margin_percent', null);
        $this->assertNoInternalIds($response->json());
    }

    public function test_inventory_reporter_cannot_read_stock_cost_without_inventory_view(): void
    {
        $this->signInOwner('daily-cost-authz')->assertOk();
        $product = $this->product('Daily Restricted Cost', '100.0000');
        $this->movement($product, '2026-11-04', '1.000000', '25.0000', StockMovementType::Purchase);
        $this->restrictCurrentMembershipWithoutPermission('inventory.view');

        $this->getJson('/api/reports/daily/detail-sale-stock-profit?from=2026-11-01&to=2026-11-05')
            ->assertOk()
            ->assertJsonPath('rows.0.cost_of_sales', null);
        $this->getJson('/api/reports/daily/profit-loss?from=2026-11-01&to=2026-11-05')
            ->assertForbidden();
    }

    public function test_daily_reports_reconcile_posted_return_header_discount_and_revision_date_not_latest_document(): void
    {
        $this->signInOwner('daily-posted-period')->assertOk();
        $catA = $this->postJson('/api/categories', ['name' => 'Period Alpha'])->assertCreated()->json('ulid');
        $catB = $this->postJson('/api/categories', ['name' => 'Period Beta'])->assertCreated()->json('ulid');
        $alpha = $this->product('Posted Taxed Alpha', '100.0000', ['category_ulid' => $catA, 'is_taxable' => true, 'tax_percent' => '15']);
        $beta = $this->product('Posted Beta', '100.0000', ['category_ulid' => $catB]);
        $gamma = $this->product('Posted Gamma', '50.0000');
        foreach ([$alpha, $beta, $gamma] as $product) $this->giveStock($product);
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $firstSale = $this->postJson('/api/sales', [
            'sale_date' => $yesterday, 'invoice_discount_amount' => '20.0000',
            'items' => [['product_ulid' => $alpha->ulid, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'daily-period-taxed-sale'])->assertCreated()->assertJsonPath('grand_total', '210.0000')->json('ulid');
        $line = $this->getJson('/api/sales/'.$firstSale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');
        $return = $this->postJson('/api/sales-returns', ['sale_ulid' => $firstSale, 'return_date' => $today],
            ['Idempotency-Key' => 'daily-period-linked-return'])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$return.'/lines', ['sale_item_ulid' => $line, 'quantity' => '1'])->assertCreated();
        $this->postJson('/api/sales-returns/'.$return.'/post')->assertOk()
            ->assertJsonPath('discount_amount', '10.0000')->assertJsonPath('tax_amount', '15.0000')->assertJsonPath('grand_total', '105.0000');

        $sale = $this->postJson('/api/sales', [
            'sale_date' => $yesterday, 'invoice_discount_amount' => '25.0000',
            'items' => [['product_ulid' => $beta->ulid, 'quantity' => '2'], ['product_ulid' => $gamma->ulid, 'quantity' => '1']],
        ], ['Idempotency-Key' => 'daily-period-amend-sale'])->assertCreated()->assertJsonPath('grand_total', '225.0000');
        $this->patchJson('/api/sales/'.$sale->json('ulid').'/amend', [
            'items' => [
                ['product_ulid' => $beta->ulid, 'unit_ulid' => $sale->json('items.0.unit.ulid'), 'quantity' => '2'],
                ['product_ulid' => $gamma->ulid, 'unit_ulid' => $sale->json('items.1.unit.ulid'), 'quantity' => '1'],
            ],
            'invoice_discount_amount' => '15.0000', 'revision_reason' => 'Correct invoice amount only',
        ], ['Idempotency-Key' => 'daily-period-amend-amount'])->assertOk()->assertJsonPath('grand_total', '235.0000');

        $profit = '/api/reports/daily/profit-loss';
        $stock = '/api/reports/daily/detail-sale-stock-profit';
        $groups = '/api/reports/daily/business-by-groups';
        $old = '?from='.$yesterday.'&to='.$yesterday;
        $new = '?from='.$today.'&to='.$today;
        $period = '?from='.$yesterday.'&to='.$today;
        // Historical revenue never uses the later effective amendment.
        $this->getJson($profit.$old)->assertOk()
            ->assertJsonPath('totals.sale_amount', '405.0000')->assertJsonPath('totals.cost_amount', '50.0000')
            ->assertJsonPath('totals.gross_profit', '355.0000');
        // Actual partial return basis = 90 ex tax, not raw 100. Negative
        // return-only gross profit reflects actual restored stock cost.
        $this->getJson($profit.$new.'&category_ulid='.$catA)->assertOk()
            ->assertJsonPath('rows.0.sale_quantity', '-1.000000')->assertJsonPath('rows.0.sale_amount', '-90.0000')
            ->assertJsonPath('rows.0.cost_amount', '-10.0000')->assertJsonPath('rows.0.gross_profit', '-80.0000');
        // Invoice discount allocation must include Gamma even when category B selected.
        $this->getJson($profit.$old.'&category_ulid='.$catB)->assertOk()->assertJsonPath('totals.sale_amount', '180.0000');
        $this->getJson($profit.$new.'&category_ulid='.$catB)->assertOk()
            ->assertJsonPath('rows.0.sale_quantity', '0.000000')->assertJsonPath('rows.0.sale_amount', '8.0000')
            ->assertJsonPath('rows.0.cost_amount', '0.0000')->assertJsonPath('rows.0.gross_profit', '8.0000')
            ->assertJsonPath('rows.0.sale_rate', null)->assertJsonPath('rows.0.cost_verified', true);
        $response = $this->getJson($profit.$period)->assertOk()
            ->assertJsonPath('totals.sale_amount', '325.0000')->assertJsonPath('totals.cost_amount', '40.0000')
            ->assertJsonPath('totals.gross_profit', '285.0000');
        $this->assertNoInternalIds($response->json());
        $this->getJson($stock.$period.'&category_ulid='.$catA)->assertOk()
            ->assertJsonPath('rows.0.sale_amount', '90.0000')->assertJsonPath('rows.0.sale_quantity', '1.000000')
            ->assertJsonPath('rows.0.cost_of_sales', '10.0000')->assertJsonPath('rows.0.gross_profit', '80.0000');
        $this->getJson($groups.$period.'&group_by=category')->assertOk()
            ->assertJsonPath('totals.sale_amount', '325.0000')->assertJsonPath('totals.sale_quantity', '4.000000');
    }

    public function test_grouped_purchase_quantities_include_free_units_and_revision_deltas(): void
    {
        $owner = $this->signInOwner('daily-posted-purchase')->assertOk();
        $context = app(TenantContext::class);
        $asset = AccountType::query()->forTenant($context->tenantId())->where('code', '0060')->firstOrFail();
        $clearing = Account::query()->create([
            'tenant_id' => $context->tenantId(), 'code' => 'DAILY-CLEAR', 'name' => 'Daily Purchase Clearing',
            'account_type_id' => $asset->id, 'is_active' => true, 'created_by' => $context->userId(),
        ]);
        BusinessSetting::query()->forTenant($context->tenantId())->update(['purchase_clearing_account_id' => $clearing->id]);
        $supplier = $this->postJson('/api/suppliers', ['code' => 'DAILY-SUP', 'name' => 'Daily Supplier'])->assertCreated()->json('ulid');
        $product = $this->product('Daily Purchased Product', '100.0000');
        $unit = collect($this->getJson('/api/units')->assertOk()->json())->firstWhere('code', 'PCS')['ulid'];
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $purchase = $this->postJson('/api/purchases', [
            'supplier_ulid' => $supplier, 'warehouse_ulid' => $owner->json('warehouse.ulid'),
            'invoice_date' => $yesterday, 'freight_amount' => '7.0000',
        ])->assertCreated()->json('ulid');
        $line = ['product_ulid' => $product->ulid, 'unit_ulid' => $unit, 'quantity' => '10', 'unit_cost' => '10.0000',
            'free_pcs' => '2', 'discount_amount' => '5.0000'];
        $this->postJson('/api/purchases/'.$purchase.'/lines', $line)->assertCreated();
        $this->postJson('/api/purchases/'.$purchase.'/post')->assertOk()->assertJsonPath('grand_total', '102.0000');
        $line['unit_cost'] = '12.0000';
        $this->patchJson('/api/purchases/'.$purchase.'/amend', ['lines' => [$line], 'revision_reason' => 'Correct supplier cost'],
            ['Idempotency-Key' => 'daily-purchase-amount-correction'])->assertOk();

        $base = '/api/reports/daily/business-by-groups?group_by=category';
        $this->getJson($base.'&from='.$yesterday.'&to='.$yesterday)->assertOk()
            ->assertJsonPath('totals.purchase_quantity', '12.000000')->assertJsonPath('totals.purchase_amount', '95.0000');
        $this->getJson($base.'&from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('totals.purchase_quantity', '0.000000')->assertJsonPath('totals.purchase_amount', '20.0000');
        $this->getJson($base.'&from='.$yesterday.'&to='.$today)->assertOk()
            ->assertJsonPath('totals.purchase_quantity', '12.000000')->assertJsonPath('totals.purchase_amount', '115.0000');
    }

    private function giveStock(Product $product): void
    {
        $context = app(TenantContext::class);
        StockBalance::query()->updateOrCreate([
            'tenant_id' => $context->tenantId(), 'warehouse_id' => $context->warehouseId(),
            'product_id' => $product->id,
        ], [
            'branch_id' => $context->branchId(), 'quantity' => '20.000000',
            'average_cost' => '10.0000', 'stock_value' => '200.0000',
        ]);
    }

    private function product(string $name, string $price, array $extra = []): Product
    {
        $units = $this->getJson('/api/units')->assertOk()->json();
        $unit = collect($units)->firstWhere('code', 'PCS');
        $this->assertNotNull($unit);
        $result = $this->postJson('/api/products', [
            'name' => $name, 'base_unit_ulid' => $unit['ulid'],
            'prices' => [['price_type' => 'retail', 'amount' => $price]],
            ...$extra,
        ])->assertCreated();

        return Product::query()->where('ulid', $result->json('ulid'))->firstOrFail();
    }

    private function movement(
        Product $product, string $date, string $qty, string $cost,
        StockMovementType $type, ?int $warehouse = null, ?int $branch = null,
    ): void {
        $context = app(TenantContext::class);
        StockMovement::query()->create([
            'tenant_id' => $context->tenantId(),
            'branch_id' => $branch ?? $context->branchId(),
            'warehouse_id' => $warehouse ?? $context->warehouseId(),
            'product_id' => $product->id, 'movement_type' => $type,
            'quantity' => $qty, 'unit_cost' => $cost,
            'total_cost' => bcmul($qty, $cost, 4),
            'reference_type' => 'report_test',
            'reference_ulid' => '01'.str_pad((string) (StockMovement::query()->count() + 1), 24, '0', STR_PAD_LEFT),
            'occurred_at' => $date.' 12:00:00', 'posted_by' => $context->userId(),
        ]);
    }
}
