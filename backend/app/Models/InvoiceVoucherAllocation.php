<?php

namespace App\Models;

use App\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Fillable(['tenant_id', 'branch_id', 'journal_line_id', 'sale_id', 'purchase_invoice_id', 'amount'])]
final class InvoiceVoucherAllocation extends Model
{
    use Concerns\BelongsToTenant, HasPublicUlid;

    protected function casts(): array
    {
        return ['amount' => 'decimal:4'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class, 'journal_line_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    /** Posted, exact linked voucher allocations; a true reversal releases
     * the allocation at its own entry date, never on a partial return.
     */
    public static function postedQuery(int $tenantId, int $branchId, ?string $asOf = null): Builder
    {
        return DB::table('invoice_voucher_allocations as a')
            ->join('journal_lines as l', 'l.id', '=', 'a.journal_line_id')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('a.tenant_id', $tenantId)->where('a.branch_id', $branchId)
            ->where('l.tenant_id', $tenantId)->where('j.tenant_id', $tenantId)->where('j.branch_id', $branchId)
            ->where('j.status', 'posted')
            ->whereIn('j.document_type', [JournalEntry::DOCUMENT_RECEIVING_VOUCHER, JournalEntry::DOCUMENT_PAYMENT_VOUCHER])
            ->where(function ($q): void {
                $q->where(fn ($s) => $s->where('j.document_type', JournalEntry::DOCUMENT_RECEIVING_VOUCHER)->whereNotNull('a.sale_id'))
                    ->orWhere(fn ($p) => $p->where('j.document_type', JournalEntry::DOCUMENT_PAYMENT_VOUCHER)->whereNotNull('a.purchase_invoice_id'));
            })
            ->when($asOf, fn ($q) => $q->where('j.entry_date', '<=', $asOf))
            ->whereNotExists(function ($q) use ($tenantId, $branchId, $asOf): void {
                $q->selectRaw('1')->from('journal_entries as r')->whereColumn('r.reverses_journal_entry_id', 'j.id')
                    ->where('r.tenant_id', $tenantId)->where('r.branch_id', $branchId)->where('r.status', 'posted')
                    ->whereRaw("r.document_type = j.document_type || '_reversal'")
                    ->when($asOf, fn ($q) => $q->where('r.entry_date', '<=', $asOf));
            });
    }

    public static function saleCheckoutPaid(Sale $sale, ?string $legacyPaid = null, ?string $actualPaid = null, ?string $allocated = null): string
    {
        $legacyPaid ??= (string) $sale->payments()->sum('amount');
        $actualPaid ??= (string) $sale->payments()->where('method', '!=', 'credit')->sum('amount');
        $allocated ??= self::totalFor($sale);
        $settled = bcadd($actualPaid, $allocated, 4);

        return bccomp($legacyPaid, $settled, 4) > 0 ? bcadd($legacyPaid, '0', 4) : $settled;
    }

    public static function totalFor(Sale|PurchaseInvoice $invoice): string
    {
        return bcadd((string) self::postedQuery((int) $invoice->tenant_id, (int) $invoice->branch_id)
            ->where($invoice instanceof Sale ? 'a.sale_id' : 'a.purchase_invoice_id',$invoice->id)->sum('a.amount'), '0', 4);
    }
}
