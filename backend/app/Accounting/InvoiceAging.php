<?php

namespace App\Accounting;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\DocumentRevision;
use App\Models\InvoiceVoucherAllocation;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Invoice-level positions derived from actual posted, branch-scoped party
 * journal lines and explicitly allocated settlement vouchers. No inferred
 * historical due dates or retroactive FIFO allocation.
 */
final class InvoiceAging
{
    private const MAX_LINES = 30000;

    public function one(TenantContext $context, Account $account, string $asOf): array
    {
        return $this->many($context, collect([$account]), $asOf)[$account->id] ?? $this->empty();
    }

    /** @return array<int,array> internal account IDs are never returned by an API */
    public function many(TenantContext $context, Collection $accounts, string $asOf): array
    {
        $accounts = $accounts->filter(fn (Account $a) => (int) $a->tenant_id === $context->tenantId())->keyBy('id');
        if ($accounts->isEmpty()) {
            return [];
        }
        $tenant = $context->tenantId();
        $branch = $context->branchId();
        $lines = DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->leftJoin('journal_entries as reversed', function ($join) use ($tenant, $branch): void {
                $join->on('reversed.id', '=', 'j.reverses_journal_entry_id')
                    ->where('reversed.tenant_id', $tenant)->where('reversed.branch_id', $branch);
            })
            ->where('l.tenant_id', $tenant)->where('j.tenant_id', $tenant)->where('j.branch_id', $branch)
            ->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)->whereIn('l.account_id', $accounts->keys()->all())
            ->limit(self::MAX_LINES + 1)->get(['l.id', 'l.account_id', 'l.debit', 'l.credit', 'j.ulid as journal_ulid',
                'j.document_type', 'j.document_id', 'j.entry_date', 'reversed.ulid as reversed_ulid',
                'reversed.document_type as reversed_type', 'reversed.document_id as reversed_document_id']);
        $this->guard($lines->count());
        $allocations = InvoiceVoucherAllocation::postedQuery($tenant, $branch, $asOf)
            ->whereIn('l.account_id', $accounts->keys()->all())->limit(self::MAX_LINES + 1)
            ->get(['a.sale_id', 'a.purchase_invoice_id', 'a.amount', 'l.account_id']);
        $this->guard($allocations->count());

        $saleIds = [];
        $purchaseIds = [];
        $saleReturnIds = [];
        $purchaseReturnIds = [];
        $sources = [];
        foreach ($lines as $line) {
            $type = (string) $line->document_type;
            $sourceJournal = $line->journal_ulid;
            if (str_ends_with($type, '_reversal')) {
                // A genuine reversal references the exact original journal.
                $base = substr($type, 0, -strlen('_reversal'));
                if ($line->reversed_type !== $base || (int) $line->reversed_document_id !== (int) $line->document_id || ! $line->reversed_ulid) {
                    continue;
                }
                $type = $base;
                $sourceJournal = $line->reversed_ulid;
            }
            $id = (int) $line->document_id;
            if ($id <= 0) {
                continue;
            }
            if (in_array($type, ['sale_invoice', 'sale_invoice_amendment', 'sale_payment'], true)) {
                $saleIds[$id] = true;
            } elseif (in_array($type, ['purchase_invoice', 'purchase_invoice_amendment', 'purchase_payment'], true)) {
                $purchaseIds[$id] = true;
            } elseif (in_array($type, ['sale_return', 'sale_return_amendment', 'sale_return_refund'], true)) {
                $saleReturnIds[$id] = true;
            } elseif (in_array($type, ['purchase_return', 'purchase_return_amendment'], true)) {
                $purchaseReturnIds[$id] = true;
            } else {
                continue;
            }
            $sources[$line->id] = [$type, $id, $sourceJournal];
        }
        $saleReturns = SaleReturn::query()->forTenant($tenant)->where('branch_id', $branch)
            ->where('status', 'posted')->whereIn('id', array_keys($saleReturnIds))->get(['id', 'ulid', 'sale_id'])->keyBy('id');
        $purchaseReturns = PurchaseReturn::query()->forTenant($tenant)->where('branch_id', $branch)
            ->where('status', 'posted')->whereIn('id', array_keys($purchaseReturnIds))->get(['id', 'ulid', 'purchase_invoice_id'])->keyBy('id');
        foreach ($saleReturns as $return) {
            if ($return->sale_id) {
                $saleIds[(int) $return->sale_id] = true;
            }
        }
        foreach ($purchaseReturns as $return) {
            if ($return->purchase_invoice_id) {
                $purchaseIds[(int) $return->purchase_invoice_id] = true;
            }
        }
        $saleUlids = [];
        $purchaseUlids = [];
        $returnRevisions = [];
        // An amended purchase return can change its source invoice. Match the
        // exact revision journal, never the mutable latest association.
        $returnUlids = $saleReturns->pluck('ulid')->merge($purchaseReturns->pluck('ulid'))->unique()->all();
        if ($returnUlids !== []) {
            $revisions = DocumentRevision::query()->forTenant($tenant)->where('branch_id', $branch)
                ->whereIn('document_type', ['sale_return', 'purchase_return'])->whereIn('document_ulid', $returnUlids)->get();
            foreach ($revisions as $revision) {
                $snapshot = $revision->after_snapshot;
                $journal = $snapshot['_meta']['amendment_journal_ulid'] ?? null;
                if (! is_string($journal)) {
                    continue;
                }
                $kind = $revision->document_type === 'sale_return' ? 'customer' : 'vendor';
                $invoice = $snapshot[$kind === 'customer' ? 'original_sale' : 'original_purchase']['ulid'] ?? null;
                if (! is_string($invoice)) {
                    continue;
                }
                $returnRevisions[$journal] = [$kind, $revision->document_ulid, $invoice];
                if ($kind === 'customer') {
                    $saleUlids[$invoice] = true;
                } else {
                    $purchaseUlids[$invoice] = true;
                }
            }
        }
        foreach ($allocations as $row) {
            if ($row->sale_id) {
                $saleIds[(int) $row->sale_id] = true;
            }
            if ($row->purchase_invoice_id) {
                $purchaseIds[(int) $row->purchase_invoice_id] = true;
            }
        }
        $sales = Sale::query()->forTenant($tenant)->where('branch_id', $branch)->where('status', 'posted')
            ->where(fn ($q) => $q->whereIn('id', array_keys($saleIds))->orWhereIn('ulid', array_keys($saleUlids)))
            ->get(['id', 'ulid', 'customer_id', 'document_number', 'sale_date', 'due_date'])->keyBy('id');
        $purchases = PurchaseInvoice::query()->forTenant($tenant)->where('branch_id', $branch)->where('status', 'posted')
            ->where(fn ($q) => $q->whereIn('id', array_keys($purchaseIds))->orWhereIn('ulid', array_keys($purchaseUlids)))
            ->get(['id', 'ulid', 'supplier_id', 'document_number', 'invoice_date', 'due_date'])->keyBy('id');
        $saleByUlid = $sales->keyBy('ulid');
        $purchaseByUlid = $purchases->keyBy('ulid');
        $purchaseDue = [];
        if ($purchases->isNotEmpty()) {
            foreach (DocumentRevision::query()->forTenant($tenant)->where('branch_id', $branch)
                ->where('document_type', 'purchase_invoice')->whereIn('document_ulid', $purchaseByUlid->keys()->all())
                ->where('created_at', '<=', $asOf.' 23:59:59')->orderBy('revision_number')->get() as $revision) {
                if (array_key_exists('due_date', $revision->after_snapshot ?? [])) {
                    $purchaseDue[$revision->document_ulid] = $revision->after_snapshot['due_date'];
                }
            }
        }
        $groups = [];
        $ledger = [];
        $normal = [];
        foreach ($accounts as $account) {
            $account->loadMissing('accountType');
            $normal[$account->id] = $account->accountType?->normal_balance === 'credit' ? 'credit' : 'debit';
            $ledger[$account->id] = '0.0000';
            $groups[$account->id] = [];
        }
        foreach ($lines as $line) {
            $account = $accounts->get($line->account_id);
            if (! $account) {
                continue;
            }
            $signed = $normal[$account->id] === 'credit' ? bcsub((string) $line->credit, (string) $line->debit, 4) : bcsub((string) $line->debit, (string) $line->credit, 4);
            $ledger[$account->id] = bcadd($ledger[$account->id], $signed, 4);
            if (! isset($sources[$line->id])) {
                continue;
            }
            [$type,$id,$journal] = $sources[$line->id];
            $kind = str_starts_with($type, 'sale_') ? 'customer' : 'vendor';
            $invoice = null;
            $principal = false;
            if (in_array($type, ['sale_invoice', 'sale_invoice_amendment', 'sale_payment'], true)) {
                $invoice = $sales->get($id);
                $principal = $type !== 'sale_payment';
            } elseif (in_array($type, ['purchase_invoice', 'purchase_invoice_amendment', 'purchase_payment'], true)) {
                $invoice = $purchases->get($id);
                $principal = $type !== 'purchase_payment';
            } elseif ($type === 'sale_return_amendment' || $type === 'purchase_return_amendment') {
                $returned = $kind === 'customer' ? $saleReturns->get($id) : $purchaseReturns->get($id);
                $revision = $returnRevisions[$journal] ?? null;
                if ($returned && $revision && $revision[0] === $kind && $revision[1] === $returned->ulid) {
                    $invoice = $kind === 'customer' ? $saleByUlid->get($revision[2]) : $purchaseByUlid->get($revision[2]);
                }
            } elseif ($type === 'sale_return' || $type === 'sale_return_refund') {
                $return = $saleReturns->get($id);
                $invoice = $return ? $sales->get($return->sale_id) : null;
            } elseif ($type === 'purchase_return') {
                $return = $purchaseReturns->get($id);
                $invoice = $return ? $purchases->get($return->purchase_invoice_id) : null;
            }
            if (! $this->matches($account, $invoice, $kind, $normal[$account->id])) {
                continue;
            }
            $ulid = $invoice->ulid;
            $groups[$account->id][$ulid] ??= ['invoice' => $invoice, 'kind' => $kind, 'balance' => '0.0000', 'principal' => false];
            $groups[$account->id][$ulid]['balance'] = bcadd($groups[$account->id][$ulid]['balance'], $signed, 4);
            $groups[$account->id][$ulid]['principal'] = $groups[$account->id][$ulid]['principal'] || $principal;
        }
        foreach ($allocations as $row) {
            $invoice = $row->sale_id ? $sales->get($row->sale_id) : $purchases->get($row->purchase_invoice_id);
            $account = $accounts->get($row->account_id);
            $kind = $row->sale_id ? 'customer' : 'vendor';
            if (! $account || ! $this->matches($account, $invoice, $kind, $normal[$account->id])) {
                continue;
            }
            // Only a real posted principal can be aged; otherwise the voucher
            // stays an unapplied account balance on the ledger.
            if (isset($groups[$account->id][$invoice->ulid]) && $groups[$account->id][$invoice->ulid]['principal']) {
                $groups[$account->id][$invoice->ulid]['balance'] = bcsub($groups[$account->id][$invoice->ulid]['balance'], (string) $row->amount, 4);
            }
        }
        $result = [];
        foreach ($accounts as $id => $account) {
            $summary = $this->empty();
            $summary['ledger_balance'] = $ledger[$id];
            $open = '0.0000';
            foreach ($groups[$id] as $group) {
                if (! $group['principal'] || bccomp($group['balance'], '0', 4) <= 0) {
                    continue;
                }
                $invoice = $group['invoice'];
                $kind = $group['kind'];
                $due = $kind === 'customer' ? $invoice->due_date?->toDateString() :
                    (array_key_exists($invoice->ulid, $purchaseDue) ? $purchaseDue[$invoice->ulid] : $invoice->due_date?->toDateString());
                $due = is_string($due) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $due) ? $due : null;
                $date = $kind === 'customer' ? $invoice->sale_date?->toDateString() : $invoice->invoice_date?->toDateString();
                $amount = $group['balance'];
                $bucket = $due === null ? 'undated_due' : ($due <= $asOf ? 'current_due' : 'future_due');
                $summary[$bucket] = bcadd($summary[$bucket], $amount, 4);
                $open = bcadd($open, $amount, 4);
                $summary['invoices'][] = ['invoice_ulid' => $invoice->ulid, 'document_number' => $invoice->document_number,
                    'invoice_date' => $date, 'due_date' => $due, 'outstanding' => $amount, 'party_type' => $kind];
            }
            usort($summary['invoices'], fn ($a, $b) => strcmp($a['invoice_date'] ?? '', $b['invoice_date'] ?? '') ?: strcmp($a['invoice_ulid'], $b['invoice_ulid']));
            $summary['unallocated_balance'] = bcsub($ledger[$id], $open, 4);
            $result[$id] = $summary;
        }

        return $result;
    }

    private function matches(Account $account, ?object $invoice, string $kind, string $normal): bool
    {
        if (! $invoice) {
            return false;
        }

        return $kind === 'customer' ? $normal === 'debit' && $account->customer_id && (int) $invoice->customer_id === (int) $account->customer_id
            : $normal === 'credit' && $account->supplier_id && (int) $invoice->supplier_id === (int) $account->supplier_id;
    }

    private function empty(): array
    {
        return ['invoices' => [], 'ledger_balance' => '0.0000', 'current_due' => '0.0000', 'future_due' => '0.0000',
            'undated_due' => '0.0000', 'unallocated_balance' => '0.0000'];
    }

    private function guard(int $count): void
    {
        if ($count > self::MAX_LINES) {
            throw new ApiException('REPORT_TOO_LARGE','Narrow the party search for invoice aging; no balances were truncated.',422);
        }
    }
}
