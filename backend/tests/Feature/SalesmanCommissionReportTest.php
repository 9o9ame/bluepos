<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\JournalEntry;
use App\Models\PartyProfile;
use App\Models\StockBalance;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class SalesmanCommissionReportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_salesman_register_returns_posted_sale_source_but_never_invents_commission(): void
    {
        $this->signInOwner('commission-source')->assertOk();
        $salesman = $this->postJson('/api/party-profiles', [
            'party_types' => ['salesman'],
            'primary_type' => 'salesman',
            'name' => 'Verified Salesman Test',
        ])->assertCreated()->json('identity_ulid');

        $units = $this->getJson('/api/units')->assertOk()->json();
        $unit = collect($units)->firstWhere('code', 'PCS');
        $productUlid = $this->postJson('/api/products', [
            'name' => 'Commission Source Product',
            'base_unit_ulid' => $unit['ulid'],
        ])->assertCreated()->json('ulid');

        $this->putJson('/api/products/'.$productUlid.'/prices', [
            'prices' => [[
                'price_type' => 'retail', 'amount' => '100.0000', 'is_active' => true,
            ]],
        ])->assertOk();
        $context = app(TenantContext::class);
        $product = Product::query()->where('ulid', $productUlid)->firstOrFail();
        StockBalance::query()->updateOrCreate([
            'tenant_id' => $context->tenantId(),
            'warehouse_id' => $context->warehouseId(),
            'product_id' => $product->id,
        ], [
            'branch_id' => $context->branchId(),
            'quantity' => '10.000000',
            'average_cost' => '10.0000',
            'stock_value' => '100.0000',
        ]);

        $this->postJson('/api/sales', [
            'sale_date' => '2026-11-04',
            'salesman_ulid' => $salesman,
            'items' => [['product_ulid' => $productUlid, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'commission-source-test-sale'])->assertCreated();

        $result = $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04')
            ->assertOk()->assertJsonPath('meta.commission_calculation_available', false)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.salesman.name', 'Verified Salesman Test')
            ->assertJsonPath('data.0.product.ulid', $productUlid)
            ->assertJsonPath('data.0.base_quantity', '2.000000')
            ->assertJsonPath('meta.totals.base_quantity', '2.000000')
            ->assertJsonPath('meta.selected_salesman_ulid', null)
            ->assertJsonPath('data.0.commission_percent', null)
            ->assertJsonPath('data.0.commission_per_base_unit', null)
            ->assertJsonPath('data.0.commission_amount', null)
            ->assertJsonPath('meta.totals.net_sale_amount', '200.0000')
            ->assertJsonPath('meta.totals.commission_amount', null)
            ->assertJsonPath('meta.totals.unavailable_commission_lines', 1);
        $this->assertNoInternalIds($result->json());
        // Configuring now never invents a historical rate.
        $this->setRate($salesman, '0');
        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04')
            ->assertOk()->assertJsonPath('meta.totals.commission_amount', null);
        $this->postJson('/api/sales', [
            'sale_date' => '2026-11-04', 'salesman_ulid' => $salesman,
            'items' => [['product_ulid' => $productUlid, 'quantity' => '1']],
        ], ['Idempotency-Key' => 'commission-explicit-zero-sale'])->assertCreated();
        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04')
            ->assertOk()->assertJsonPath('meta.totals.commission_amount', null)
            ->assertJsonPath('meta.totals.known_commission_amount', '0.0000')
            ->assertJsonPath('meta.totals.unavailable_commission_lines', 1)
            ->assertJsonPath('data.1.commission_percent', '0.00000000')
            ->assertJsonPath('data.1.commission_amount', '0.0000');

        $profile = PartyProfile::query()
            ->forTenant($context->tenantId())
            ->where('name', 'Verified Salesman Test')->firstOrFail();
        $selected = $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04&salesman_ulid='.$profile->ulid)
            ->assertOk()
            ->assertJsonPath('meta.selected_salesman_ulid', $profile->ulid)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.totals.base_quantity', '3.000000');
        $this->assertNoInternalIds($selected->json());

        $different = $this->postJson('/api/party-profiles', [
            'party_types' => ['salesman'],
            'primary_type' => 'salesman',
            'name' => 'Different Salesman Test',
        ])->assertCreated();
        $differentProfile = PartyProfile::query()
            ->forTenant($context->tenantId())
            ->where('name', 'Different Salesman Test')->firstOrFail();
        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04&salesman_ulid='.$differentProfile->ulid)
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.totals.base_quantity', '0.000000');

        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04&salesman_ulid=01ARZ3NDEKTSV4RRFFQ69G5FAV')
            ->assertUnprocessable();

        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-10-01&to_date=2026-11-08')
            ->assertUnprocessable();
    }

    public function test_salesman_sales_do_not_leak_to_other_tenant(): void
    {
        $this->signInOwner('commission-tenant-a')->assertOk();
        $foreign = $this->salesman('Tenant A Source Salesman');
        $this->setRate($foreign, '9');

        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('commission-tenant-b')->assertOk();
        $this->getJson('/api/reports/sales/salesman-commission?from_date=2026-11-04&to_date=2026-11-04')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/reports/sales/salesman-commission/rates')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/reports/sales/salesman-commission/rates/'.$foreign, ['commission_percent' => '90'])
            ->assertNotFound();
        $this->assertSame('9.00000000', PartyProfile::query()->where('ulid', $foreign)->firstOrFail()->commission_percent);
    }

    public function test_commissions_use_net_sales_immutable_rates_actual_returns_and_revision_dates(): void
    {
        $this->signInOwner('commission-net')->assertOk();
        $salesman = $this->salesman('Net Salesman');
        $this->setRate($salesman, '5');
        $alpha = $this->product('Commission Alpha', '100.0000', true);
        $beta = $this->product('Commission Beta', '50.0000');
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $payload = [
            'sale_date' => $yesterday, 'salesman_ulid' => $salesman, 'commission_percent' => '99',
            'invoice_discount_amount' => '23.0000',
            'items' => [
                ['product_ulid' => $alpha, 'quantity' => '2', 'discount_percent' => '10'],
                ['product_ulid' => $beta, 'quantity' => '1'],
            ],
        ];
        $sale = $this->postJson('/api/sales', $payload, ['Idempotency-Key' => 'commission-net-sale'])
            ->assertCreated()->assertJsonPath('grand_total', '234.0000')->assertJsonMissingPath('commission_percent');
        $saleUlid = $sale->json('ulid');
        $this->assertSame('5.00000000', Sale::query()->where('ulid', $saleUlid)->firstOrFail()->commission_percent);

        $oldUrl = $this->period($yesterday, $yesterday);
        $old = $this->getJson($oldUrl)->assertOk()
            ->assertJsonPath('meta.totals.net_sale_amount', '207.0000')
            ->assertJsonPath('meta.totals.commission_amount', '10.3500')
            ->assertJsonPath('meta.commission_calculation_available', true);
        $byProduct = collect($old->json('data'))->keyBy('product.ulid');
        $this->assertSame('162.0000', $byProduct[$alpha]['net_sale_amount']);
        $this->assertSame('8.1000', $byProduct[$alpha]['commission_amount']);
        $this->assertSame('45.0000', $byProduct[$beta]['net_sale_amount']);
        $this->assertSame('2.2500', $byProduct[$beta]['commission_amount']);

        // Changed configuration cannot alter the original rate, even on replay or amendment.
        $this->setRate($salesman, '10');
        $this->postJson('/api/sales', $payload, ['Idempotency-Key' => 'commission-net-sale'])
            ->assertCreated()->assertJsonPath('ulid', $saleUlid);
        $this->patchJson('/api/sales/'.$saleUlid.'/amend', [
            'items' => [
                ['product_ulid' => $alpha, 'unit_ulid' => $sale->json('items.0.unit.ulid'), 'quantity' => '2', 'discount_percent' => '10'],
                ['product_ulid' => $beta, 'unit_ulid' => $sale->json('items.1.unit.ulid'), 'quantity' => '1'],
            ],
            'invoice_discount_amount' => '13.0000', 'revision_reason' => 'Correct invoice discount',
        ], ['Idempotency-Key' => 'commission-net-amend'])->assertOk()->assertJsonPath('grand_total', '244.0000');

        foreach ([1, 2] as $page) {
            $this->getJson($oldUrl.'&per_page=1&page='.$page)->assertOk()
                ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.totals.net_sale_amount', '207.0000')
                ->assertJsonPath('meta.totals.commission_amount', '10.3500');
        }
        $todayUrl = $this->period($today, $today);
        $this->getJson($todayUrl)->assertOk()->assertJsonPath('meta.totals.net_sale_amount', '10.0000')
            ->assertJsonPath('meta.totals.commission_amount', '0.5000')->assertJsonPath('data.0.document_type', 'sale_amendment');

        $newSale = $this->postJson('/api/sales', [
            'sale_date' => $today, 'salesman_ulid' => $salesman, 'invoice_discount_amount' => '20.0000',
            'items' => [['product_ulid' => $alpha, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'commission-new-rate-sale'])->assertCreated()->assertJsonPath('grand_total', '210.0000')->json('ulid');
        $this->assertSame('10.00000000', Sale::query()->where('ulid', $newSale)->firstOrFail()->commission_percent);
        $line = $this->getJson('/api/sales/'.$newSale.'/returnable-lines')->assertOk()->json('data.0.sale_item_ulid');

        // Configure a different rate before posting a return. The return must
        // subtract the actual amount using the original invoice's rate.
        $this->setRate($salesman, '25');
        $returned = $this->postJson('/api/sales-returns', ['sale_ulid' => $newSale, 'return_date' => $today], [
            'Idempotency-Key' => 'commission-net-return',
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$returned.'/lines', ['sale_item_ulid' => $line, 'quantity' => '1'])->assertCreated();
        $this->getJson($todayUrl)->assertOk()->assertJsonPath('meta.totals.commission_amount', '18.5000'); // Draft excluded.
        // Return accounting allocates 10 of the original invoice discount:
        // gross 100 - posted header discount 10 + tax 15 = 105; commission
        // basis 90, not the pre-invoice-discount line total of 100.
        $this->postJson('/api/sales-returns/'.$returned.'/post')->assertOk()
            ->assertJsonPath('discount_amount', '10.0000')->assertJsonPath('tax_amount', '15.0000')
            ->assertJsonPath('grand_total', '105.0000');
        $partial = $this->getJson($todayUrl)->assertOk()
            ->assertJsonPath('meta.totals.net_sale_amount', '100.0000')
            ->assertJsonPath('meta.totals.commission_amount', '9.5000');
        $returnRow = collect($partial->json('data'))->firstWhere('document_type', 'sale_return');
        $this->assertSame('-90.0000', $returnRow['net_sale_amount']);
        $this->assertSame('-9.0000', $returnRow['commission_amount']);
        $this->patchJson('/api/sales-returns/'.$returned.'/amend', [
            'revision_reason' => 'Correct actual quantity returned',
            'lines' => [['sale_item_ulid' => $line, 'quantity' => '2']],
        ], ['Idempotency-Key' => 'commission-net-return-amend'])->assertOk()
            ->assertJsonPath('discount_amount', '20.0000')->assertJsonPath('tax_amount', '30.0000')
            ->assertJsonPath('grand_total', '210.0000');

        // General returns have no verified originating salesman sale and are excluded.
        $customer = $this->postJson('/api/parties', [
            'party_type' => 'customer', 'code' => 'COMMISSION-CUSTOMER', 'name' => 'Commission Customer',
            'account_type_ulid' => $this->referenceAccountTypeUlid('0011'),
        ])->assertCreated()->json('ulid');
        $unlinked = $this->postJson('/api/sales-returns', [
            'customer_ulid' => $customer, 'salesman_ulid' => $salesman, 'return_date' => $today,
        ], ['Idempotency-Key' => 'commission-unlinked-return'])->assertCreated()->json('ulid');
        $this->postJson('/api/sales-returns/'.$unlinked.'/lines', [
            'product_ulid' => $alpha, 'quantity' => '1', 'unit_price' => '100',
        ])->assertCreated();
        $this->postJson('/api/sales-returns/'.$unlinked.'/post')->assertOk();

        $journalCount = JournalEntry::query()->count();
        $result = $this->getJson($todayUrl)->assertOk()
            ->assertJsonPath('meta.totals.net_sale_amount', '10.0000')
            ->assertJsonPath('meta.totals.commission_amount', '0.5000')
            ->assertJsonPath('meta.excluded_unlinked_returns', 1)
            ->assertJsonPath('meta.totals.unavailable_commission_lines', 0);
        $this->assertNoInternalIds($result->json());
        $this->getJson($this->period($yesterday, $today))->assertOk()
            ->assertJsonPath('meta.totals.net_sale_amount', '217.0000')
            ->assertJsonPath('meta.totals.commission_amount', '10.8500');
        $this->assertSame($journalCount, JournalEntry::query()->count());

        $this->setRate($salesman, null);
        $this->getJson($todayUrl)->assertOk()->assertJsonPath('meta.totals.commission_amount', '0.5000');
    }

    public function test_rate_configuration_is_validated_audited_and_financial_permission_gated(): void
    {
        $this->signInOwner('commission-rate-security')->assertOk();
        $salesman = $this->salesman('Manager-only rate');
        $endpoint = '/api/reports/sales/salesman-commission/rates/'.$salesman;
        foreach (['-1', '101', '1e2', '0.123456789', 'abc'] as $invalid) {
            $this->patchJson($endpoint, ['commission_percent' => $invalid])->assertUnprocessable();
        }
        $this->patchJson($endpoint, [])->assertUnprocessable();
        $this->setRate($salesman, '2.12345678');
        $list = $this->getJson('/api/reports/sales/salesman-commission/rates')->assertOk()
            ->assertJsonPath('data.0.commission_percent', '2.12345678');
        $this->assertNoInternalIds($list->json());
        $this->assertDatabaseHas('audit_logs', ['event' => 'SALESMAN_COMMISSION_RATE_CHANGED', 'resource_ulid' => $salesman]);
        $this->getJson('/api/party-profiles?type=salesman')->assertOk()->assertJsonMissingPath('data.0.commission_percent');
        $this->getJson('/api/sales/salesmen')->assertOk()->assertJsonMissingPath('data.0.commission_percent');
        $this->restrictCurrentMembershipWithoutPermission('settings.financial');
        $today = now()->toDateString();
        $this->getJson($this->period($today, $today))->assertOk();
        $this->getJson('/api/reports/sales/salesman-commission/options')->assertOk()->assertJsonPath('data.0.ulid', $salesman)->assertJsonMissingPath('data.0.commission_percent');
        $this->getJson('/api/reports/sales/salesman-commission/rates')->assertForbidden();
        $this->patchJson($endpoint, ['commission_percent' => '50'])->assertForbidden();
        $this->assertSame('2.12345678', PartyProfile::query()->where('ulid', $salesman)->firstOrFail()->commission_percent);
    }

    private function salesman(string $name): string
    {
        return $this->postJson('/api/party-profiles', [
            'party_types' => ['salesman'], 'primary_type' => 'salesman', 'name' => $name,
        ])->assertCreated()->json('identity_ulid');
    }

    private function setRate(string $salesman, ?string $percent): void
    {
        $this->patchJson('/api/reports/sales/salesman-commission/rates/'.$salesman, ['commission_percent' => $percent])
            ->assertOk()->assertJsonPath('data.commission_percent', $percent === null ? null : bcadd($percent, '0', 8));
    }

    private function period(string $from, string $to): string
    {
        return '/api/reports/sales/salesman-commission?from_date='.$from.'&to_date='.$to;
    }

    private function product(string $name, string $price, bool $taxable = false): string
    {
        $unit = collect($this->getJson('/api/units')->assertOk()->json())->firstWhere('code', 'PCS');
        $ulid = $this->postJson('/api/products', [
            'name' => $name, 'base_unit_ulid' => $unit['ulid'], 'is_taxable' => $taxable,
            'tax_percent' => $taxable ? '15' : '0',
            'prices' => [['price_type' => 'retail', 'amount' => $price]],
        ])->assertCreated()->json('ulid');
        $context = app(TenantContext::class);
        $product = Product::query()->where('ulid', $ulid)->firstOrFail();
        StockBalance::query()->updateOrCreate([
            'tenant_id' => $context->tenantId(), 'warehouse_id' => $context->warehouseId(), 'product_id' => $product->id,
        ], [
            'branch_id' => $context->branchId(), 'quantity' => '30.000000', 'average_cost' => '10.0000', 'stock_value' => '300.0000',
        ]);
        return $ulid;
    }
}
