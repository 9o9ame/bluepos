<?php

namespace App\Models;

use App\Enums\PriceType;
use App\Enums\SaleStatus;
use App\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'tenant_id',
    'branch_id',
    'warehouse_id',
    'customer_id',
    'customer_name',
    'customer_phone',
    'salesman_party_profile_id',
    'commission_percent',
    'document_number',
    'status',
    'sale_date',
    'due_date',
    'price_type',
    'subtotal',
    'discount_amount',
    'invoice_discount_percent',
    'invoice_discount_amount',
    'tax_amount',
    'grand_total',
    'notes',
    'idempotency_key',
    'created_by',
    'updated_by',
    'posted_at',
])]
class Sale extends Model
{
    use Concerns\BelongsToTenant, HasPublicUlid;

    protected $table = 'sales';

    protected $hidden = ['commission_percent'];

    protected function casts(): array
    {
        return [
            'status' => SaleStatus::class,
            'sale_date' => 'date',
            'due_date' => 'date',
            'price_type' => PriceType::class,
            'subtotal' => 'decimal:4',
            'discount_amount' => 'decimal:4',
            'invoice_discount_percent' => 'decimal:8',
            'commission_percent' => 'decimal:8',
            'invoice_discount_amount' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Sale $sale): void {
            if ($sale->isDirty('commission_percent')) {
                throw new \RuntimeException('Original sale commission rate is immutable.');
            }
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<PartyProfile, $this>
     */
    public function salesmanParty(): BelongsTo
    {
        return $this->belongsTo(PartyProfile::class, 'salesman_party_profile_id');
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    /**
     * @return HasMany<SalePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class, 'sale_id');
    }

    /**
     * @return HasMany<SaleReturn, $this>
     */
    public function saleReturns(): HasMany
    {
        return $this->hasMany(SaleReturn::class, 'sale_id');
    }


    /**
     * Latest immutable amendment snapshot for the logical invoice.
     *
     * @return HasOne<DocumentRevision, $this>
     */
    public function latestRevision(): HasOne
    {
        return $this->hasOne(DocumentRevision::class, 'document_ulid', 'ulid')
            ->where('document_type', 'sale_invoice')
            ->ofMany('revision_number', 'max');
    }
}
