<?php

namespace App\Http\Controllers\Api\Sales;

use App\Actions\Sales\AmendSaleAction;
use App\Actions\Sales\CollectSalePaymentAction;
use App\Actions\Sales\CreateSaleAction;
use App\Authz\PermissionService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\AmendSaleRequest;
use App\Http\Requests\Sales\StoreSalePaymentRequest;
use App\Http\Requests\Sales\StoreSaleRequest;
use App\Http\Resources\Sales\SalePaymentResource;
use App\Http\Resources\Sales\SaleResource;
use App\Models\Account;
use App\Models\BusinessSetting;
use App\Models\PartyProfile;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\InvoiceVoucherAllocation;
use App\Enums\SaleStatus;
use App\Enums\SaleReturnStatus;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    public function index(Request $request, TenantContext $tenantContext): mixed
    {
        $this->authorize('viewAny', Sale::class);

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $allocatedQuery=InvoiceVoucherAllocation::postedQuery($tenantContext->tenantId(),$tenantContext->branchId())
            ->whereColumn('a.sale_id','sales.id')->selectRaw('COALESCE(SUM(a.amount),0)');
        $query = Sale::query()
            ->forTenant($tenantContext->tenantId())
            ->where('branch_id', $tenantContext->branchId())
            ->select('sales.*')
            ->with(['customer', 'salesmanParty', 'branch', 'warehouse', 'latestRevision'])
            ->withSum('payments as paid_amount', 'amount')
            ->withSum(['payments as cash_paid_amount'=>fn($q)=>$q->where('method','!=','credit')],'amount')
            ->addSelect(['voucher_allocated_amount'=>$allocatedQuery])
            ->selectRaw(
                "(SELECT COALESCE(SUM(COALESCE((
                    SELECT CAST(dr.after_snapshot->>'grand_total' AS NUMERIC)
                    FROM document_revisions dr
                    WHERE dr.tenant_id = sr.tenant_id
                      AND dr.document_type = 'sale_return'
                      AND dr.document_ulid = sr.ulid
                    ORDER BY dr.revision_number DESC
                    LIMIT 1
                ), sr.grand_total)), 0)
                FROM sale_returns sr
                WHERE sr.sale_id = sales.id
                  AND sr.tenant_id = sales.tenant_id
                  AND sr.status = ?) AS returned_amount",
                [SaleReturnStatus::Posted->value],
            )
            ->orderByDesc('sale_date')
            ->orderByDesc('id');

        if ($request->filled('customer_ulid')) {
            $query->whereHas('customer', fn ($q) => $q->where('ulid', (string) $request->string('customer_ulid')));
        }

        if ($request->filled('salesman_ulid')) {
            $query->whereHas(
                'salesmanParty',
                fn ($q) => $q->where('ulid', (string) $request->string('salesman_ulid'))
            );
        }

        if ($request->filled('status')) {
            $status = SaleStatus::tryFrom((string) $request->string('status'));

            if (! $status) {
                throw new ApiException('VALIDATION_ERROR', 'Invalid sale status filter.', 422);
            }

            $query->where('status', $status->value);
        }

        if ($request->filled('q')) {
            $term = trim((string) $request->string('q'));

            if ($term !== '') {
                $query->where(function ($saleQuery) use ($term): void {
                    $saleQuery
                        ->where('document_number', 'ilike', '%'.$term.'%')
                        ->orWhereHas('customer', function ($customerQuery) use ($term): void {
                            $customerQuery
                                ->where('code', 'ilike', '%'.$term.'%')
                                ->orWhere('name', 'ilike', '%'.$term.'%');
                        })
                        ->orWhereHas('salesmanParty', function ($salesmanQuery) use ($term): void {
                            $salesmanQuery
                                ->where('code', 'ilike', '%'.$term.'%')
                                ->orWhere('name', 'ilike', '%'.$term.'%');
                        });
                });
            }
        }

        if ($request->boolean('due_only')) {
            $query
                ->where('status', SaleStatus::Posted->value)
                ->whereRaw(
                    '(COALESCE((
                        SELECT CAST(dr.after_snapshot->>\'grand_total\' AS NUMERIC)
                        FROM document_revisions dr
                        WHERE dr.tenant_id = sales.tenant_id
                          AND dr.document_type = \'sale_invoice\'
                          AND dr.document_ulid = sales.ulid
                        ORDER BY dr.revision_number DESC
                        LIMIT 1
                    ), sales.grand_total) - COALESCE((
                        SELECT SUM(COALESCE((
                            SELECT CAST(dr2.after_snapshot->>\'grand_total\' AS NUMERIC)
                            FROM document_revisions dr2
                            WHERE dr2.tenant_id = sr.tenant_id
                              AND dr2.document_type = \'sale_return\'
                              AND dr2.document_ulid = sr.ulid
                            ORDER BY dr2.revision_number DESC
                            LIMIT 1
                        ), sr.grand_total))
                        FROM sale_returns sr
                        WHERE sr.sale_id = sales.id
                          AND sr.tenant_id = sales.tenant_id
                          AND sr.status = ?
                    ), 0)) > GREATEST(COALESCE((
                        SELECT SUM(sp.amount)
                        FROM sale_payments sp
                        WHERE sp.sale_id = sales.id
                          AND sp.tenant_id = sales.tenant_id
                    ), 0), COALESCE((
                        SELECT SUM(sp2.amount)
                        FROM sale_payments sp2
                        WHERE sp2.sale_id = sales.id AND sp2.tenant_id = sales.tenant_id AND sp2.method <> \'credit\'
                    ), 0) + ('.$allocatedQuery->toSql().'))',
                    [SaleReturnStatus::Posted->value,...$allocatedQuery->getBindings()],
                );
        }

        if ($request->filled('date_from')) {
            $query->whereDate('sale_date', '>=', (string) $request->string('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('sale_date', '<=', (string) $request->string('date_to'));
        }

        $page = $query->paginate($perPage);

        return [
            'data' => SaleResource::collection($page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function productWise(
        Request $request,
        TenantContext $tenantContext,
    ): array {
        $this->authorize('viewAny', Sale::class);

        $perPage = min(max($request->integer('per_page', 50), 1), 100);

        $query = SaleItem::query()
            ->forTenant($tenantContext->tenantId())
            ->whereHas('sale', function ($sale) use ($request, $tenantContext): void {
                $sale
                    ->where('branch_id', $tenantContext->branchId())
                    ->where('warehouse_id', $tenantContext->warehouseId())
                    ->where('status', SaleStatus::Posted->value);

                if ($request->filled('date_from')) {
                    $sale->whereDate('sale_date', '>=', (string) $request->string('date_from'));
                }

                if ($request->filled('date_to')) {
                    $sale->whereDate('sale_date', '<=', (string) $request->string('date_to'));
                }
            })
            ->with([
                'product.category',
                'sale.customer',
                'sale.salesmanParty',
                'unit',
            ])
            ->orderByDesc('id');

        if ($request->filled('q')) {
            $raw = trim((string) $request->string('q'));

            if ($raw !== '') {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $raw).'%';

                $query->where(function ($line) use ($term): void {
                    $line
                        ->whereHas('product', function ($product) use ($term): void {
                            $product
                                ->where('product_number', 'ilike', $term)
                                ->orWhere('name', 'ilike', $term)
                                ->orWhereHas('category', fn ($category) => $category->where('name', 'ilike', $term));
                        })
                        ->orWhereHas('sale', function ($sale) use ($term): void {
                            $sale
                                ->where('document_number', 'ilike', $term)
                                ->orWhereHas('customer', function ($customer) use ($term): void {
                                    $customer
                                        ->where('code', 'ilike', $term)
                                        ->orWhere('name', 'ilike', $term);
                                })
                                ->orWhereHas('salesmanParty', function ($salesman) use ($term): void {
                                    $salesman
                                        ->where('code', 'ilike', $term)
                                        ->orWhere('name', 'ilike', $term);
                                });
                        });
                });
            }
        }

        $page = $query->paginate($perPage);

        $data = collect($page->items())->map(function (SaleItem $line): array {
            return [
                'ulid' => $line->ulid,
                'sale_ulid' => $line->sale->ulid,
                'sale_number' => $line->sale->document_number,
                'sale_date' => $line->sale->sale_date?->toDateString(),
                'customer' => $line->sale->customer ? [
                    'ulid' => $line->sale->customer->ulid,
                    'name' => $line->sale->customer->name,
                ] : null,
                'salesman' => $line->sale->salesmanParty ? [
                    'ulid' => $line->sale->salesmanParty->ulid,
                    'name' => $line->sale->salesmanParty->name,
                ] : null,
                'product' => [
                    'ulid' => $line->product->ulid,
                    'product_number' => $line->product->product_number,
                    'name' => $line->product->name,
                ],
                'category' => $line->product->category ? [
                    'ulid' => $line->product->category->ulid,
                    'name' => $line->product->category->name,
                ] : null,
                'unit' => $line->unit ? [
                    'ulid' => $line->unit->ulid,
                    'code' => $line->unit->code,
                    'name' => $line->unit->name,
                ] : null,
                'line_kind' => $line->line_kind->value,
                'quantity_out' => $line->quantity,
                'amount' => $line->line_total,
            ];
        })->values();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function salesmen(TenantContext $tenantContext, PermissionService $permissions): array
    {
        abort_unless($permissions->can('sales.create') || $permissions->can('sales.view'), 403);

        return PartyProfile::query()
            ->forTenant($tenantContext->tenantId())
            ->where('is_active', true)
            ->whereHas('types', fn ($q) => $q->where('type', 'salesman'))
            ->orderBy('name')
            ->get()
            ->map(fn (PartyProfile $profile): array => [
                'ulid' => $profile->ulid,
                'code' => $profile->code,
                'name' => $profile->name,
                'address' => $profile->address,
                'mobile' => $profile->mobile ?: $profile->phone,
            ])
            ->all();
    }

    public function paymentAccounts(
        TenantContext $tenantContext,
        PermissionService $permissions,
    ): array {
        abort_unless(
            $permissions->can('sales.create') || $permissions->can('payments.create'),
            403,
        );

        $settings = BusinessSetting::query()
            ->forTenant($tenantContext->tenantId())
            ->first();

        $defaultCashId = $settings?->default_cash_account_id;

        return Account::query()
            ->forTenant($tenantContext->tenantId())
            ->where('is_active', true)
            ->whereHas('accountType', fn ($type) => $type
                ->where('is_cash', true)
                ->orWhere('is_bank', true)
                ->orWhereIn('code', ['0010', '0012']))
            ->with('accountType')
            ->orderBy('name')
            ->get()
            ->map(fn (Account $account): array => [
                'ulid' => $account->ulid,
                'code' => $account->code,
                'name' => $account->name,
                'is_cash' => (bool) ($account->accountType?->is_cash || $account->accountType?->code === '0010'),
                'is_bank' => (bool) ($account->accountType?->is_bank || $account->accountType?->code === '0012'),
                'is_default_cash' => $defaultCashId !== null && (int) $defaultCashId === (int) $account->id,
            ])
            ->values()
            ->all();
    }

    public function nextDocumentNumber(
        CreateSaleAction $create,
        PermissionService $permissions,
    ): array {
        abort_unless(
            $permissions->can('sales.create') || $permissions->can('sales.amend_posted'),
            403,
        );

        return [
            'document_number' => $create->previewNextDocumentNumber(),
        ];
    }

    public function store(
        StoreSaleRequest $request,
        CreateSaleAction $create,
        PermissionService $permissions,
    ): JsonResponse {
        $this->authorize('create', Sale::class);

        $hasInitialPayments =
            $request->has('initial_payment') ||
            (is_array($request->input('initial_payments')) && count($request->input('initial_payments')) > 0);

        if ($hasInitialPayments) {
            abort_unless($permissions->can('payments.create'), 403);
        }

        $idempotencyKey = (string) $request->header('Idempotency-Key', '');

        $sale = $create->execute($request->validated(), $idempotencyKey);

        return (new SaleResource($sale))->response()->setStatusCode(201);
    }

    public function show(string $saleUlid, TenantContext $tenantContext): SaleResource
    {
        $sale = $this->find($saleUlid, $tenantContext);
        $this->authorize('view', $sale);

        return new SaleResource(
            $sale->load([...CreateSaleAction::with(), 'payments', 'payments.account', 'latestRevision'])
        );
    }

    public function revisionLots(string $saleUlid, TenantContext $tenantContext, PermissionService $permissions,
        \App\Actions\Inventory\LotRevisionPlanner $planner, \App\Actions\Sales\BuildSaleEffectiveSnapshotAction $snapshots): array
    {
        $sale = $this->find($saleUlid,$tenantContext);
        $this->authorize('amend',$sale);
        abort_unless($permissions->can('inventory.view'),403);
        if ((int) $sale->warehouse_id !== $tenantContext->warehouseId()) {
            throw new ApiException('NOT_FOUND','Switch to the invoice warehouse to review lots.',404);
        }
        $before = $snapshots->current($sale);
        $quantities = [];
        foreach ($before['items'] ?? [] as $row) {
            $ulid = $row['product']['ulid'] ?? null;
            if ($ulid) {
                $quantities[$ulid] = bcadd($quantities[$ulid] ?? '0',(string) $row['stock_quantity'],6);
            }
        }
        $rows = [];
        foreach ($quantities as $ulid=>$quantity) {
            $product = \App\Models\Product::query()->forTenant($tenantContext->tenantId())->where('ulid',$ulid)->firstOrFail();
            $selection = $planner->saleSelection($tenantContext->warehouse(),$product,$sale->ulid,$quantity);
            if ($selection !== null) {
                $rows[] = ['product_ulid'=>$ulid,'quantity'=>$quantity,'lot_inputs'=>$selection];
            }
        }
        return ['data'=>$rows];
    }

    public function amend(
        AmendSaleRequest $request,
        string $saleUlid,
        TenantContext $tenantContext,
        AmendSaleAction $amend,
    ): SaleResource {
        $sale = $this->find($saleUlid, $tenantContext);
        $this->authorize('amend', $sale);

        $document = $amend->execute(
            $sale,
            $request->validated(),
            (string) $request->header('Idempotency-Key', ''),
        );

        return new SaleResource(
            $document->load([...CreateSaleAction::with(), 'payments', 'payments.account', 'latestRevision'])
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function payments(string $saleUlid, TenantContext $tenantContext): mixed
    {
        $sale = $this->find($saleUlid, $tenantContext);
        $this->authorize('view', $sale);

        return SalePaymentResource::collection(
            SalePayment::query()
                ->forTenant($tenantContext->tenantId())
                ->where('sale_id', $sale->id)
                ->orderBy('id')
                ->get()
        );
    }

    public function storePayment(
        StoreSalePaymentRequest $request,
        string $saleUlid,
        TenantContext $tenantContext,
        CollectSalePaymentAction $collect,
    ): JsonResponse {
        $sale = $this->find($saleUlid, $tenantContext);
        $this->authorize('createPayment', $sale);

        $payment = $collect->execute(
            $sale,
            $request->validated(),
            (string) $request->header('Idempotency-Key', ''),
        );

        return (new SalePaymentResource($payment))->response()->setStatusCode(201);
    }

    private function find(string $ulid, TenantContext $tenantContext): Sale
    {
        $sale = Sale::query()
            ->forTenant($tenantContext->tenantId())
            ->where('branch_id', $tenantContext->branchId())
            ->where('ulid', $ulid)
            ->first();

        if (! $sale) {
            throw new ApiException('NOT_FOUND', 'The requested resource was not found.', 404);
        }

        return $sale;
    }
}
