<?php

namespace App\Accounting;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\InvoiceVoucherAllocation;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/** Editable FIFO proposal, explicit draft selections, atomic posting check.
 * Allocations never create another journal posting.
 */
final class VoucherInvoiceAllocator
{
    public function __construct(private readonly TenantContext $context, private readonly InvoiceAging $aging) {}

    public function suggest(Account $account, string $voucherType, string $date, string $amount): array
    {
        $this->assertParty($account, $voucherType);
        $amount = $this->money($amount);
        $positions = $this->aging->one($this->context, $account, $date);
        $latest = collect($this->aging->one($this->context, $account, '9999-12-31')['invoices'])->keyBy('invoice_ulid');
        $remaining = $amount;
        $invoices = [];
        foreach ($positions['invoices'] as $invoice) {
            // A backdated voucher must also fit the currently posted balance,
            // including other later-dated settlements.
            $current = $latest->get($invoice['invoice_ulid'])['outstanding'] ?? '0.0000';
            $available = bccomp($current, $invoice['outstanding'], 4) < 0 ? $current : $invoice['outstanding'];
            if (bccomp($available, '0', 4) <= 0) {
                continue;
            }
            $suggested = bccomp($available, $remaining, 4) < 0 ? $available : $remaining;
            $remaining = bcsub($remaining, $suggested, 4);
            $invoices[] = $invoice + ['available' => $available, 'suggested_amount' => $suggested];
        }

        return ['invoices' => $invoices, 'unallocated_amount' => $remaining, 'amount' => $amount];
    }

    /** @param array<int,array{invoice_ulid:string,amount:string}> $inputs */
    public function saveDraftLine(JournalEntry $entry, JournalLine $line, Account $account, array $inputs): void
    {
        if ($inputs === []) {
            return;
        }
        if (! $entry->isDraft()) {
            throw new ApiException('DOCUMENT_POSTED', 'Posted voucher allocations are immutable.', 422);
        }
        $type = $entry->document_type === JournalEntry::DOCUMENT_RECEIVING_VOUCHER ? 'receiving' :
            ($entry->document_type === JournalEntry::DOCUMENT_PAYMENT_VOUCHER ? 'payment' : '');
        $this->assertParty($account, $type);
        $max = $type === 'receiving' ? (string) $line->credit : (string) $line->debit;
        $total = '0.0000';
        $seen = [];
        foreach ($inputs as $input) {
            $ulid = (string) ($input['invoice_ulid'] ?? '');
            if (isset($seen[$ulid])) {
                $this->invalid('An invoice cannot occur twice on the same voucher line.');
            }
            $seen[$ulid] = true;
            $amount = $this->money((string) ($input['amount'] ?? ''));
            $total = bcadd($total, $amount, 4);
            if (bccomp($total, $max, 4) > 0) {
                $this->invalid('Allocated amount cannot exceed the voucher detail amount.');
            }
            $invoice = $this->ownedInvoice($account, $type, $ulid, $entry->entry_date->toDateString());
            InvoiceVoucherAllocation::query()->create([
                'tenant_id' => $this->context->tenantId(), 'branch_id' => $this->context->branchId(),
                'journal_line_id' => $line->id, 'sale_id' => $type === 'receiving' ? $invoice->id : null,
                'purchase_invoice_id' => $type === 'payment' ? $invoice->id : null, 'amount' => $amount,
            ]);
        }
    }

    /** Caller holds draft voucher lock and the cashier lock. Lock the same
     * invoice rows as direct payments/amendments, in deterministic order.
     */
    public function validateForPost(JournalEntry $entry): void
    {
        $entry->loadMissing('lines.invoiceAllocations', 'lines.account.accountType');
        $rows = $entry->lines->flatMap(fn (JournalLine $line) => $line->invoiceAllocations->map(fn ($a) => [$line, $a]));
        if ($rows->isEmpty()) {
            return;
        }
        $type = $entry->document_type === JournalEntry::DOCUMENT_RECEIVING_VOUCHER ? 'receiving' :
            ($entry->document_type === JournalEntry::DOCUMENT_PAYMENT_VOUCHER ? 'payment' : '');
        $idField = $type === 'receiving' ? 'sale_id' : 'purchase_invoice_id';
        $model = $type === 'receiving' ? Sale::class : PurchaseInvoice::class;
        $locked = $model::query()->forTenant($this->context->tenantId())->where('branch_id', $this->context->branchId())
            ->whereIn('id', $rows->map(fn ($row) => $row[1]->{$idField})->unique()->filter()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $accounts = collect();
        $byInvoice = [];
        $byLine = [];
        foreach ($rows as [$line,$allocation]) {
            $account = $line->account;
            $this->assertParty($account, $type);
            $invoice = $locked->get($allocation->{$idField});
            if (! $invoice || (int) $allocation->tenant_id !== $this->context->tenantId()
                || (int) $allocation->branch_id !== $this->context->branchId()) {
                $this->invalid('An allocated invoice is no longer available.');
            }
            $this->assertInvoice($invoice, $account, $type, $entry->entry_date->toDateString());
            $accounts[$account->id] = $account;
            $key = $account->id.':'.$invoice->ulid;
            $byInvoice[$key] ??= ['account' => $account, 'ulid' => $invoice->ulid, 'amount' => '0.0000'];
            $byInvoice[$key]['amount'] = bcadd($byInvoice[$key]['amount'], (string) $allocation->amount, 4);
            $byLine[$line->id] = bcadd($byLine[$line->id] ?? '0.0000', (string) $allocation->amount, 4);
            $max = $type === 'receiving' ? (string) $line->credit : (string) $line->debit;
            if (bccomp($byLine[$line->id], $max, 4) > 0) {
                $this->invalid('Allocated amount exceeds the voucher detail amount.');
            }
        }
        $onDate = $this->aging->many($this->context, $accounts, $entry->entry_date->toDateString());
        $latest = $this->aging->many($this->context, $accounts, '9999-12-31');
        foreach ($byInvoice as $item) {
            $id = $item['account']->id;
            $asOf = collect($onDate[$id]['invoices'] ?? [])->firstWhere('invoice_ulid', $item['ulid']);
            $current = collect($latest[$id]['invoices'] ?? [])->firstWhere('invoice_ulid', $item['ulid']);
            if (! $asOf || ! $current || bccomp($item['amount'], $asOf['outstanding'], 4) > 0 || bccomp($item['amount'], $current['outstanding'], 4) > 0) {
                throw new ApiException('INVOICE_ALLOCATION_STALE', 'An invoice balance has changed. Refresh the FIFO suggestion or review the manual allocation before posting.', 409);
            }
        }
    }

    private function ownedInvoice(Account $account, string $type, string $ulid, string $date): Sale|PurchaseInvoice
    {
        $model = $type === 'receiving' ? Sale::class : PurchaseInvoice::class;
        $invoice = $model::query()->forTenant($this->context->tenantId())->where('branch_id', $this->context->branchId())
            ->where('ulid', $ulid)->first();
        if (! $invoice) {
            $this->invalid('The selected invoice is not available for this account and branch.');
        }
        $this->assertInvoice($invoice, $account, $type, $date);

        return $invoice;
    }

    private function assertInvoice(Sale|PurchaseInvoice $invoice, Account $account, string $type, string $date): void
    {
        $matches = $type === 'receiving' ? $invoice instanceof Sale && (int) $invoice->customer_id === (int) $account->customer_id && $invoice->sale_date && $invoice->sale_date->toDateString() <= $date
            : $invoice instanceof PurchaseInvoice && (int) $invoice->supplier_id === (int) $account->supplier_id && $invoice->invoice_date && $invoice->invoice_date->toDateString() <= $date;
        if (! $matches || $invoice->status->value !== 'posted') {
            $this->invalid('Select a posted invoice of this exact party dated on or before the voucher.');
        }
    }

    private function assertParty(?Account $account, string $type): void
    {
        if (! $account || (int) $account->tenant_id !== $this->context->tenantId() || ! $account->is_active) {
            $this->invalid('Select an active party account.');
        }
        $account->loadMissing('accountType');
        $valid = $type === 'receiving' ? $account->customer_id && $account->accountType?->normal_balance === 'debit'
            : ($type === 'payment' && $account->supplier_id && $account->accountType?->normal_balance === 'credit');
        if (! $valid) {
            $this->invalid('Only customer receiving and vendor payment detail lines support invoice allocation.');
        }
    }

    private function money(string $value): string
    {
        if (! preg_match('/^\d{1,16}(?:\.\d{1,4})?$/D', $value) || bccomp($value,'0',4) <= 0) {
            $this->invalid('Allocation amounts must be positive with at most four decimal places.');
        }

        return bcadd($value,'0',4);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['allocations' => $message]);
    }
}
