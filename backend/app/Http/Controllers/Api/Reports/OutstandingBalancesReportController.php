<?php

namespace App\Http\Controllers\Api\Reports;

use App\Accounting\AccountBalanceCalculator;
use App\Accounting\InvoiceAging;
use App\Authz\PermissionService;
use App\Enums\JournalStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * As-of posted party ledger balances. This report never creates or modifies
 * party leaf accounts. Current/future due remains unavailable without
 * invoice-level due dates and settlement allocation.
 */
final class OutstandingBalancesReportController extends Controller
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AccountBalanceCalculator $calculator,
        private readonly InvoiceAging $aging,
    ) {}

    public function __invoke(Request $request, TenantContext $context): array
    {
        if (! $this->permissions->can('reports.accounting')) {
            throw new ApiException('FORBIDDEN', 'You are not allowed to view accounting reports.', 403);
        }

        $input = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'party_type' => ['required', Rule::in(['customer', 'vendor'])],
            'mode' => ['sometimes', Rule::in(['address', 'contact', 'current_future'])],
            'q' => ['sometimes', 'string', 'max:180'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $type = $input['party_type'];
        $canViewParty = $type === 'customer'
            ? $this->permissions->can('customers.view') || $this->permissions->can('customers.manage')
            : $this->permissions->can('suppliers.view') || $this->permissions->can('suppliers.manage');

        if (! $canViewParty) {
            throw new ApiException('FORBIDDEN', 'You are not allowed to view party details.', 403);
        }

        $query = Account::query()
            ->forTenant($context->tenantId())
            ->whereNotNull($type === 'customer' ? 'customer_id' : 'supplier_id')
            ->with(['accountType', 'customer', 'supplier'])
            ->orderBy('name')->orderBy('id');

        if (isset($input['q']) && trim($input['q']) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($input['q'])).'%';
            $query->where(fn ($q) => $q->where('name', 'ilike', $term)
                ->orWhere('code', 'ilike', $term));
        }

        $page = $query->paginate((int) ($input['per_page'] ?? 100));
        $ids = collect($page->items())->pluck('id')->all();
        $balances = $ids === [] ? collect() : DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.tenant_id', $context->tenantId())
            ->where('journal_entries.tenant_id', $context->tenantId())
            ->where('journal_entries.branch_id', $context->branchId())
            ->where('journal_entries.status', JournalStatus::Posted->value)
            ->where('journal_entries.entry_date', '<=', $input['as_of'])
            ->whereIn('journal_lines.account_id', $ids)
            ->selectRaw(
                'journal_lines.account_id, COALESCE(SUM(journal_lines.debit),0) AS debit,
                 COALESCE(SUM(journal_lines.credit),0) AS credit',
            )->groupBy('journal_lines.account_id')->get()->keyBy('account_id');

        $lastSales = collect();
        if ($type === 'customer') {
            $customerIds = collect($page->items())->pluck('customer_id')->filter()->all();
            if ($customerIds !== []) {
                $lastSales = DB::table('sales')
                    ->where('tenant_id', $context->tenantId())
                    ->where('branch_id', $context->branchId())
                    ->where('status', 'posted')
                    ->where('sale_date', '<=', $input['as_of'])
                    ->whereIn('customer_id', $customerIds)
                    ->selectRaw('customer_id, MAX(sale_date) AS last_sale_date')
                    ->groupBy('customer_id')->get()->keyBy('customer_id');
            }
        }

        // Receipt/payment dates are derived from posted journals only; a posted
        // reversal invalidates the original voucher. No invoice due dates are inferred.
        $receiptTypes = $type === 'customer'
            ? ['receiving_voucher', 'sale_payment']
            : ['payment_voucher', 'purchase_payment'];
        $entryAmountColumn = $type === 'customer' ? 'credit' : 'debit';
        $receipts = $ids === [] ? collect() : DB::table('journal_lines as receipt_lines')
            ->join('journal_entries as receipt_entries', 'receipt_entries.id', '=', 'receipt_lines.journal_entry_id')
            ->where('receipt_lines.tenant_id', $context->tenantId())
            ->where('receipt_entries.tenant_id', $context->tenantId())
            ->where('receipt_entries.branch_id', $context->branchId())
            ->where('receipt_entries.status', JournalStatus::Posted->value)
            ->where('receipt_entries.entry_date', '<=', $input['as_of'])
            ->whereIn('receipt_entries.document_type', $receiptTypes)
            ->whereNull('receipt_entries.reverses_journal_entry_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('journal_entries as reversal_entries')
                ->whereColumn('reversal_entries.reverses_journal_entry_id', 'receipt_entries.id')
                ->where('reversal_entries.tenant_id', $context->tenantId())
                ->where('reversal_entries.branch_id', $context->branchId())
                ->where('reversal_entries.status', JournalStatus::Posted->value)
                ->where('reversal_entries.entry_date', '<=', $input['as_of']))
            ->whereIn('receipt_lines.account_id', $ids)
            ->where('receipt_lines.'.$entryAmountColumn, '>', 0)
            ->selectRaw('receipt_lines.account_id, MAX(receipt_entries.entry_date) AS last_receipt_date,
                COALESCE(SUM(receipt_lines.'.$entryAmountColumn.'),0) AS received_total')
            ->groupBy('receipt_lines.account_id')->get()->keyBy('account_id');
        $asOfDate = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $input['as_of'])->startOfDay();

        $aging=($input['mode']??'address')==='current_future'?$this->aging->many($context,collect($page->items()),$input['as_of']):[];
        $pageTotal = '0.0000';
        $rows = collect($page->items())->map(function (Account $account) use ($balances, $lastSales, $receipts, $asOfDate, $type, $aging, &$pageTotal): array {
            $party = $type === 'customer' ? $account->customer : $account->supplier;
            $balance = $balances->get($account->id);
            $signed = $this->calculator->money($this->calculator->signedEffect(
                $account, (string) ($balance?->debit ?? '0'), (string) ($balance?->credit ?? '0'),
            ));
            $pageTotal = bcadd($pageTotal, $signed, 4);
            $receipt = $receipts->get($account->id);
            $lastReceipt = $receipt?->last_receipt_date
                ? \Carbon\CarbonImmutable::parse($receipt->last_receipt_date)->toDateString() : null;
            $daysSinceReceipt = $lastReceipt === null ? null
                : (int) \Carbon\CarbonImmutable::parse($lastReceipt)->diffInDays($asOfDate);

            $due=$aging[$account->id]??null;
            // If the party ledger aggregate and source reader disagree, do not
            // publish invented aging buckets. No historical adjustment occurs.
            $reconciled=$due!==null && bccomp($signed,$due['ledger_balance'],4)===0;
            $onlyUnknown=$reconciled && !collect($due['invoices'])->contains(fn($invoice)=>$invoice['due_date']!==null)
                && (bccomp($due['undated_due'],'0',4)!==0 || bccomp($due['unallocated_balance'],'0',4)!==0);
            return [
                'account_ulid' => $account->ulid,
                'party_ulid' => $party?->ulid,
                'code' => $party?->code ?? $account->code,
                'name' => $party?->name ?? $account->name,
                'address' => $party?->address ?? $account->address,
                'mobile' => $party?->mobile,
                'phone' => $party?->phone,
                'ntn' => $party?->ntn ?? $account->ntn,
                'license_number' => $party?->license_number,
                'license_expires_on' => $party?->license_expires_on?->format('Y-m-d'),
                'last_sale_date' => $type === 'customer'
                    ? $lastSales->get($account->customer_id)?->last_sale_date : null,
                'balance' => $signed,
                'last_receipt_date' => $lastReceipt,
                'days_since_receipt' => $daysSinceReceipt,
                'received_amount' => $receipt
                    ? bcadd((string) $receipt->received_total, '0', 4) : null,
                'current_due'=>$reconciled&&!$onlyUnknown?$due['current_due']:null,
                'future_due'=>$reconciled&&!$onlyUnknown?$due['future_due']:null,
                'undated_due'=>$reconciled?$due['undated_due']:null,
                'unallocated_balance'=>$reconciled?$due['unallocated_balance']:null,
                'open_invoices'=>$reconciled?$due['invoices']:[],
                'due_unavailable_reason'=>$reconciled
                    ? ((bccomp($due['undated_due'],'0',4)!==0||bccomp($due['unallocated_balance'],'0',4)!==0)
                        ? 'Undated invoices and unapplied ledger balances are shown separately; no historical allocation is inferred.' : null)
                    : 'Invoice sources cannot be reconciled to this exact account ledger.',
            ];
        })->values()->all();

        return ['data' => $rows, 'meta' => [
            'as_of' => $input['as_of'],
            'party_type' => $type,
            'mode' => $input['mode'] ?? 'address',
            'branch_ulid' => $context->branch()->ulid,
            'page_balance_total' => $pageTotal,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'limitations' => [
                'Balances use posted journal lines for the selected branch up to the as-of date.',
                'Current due includes verified open invoices due on or before the date; future due includes those due later.',
                'Undated invoice balances and unapplied ledger balances remain separate. No historic FIFO allocation is inferred.',
                'Page balance total is limited to the displayed page, not all parties.',
            ],
        ]];
    }
}
