<?php

namespace Tests\Feature;

use App\Actions\Accounting\ReverseJournalEntryAction;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\BusinessSetting;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\StockBalance;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class InvoiceVoucherAllocationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_fifo_manual_allocation_reconciles_and_stale_draft_cannot_post(): void
    {
        $this->signInOwner('invoice-allocation')->assertOk();
        $accounts = $this->configureAccounts();
        $customerUlid = $this->postJson('/api/parties', [
            'party_type' => 'customer', 'code' => 'AGING-CUST', 'name' => 'Aging Customer',
            'account_type_ulid' => $this->referenceAccountTypeUlid('0011'), 'credit_limit_days' => 5,
        ])->assertCreated()->json('ulid');
        $leaf = Account::query()->where('code', 'AGING-CUST')->whereNotNull('customer_id')->firstOrFail();
        $product = $this->createProduct('Aging Product', '100.0000');
        $this->giveStock($product, '10.000000', '25.0000');
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $first = $this->postJson('/api/sales', [
            'customer_ulid' => $customerUlid, 'sale_date' => $yesterday, 'due_date' => $today, 'payment_due' => true,
            'items' => [['product_ulid' => $product->ulid, 'quantity' => '1.000000']],
        ], $this->idem('aging-sale-one'))->assertCreated()->assertJsonPath('due_date', $today)->json('ulid');
        $second = $this->postJson('/api/sales', [
            'customer_ulid' => $customerUlid, 'sale_date' => $today, 'payment_due' => true,
            'items' => [['product_ulid' => $product->ulid, 'quantity' => '1.000000']],
        ], $this->idem('aging-sale-two'))->assertCreated()->json('ulid');
        $query = http_build_query(['account_ulid' => $leaf->ulid, 'type' => 'receiving', 'entry_date' => $today, 'amount' => '150.0000']);
        $this->getJson('/api/vouchers/allocation-suggestions?'.$query)->assertOk()
            ->assertJsonPath('invoices.0.invoice_ulid', $first)
            ->assertJsonPath('invoices.0.suggested_amount', '100.0000')
            ->assertJsonPath('invoices.1.invoice_ulid', $second)
            ->assertJsonPath('invoices.1.suggested_amount', '50.0000');
        $report = '/api/reports/accounts/outstanding-balances?party_type=customer&mode=current_future&q=Aging%20Customer&as_of='.$today;
        $payload = ['type' => 'receiving', 'entry_date' => $today, 'header_account_ulid' => $accounts['cash']->ulid, 'lines' => [
            ['account_ulid' => $leaf->ulid, 'amount' => '150.0000', 'allocations' => [
                ['invoice_ulid' => $first, 'amount' => '60.0000'], ['invoice_ulid' => $second, 'amount' => '90.0000'],
            ]],
        ]];
        $draft = $this->postJson('/api/vouchers', $payload, $this->idem('aging-voucher'))->assertCreated()->json('ulid');
        $this->getJson($report)->assertOk()->assertJsonPath('data.0.balance', '200.0000');
        $this->postJson('/api/vouchers/'.$draft.'/post')->assertOk();
        $this->postJson('/api/vouchers/'.$draft.'/post')->assertOk();
        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.0.balance', '50.0000')
            ->assertJsonPath('data.0.current_due', '40.0000')
            ->assertJsonPath('data.0.future_due', '10.0000')
            ->assertJsonPath('data.0.unallocated_balance', '0.0000');
        $this->getJson('/api/sales/'.$first)->assertOk()->assertJsonPath('balance_due', '40.0000');
        $this->getJson('/api/sales/'.$second)->assertOk()->assertJsonPath('due_date', now()->addDays(5)->toDateString());
        $wrong = $this->postJson('/api/parties', [
            'party_type' => 'customer', 'code' => 'AGING-WRONG', 'name' => 'Wrong Customer',
            'account_type_ulid' => $this->referenceAccountTypeUlid('0011'),
        ])->assertCreated()->json('ulid');
        $wrongLeaf = Account::query()->where('code', 'AGING-WRONG')->whereNotNull('customer_id')->firstOrFail();
        $bad = $payload;
        $bad['lines'][0]['account_ulid'] = $wrongLeaf->ulid;
        $this->postJson('/api/vouchers', $bad, $this->idem('aging-wrong-party'))->assertUnprocessable();
        $bad = $payload;
        $bad['lines'][0]['amount'] = '149.0000';
        $this->postJson('/api/vouchers', $bad, $this->idem('aging-over-line'))->assertUnprocessable();
        $this->postJson('/api/vouchers', $payload, $this->idem('aging-voucher'))->assertCreated()->assertJsonPath('ulid', $draft);
        $payload['lines'][0]['amount'] = '40.0000';
        $payload['lines'][0]['allocations'] = [['invoice_ulid' => $first, 'amount' => '40.0000']];
        $stale = $this->postJson('/api/vouchers', $payload, $this->idem('aging-stale'))->assertCreated()->json('ulid');
        $this->postJson('/api/sales/'.$first.'/payments', ['amount' => '41.0000', 'method' => 'cash'], $this->idem('aging-too-much'))->assertUnprocessable();
        $this->postJson('/api/sales/'.$first.'/payments', ['amount' => '40.0000', 'method' => 'cash'], $this->idem('aging-direct'))->assertCreated();
        $this->postJson('/api/vouchers/'.$stale.'/post')->assertStatus(409);
        $this->getJson($report)->assertOk()->assertJsonPath('data.0.balance', '10.0000');
        $this->getJson('/api/sales?due_only=1&customer_ulid='.$customerUlid)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.ulid', $second);
    }

    public function test_supplier_payment_allocation_and_unallocated_remainder(): void
    {
        $this->signInOwner('aging-supplier')->assertOk();
        $cash = $this->leafAccount('Supplier cash', 'AGE-CASH', '0010');
        $clearing = $this->leafAccount('Supplier clearing', 'AGE-CLEAR', '0060');
        BusinessSetting::query()->forTenant(app(TenantContext::class)->tenantId())
            ->update(['default_cash_account_id' => $cash->id, 'purchase_clearing_account_id' => $clearing->id]);
        $supplier = $this->postJson('/api/suppliers', ['code' => 'AGE-SUP', 'name' => 'Aging Supplier'])->assertCreated()->json('ulid');
        $product = $this->createProduct('Aging Purchase Product', '100.0000');
        $today = now()->toDateString();
        $invoice = $this->postJson('/api/purchases', [
            'supplier_ulid' => $supplier, 'warehouse_ulid' => $this->getJson('/api/auth/me')->assertOk()->json('warehouse.ulid'),
            'invoice_date' => $today, 'due_date' => $today,
        ])->assertCreated()->json('ulid');
        $this->postJson('/api/purchases/'.$invoice.'/lines', [
            'product_ulid' => $product->ulid, 'unit_ulid' => $this->unitUlid('PCS'), 'quantity' => '1.000000', 'unit_cost' => '100.0000',
        ])->assertCreated();
        $this->postJson('/api/purchases/'.$invoice.'/post')->assertOk();
        $leaf = Account::query()->where('code', 'AGE-SUP')->whereNotNull('supplier_id')->firstOrFail();
        $query = http_build_query(['account_ulid' => $leaf->ulid, 'type' => 'payment', 'entry_date' => $today, 'amount' => '70.0000']);
        $this->getJson('/api/vouchers/allocation-suggestions?'.$query)->assertOk()
            ->assertJsonPath('invoices.0.invoice_ulid', $invoice)->assertJsonPath('invoices.0.suggested_amount', '70.0000');
        $voucher = $this->postJson('/api/vouchers', [
            'type' => 'payment', 'entry_date' => $today, 'header_account_ulid' => $cash->ulid, 'lines' => [[
                'account_ulid' => $leaf->ulid, 'amount' => '70.0000', 'allocations' => [['invoice_ulid' => $invoice, 'amount' => '60.0000']],
            ]],
        ], $this->idem('aging-supplier-voucher'))->assertCreated()->json('ulid');
        $this->postJson('/api/vouchers/'.$voucher.'/post')->assertOk();
        $this->getJson('/api/reports/accounts/outstanding-balances?party_type=vendor&mode=current_future&q=Aging%20Supplier&as_of='.$today)
            ->assertOk()->assertJsonPath('data.0.balance', '30.0000')->assertJsonPath('data.0.current_due', '40.0000')
            ->assertJsonPath('data.0.unallocated_balance', '-10.0000');
        $this->getJson('/api/purchases/'.$invoice)->assertOk()->assertJsonPath('balance_payable', '40.0000');
        $this->postJson('/api/purchases/'.$invoice.'/payments', ['amount' => '41.0000', 'method' => 'cash'], $this->idem('aging-supplier-over'))->assertUnprocessable();
        $entry = JournalEntry::query()->where('ulid', $voucher)->firstOrFail();
        app(ReverseJournalEntryAction::class)->execute($entry, 'aging-supplier-reversal', 'Test reversal');
        $this->getJson('/api/reports/accounts/outstanding-balances?party_type=vendor&mode=current_future&q=Aging%20Supplier&as_of='.$today)
            ->assertOk()->assertJsonPath('data.0.balance', '100.0000')->assertJsonPath('data.0.current_due', '100.0000')
            ->assertJsonPath('data.0.unallocated_balance', '0.0000');
        $this->getJson('/api/purchases/'.$invoice)->assertOk()->assertJsonPath('balance_payable', '100.0000');
    }

    private function configureAccounts(): array
    {
        $cash = $this->leafAccount('AR TEST CASH', 'AR-100', '0010');
        $revenue = $this->leafAccount('AR TEST REVENUE', 'AR-200');
        $inventory = $this->leafAccount('AR TEST INVENTORY', 'AR-300');
        $cogs = $this->leafAccount('AR TEST COGS', 'AR-400');

        BusinessSetting::query()
            ->forTenant(app(TenantContext::class)->tenantId())
            ->update([
                'default_cash_account_id' => $cash->id,
                'sales_revenue_account_id' => $revenue->id,
                'inventory_account_id' => $inventory->id,
                'cogs_account_id' => $cogs->id,
            ]);

        return compact('cash', 'revenue', 'inventory', 'cogs');
    }

    private function leafAccount(string $name, string $code, ?string $typeCode = null): Account
    {
        $context = app(TenantContext::class);
        $type = AccountType::query()
            ->forTenant($context->tenantId())
            ->when($typeCode, fn ($q) => $q->where('code', $typeCode))->orderBy('id')
            ->firstOrFail();

        return Account::query()->create([
            'tenant_id' => $context->tenantId(),
            'code' => $code,
            'name' => $name,
            'account_type_id' => $type->id,
            'is_active' => true,
            'created_by' => $context->userId(),
        ]);
    }

    private function createProduct(string $name, string $price): Product
    {
        $response = $this->postJson('/api/products', [
            'name' => $name,
            'base_unit_ulid' => $this->unitUlid('PCS'),
            'prices' => [[
                'price_type' => 'retail',
                'amount' => $price,
            ]],
        ])->assertCreated();

        return Product::query()->where('ulid', $response->json('ulid'))->firstOrFail();
    }

    private function giveStock(Product $product, string $quantity, string $averageCost): void
    {
        $context = app(TenantContext::class);

        $balance = StockBalance::query()->firstOrCreate(
            [
                'tenant_id' => $product->tenant_id,
                'warehouse_id' => $context->warehouseId(),
                'product_id' => $product->id,
            ],
            [
                'branch_id' => $context->branchId(),
                'quantity' => '0.000000',
            ],
        );

        $balance->quantity = bcadd((string) $balance->quantity, $quantity, 6);
        $balance->average_cost = $averageCost;
        $balance->stock_value = bcmul((string) $balance->quantity, $averageCost, 4);
        $balance->save();
    }

    /** @return array<string,string> */
    private function idem(string $key): array
    {
        return ['Idempotency-Key' => $key];
    }

    private function unitUlid(string $code): string
    {
        $units = $this->getJson('/api/units')->assertOk()->json();

        foreach ($units as $unit) {
            if ($unit['code'] === $code) {
                return $unit['ulid'];
            }
        }

        $this->fail('Missing unit '.$code);
    }
}
