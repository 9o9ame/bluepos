<?php

namespace App\Http\Controllers\Api\Reports;

use App\Authz\PermissionService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Reports\PostedStockTradeValues;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Signed stock activity from the existing posted stock movement history. */
final class StockActivityBetweenDatesController extends Controller
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly PostedStockTradeValues $tradeValues,
    ) {}

    public function __invoke(Request $request, TenantContext $context): array
    {
        if (! $this->permissions->can('reports.inventory')) {
            throw new ApiException('FORBIDDEN', 'You are not allowed to view inventory reports.', 403);
        }

        $input = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'q' => ['sometimes', 'string', 'max:180'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'view' => ['sometimes', 'in:summary,documents,sales_stock'],
            'include_sales_values' => ['sometimes', 'boolean'],
        ]);
        $from = CarbonImmutable::createFromFormat('Y-m-d', $input['from_date'])->startOfDay();
        $to = CarbonImmutable::createFromFormat('Y-m-d', $input['to_date'])->endOfDay();
        $canViewCost = $this->permissions->can('inventory.view');
        if (($input['view'] ?? 'summary') === 'documents') {
            return $this->documentMovements($input, $context, $from, $to, $canViewCost);
        }


        $salesStock = ($input['view'] ?? 'summary') === 'sales_stock';
        $canViewRevenue = $salesStock && $this->permissions->can('reports.accounting');
        $trade = [];
        if ($canViewRevenue) {
            $trade = $this->tradeValues->read($context, $from, $to, $this->matchedProducts($context, $input))['products'];
        }

        $movements = DB::table('stock_movements')
            ->where('tenant_id', $context->tenantId())
            ->where('branch_id', $context->branchId())
            ->where('warehouse_id', $context->warehouseId())
            ->where('occurred_at', '<=', $to)
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN occurred_at < ? THEN quantity ELSE 0 END), 0) AS opening,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('purchase','purchase_amendment') THEN quantity ELSE 0 END), 0) AS purchases,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('purchase_return','purchase_return_amendment') THEN -quantity ELSE 0 END), 0) AS purchase_returns,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('sale','sale_amendment') THEN -quantity ELSE 0 END), 0) AS sales,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('sale_return','sale_return_amendment') THEN quantity ELSE 0 END), 0) AS sale_returns,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type NOT IN (
                   'purchase','purchase_amendment','purchase_return','purchase_return_amendment',
                   'sale','sale_amendment','sale_return','sale_return_amendment'
                 ) THEN quantity ELSE 0 END), 0) AS other_movements,
                 COALESCE(SUM(quantity), 0) AS closing,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('purchase','purchase_amendment') THEN total_cost ELSE 0 END), 0) AS purchase_cost,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('purchase_return','purchase_return_amendment') THEN total_cost ELSE 0 END), 0) AS purchase_return_cost,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('sale','sale_amendment') THEN total_cost ELSE 0 END), 0) AS sale_cost,
                 COALESCE(SUM(CASE WHEN occurred_at >= ? AND movement_type IN ('sale_return','sale_return_amendment') THEN total_cost ELSE 0 END), 0) AS sale_return_cost,
                 COALESCE(SUM(total_cost), 0) AS closing_cost,
                 COALESCE(SUM(CASE WHEN total_cost IS NULL THEN 1 ELSE 0 END), 0) AS missing_cost_count",
                [$from, $from, $from, $from, $from, $from, $from, $from, $from, $from],
            );

        $query = Product::query()->forTenant($context->tenantId());
        if ($salesStock && $canViewRevenue && $trade !== []) {
            // Include source-only products with missing movements so the
            // statement never silently omits unreconciled revenue.
            $query->leftJoinSub($movements, 'activity', fn ($join) => $join->on('activity.product_id', '=', 'products.id'))
                ->where(fn ($q) => $q->whereNotNull('activity.product_id')->orWhereIn('products.id', array_keys($trade)));
        } else {
            $query->joinSub($movements, 'activity', fn ($join) => $join->on('activity.product_id', '=', 'products.id'));
        }
        $query->leftJoin('categories', function ($join) use ($context): void {
                $join->on('categories.id', '=', 'products.category_id')
                    ->where('categories.tenant_id', '=', $context->tenantId());
            })
            ->select([
                'products.id', 'products.ulid', 'products.product_number', 'products.sku', 'products.name',
                'categories.ulid AS category_ulid', 'categories.name AS category_name',
                'activity.opening', 'activity.purchases', 'activity.purchase_returns',
                'activity.sales', 'activity.sale_returns', 'activity.other_movements', 'activity.closing',
                'activity.purchase_cost', 'activity.purchase_return_cost', 'activity.sale_cost',
                'activity.sale_return_cost', 'activity.closing_cost', 'activity.missing_cost_count',
            ]);

        $this->applySearch($query, $input);

        $columns = ['opening', 'purchases', 'purchase_returns', 'sales', 'sale_returns', 'other_movements', 'closing'];
        $selects = implode(', ', array_map(fn ($column) => 'COALESCE(SUM('.$column.'),0) AS '.$column, $columns));
        $totals = DB::query()->fromSub((clone $query)->reorder()->toBase(), 'filtered_products')
            ->selectRaw($selects)->first();
        // Group the same filtered product-level movement summary into category
        // subtotals. Keep all pages in scope; never add a parallel stock ledger.
        $categoryRows = DB::query()
            ->fromSub((clone $query)->reorder()->toBase(), 'filtered_category_products')
            ->selectRaw('category_ulid, category_name, COUNT(*) AS products, '.$selects)
            ->groupBy('category_ulid', 'category_name')
            ->orderBy('category_name')
            ->get();
        $categoryTotals = $categoryRows->map(function ($row) use ($columns): array {
            $summary = [
                'category_ulid' => $row->category_ulid,
                'category' => $row->category_name ?? 'Unassigned',
                'products' => (int) $row->products,
            ];
            foreach ($columns as $column) {
                $summary[$column] = bcadd((string) $row->{$column}, '0', 6);
            }

            return $summary;
        })->all();
        $costColumns = ['purchase_cost', 'purchase_return_cost', 'sale_cost', 'sale_return_cost', 'closing_cost'];
        $costTotals = $canViewCost ? DB::query()
            ->fromSub((clone $query)->reorder()->toBase(), 'filtered_cost_products')
            ->selectRaw('COALESCE(SUM(CASE WHEN missing_cost_count IS NULL THEN 1 ELSE missing_cost_count END),0) AS missing_count, '
                .implode(', ', array_map(fn ($c) => 'COALESCE(SUM('.$c.'),0) AS '.$c, $costColumns)))
            ->first() : null;
        $page = $query->orderBy('products.product_number')->orderBy('products.id')
            ->paginate((int) ($input['per_page'] ?? 100));

        $rows = collect($page->items())->map(function (Product $product) use ($columns, $costColumns, $canViewCost, $salesStock, $canViewRevenue, $trade): array {
            $row = ['product' => [
                'ulid' => $product->ulid,
                'product_number' => $product->product_number,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->getAttribute('category_name'),
            ]];
            foreach ($columns as $column) {
                $row[$column] = bcadd((string) ($product->getAttribute($column) ?? '0'), '0', 6);
            }
            foreach ($costColumns as $column) {
                $row[$column] = $canViewCost && $product->getAttribute('missing_cost_count') !== null && (int) $product->getAttribute('missing_cost_count') === 0
                    ? bcadd((string) $product->getAttribute($column), '0', 4)
                    : null;
            }
            if ($salesStock) {
                foreach (['sale_value','sale_return_value','net_sale_value','purchase_value','purchase_return_value','net_purchase_value'] as $field) {
                    $row[$field] = $canViewRevenue ? (isset($trade[$product->id]) ? $trade[$product->id][$field] : '0.0000') : null;
                }
            }
            return $row;
        })->values()->all();

        $grand = [];
        foreach ($columns as $column) {
            $grand[$column] = bcadd((string) ($totals?->{$column} ?? '0'), '0', 6);
        }

        foreach ($costColumns as $column) {
            $grand[$column] = $canViewCost && (int) ($costTotals?->missing_count ?? 0) === 0
                ? bcadd((string) ($costTotals?->{$column} ?? '0'), '0', 4)
                : null;
        }

        if ($salesStock) {
            foreach (['sale_value','sale_return_value','net_sale_value','purchase_value','purchase_return_value','net_purchase_value'] as $field) {
                $grand[$field] = $canViewRevenue ? '0.0000' : null;
                if (! $canViewRevenue) continue;
                foreach ($trade as $values) {
                    if ($values[$field] === null) { $grand[$field] = null; break; }
                    $grand[$field] = bcadd($grand[$field], $values[$field], 4);
                }
            }
        }
        return ['data' => $rows, 'meta' => [
            'from_date' => $input['from_date'], 'to_date' => $input['to_date'],
            'warehouse' => ['ulid' => $context->warehouse()->ulid, 'name' => $context->warehouse()->name],
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'total' => $page->total(), 'per_page' => $page->perPage(), 'totals' => $grand,
            'category_totals' => $categoryTotals,
            'definition' => 'Signed posted quantities: closing = opening + purchases - purchase returns - sales + sale returns + other movements.',
            ...($salesStock ? ['sales_value_basis' => $canViewRevenue
                ? 'Sales and returns exclude tax and include allocated invoice discounts. Purchase line values exclude tax, invoice-level charges, further discounts and round-off. Original document-date postings plus signed amendment deltas on the revision date; unavailable where the posted source and movement cannot be reconciled.'
                : 'Sales values are restricted without reports.accounting permission.'] : []),
            'cost_basis' => 'Cost columns are signed historical stock-movement costs, not sale revenue or invoice selling amounts; null when any movement cost is missing or the user lacks cost permission.',
        ]];
    }

    private function matchedProducts(TenantContext $context, array $input): \Illuminate\Support\Collection
    {
        $products = Product::query()->forTenant($context->tenantId());
        $this->applySearch($products, $input);
        $matched = $products->limit(20001)->get(['id','ulid']);
        if ($matched->count() > 20000) {
            throw new ApiException('REPORT_TOO_LARGE', 'Narrow the product search for the sales-value statement.', 422);
        }
        return $matched;
    }

    private function applySearch($query, array $input): void
    {
        if (isset($input['q']) && trim($input['q']) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($input['q'])).'%';
            $query->where(fn ($q) => $q->where('products.name', 'ilike', $term)
                ->orWhere('products.sku', 'ilike', $term)
                ->orWhere('products.product_number', 'ilike', $term));
        }

    }

    /**
     * Actual document-linked movement rows, rather than aggregated product rows.
     * Inventory costs are NEVER sale revenue. The source record stays immutable.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function documentMovements(
        array $input,
        TenantContext $context,
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $canViewCost,
    ): array {
        $query = DB::table('stock_movements as m')
            ->join('products as p', function ($join) use ($context): void {
                $join->on('p.id', '=', 'm.product_id')
                    ->where('p.tenant_id', '=', $context->tenantId());
            })
            ->where('m.tenant_id', $context->tenantId())
            ->where('m.branch_id', $context->branchId())
            ->where('m.warehouse_id', $context->warehouseId())
            ->whereBetween('m.occurred_at', [$from, $to]);

        if (isset($input['q']) && trim($input['q']) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($input['q'])).'%';
            $query->where(fn ($q) => $q->where('p.name', 'ilike', $term)
                ->orWhere('p.sku', 'ilike', $term)
                ->orWhere('p.product_number', 'ilike', $term));
        }

        $page = $query->select([
            'm.ulid AS movement_ulid',
            'm.occurred_at',
            'm.movement_type',
            'm.reference_type',
            'm.reference_ulid',
            'm.reference_line_ulid',
            'm.quantity',
            'm.total_cost',
            'p.ulid AS product_ulid',
            'p.product_number',
            'p.sku',
            'p.name AS product_name',
        ])->orderBy('m.occurred_at')->orderBy('m.id')
            ->paginate((int) ($input['per_page'] ?? 100));

        $includeSales = (bool) ($input['include_sales_values'] ?? false);
        $canViewSales = $includeSales && $this->permissions->can('reports.accounting');
        $movementValues = $canViewSales
            ? $this->tradeValues->read($context, $from, $to, $this->matchedProducts($context, $input))['movement_values']
            : [];

        return [
            'data' => collect($page->items())->map(static fn ($movement): array => [
                'movement_ulid' => $movement->movement_ulid,
                'occurred_at' => $movement->occurred_at,
                'movement_type' => $movement->movement_type,
                'reference_type' => $movement->reference_type,
                'reference_ulid' => $movement->reference_ulid,
                'reference_line_ulid' => $movement->reference_line_ulid,
                'product' => [
                    'ulid' => $movement->product_ulid,
                    'product_number' => $movement->product_number,
                    'sku' => $movement->sku,
                    'name' => $movement->product_name,
                ],
                'quantity' => bcadd((string) $movement->quantity, '0', 6),
                'movement_cost' => $canViewCost && $movement->total_cost !== null
                    ? bcadd((string) $movement->total_cost, '0', 4) : null,
                ...($includeSales ? ['net_sales_impact' => $canViewSales && str_starts_with($movement->movement_type,'sale') ? ($movementValues[$movement->movement_ulid] ?? null) : null,
                    'net_purchase_impact' => $canViewSales && str_starts_with($movement->movement_type,'purchase') ? ($movementValues[$movement->movement_ulid] ?? null) : null] : []),
            ])->all(),
            'meta' => [
                'view' => 'documents',
                'from_date' => $input['from_date'],
                'to_date' => $input['to_date'],
                'warehouse' => [
                    'ulid' => $context->warehouse()->ulid,
                    'name' => $context->warehouse()->name,
                ],
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'cost_basis' => 'Signed stock movement cost, not document selling amount. Hidden without inventory.view.',
                ...($includeSales ? ['sales_value_basis' => $canViewSales
                    ? 'Signed tax-exclusive sale/return and purchase product-line values from exact posted sources. Purchase header charges, reductions and round-off are excluded. Price-only revisions without stock movements are in the Sales & Stock Statement.'
                    : 'Sales values are restricted without reports.accounting permission.'] : []),
            ],
        ];
    }

}
