<?php

namespace App\Http\Controllers\Api\Reports;

use App\Authz\PermissionService;
use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Models\StockBalance;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class ExpiryStockReportController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, PermissionService $permissions): array
    {
        abort_unless($permissions->can('reports.inventory'), 403);
        $input = $request->validate([
            'horizon_days' => ['required', 'integer', 'min:1', 'max:7300'],
            'include_expired' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:180'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $tenant = $context->tenantId();
        $warehouse = $context->warehouseId();
        $today = now()->toDateString();
        // Laravel validates URL query integers but leaves their values as strings.
        $horizonDays = (int) $input['horizon_days'];
        $perPage = (int) ($input['per_page'] ?? 100);
        $pageNumber = (int) ($input['page'] ?? 1);
        // Refuse a misleading report if any activated position does not reconcile.
        $drift = StockBalance::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->whereNotNull('lot_activation_movement_id')->whereRaw(
                'stock_balances.quantity <> (SELECT COALESCE(SUM(quantity),0) FROM product_batches WHERE product_batches.tenant_id = stock_balances.tenant_id AND product_batches.warehouse_id = stock_balances.warehouse_id AND product_batches.product_id = stock_balances.product_id)'
            )->exists();
        if ($drift) {
            throw new \App\Exceptions\ApiException('LOT_RECONCILIATION_REQUIRED', 'Lot inventory does not reconcile; review stock before reporting.', 409);
        }
        $query = ProductBatch::query()->forTenant($tenant)->where('warehouse_id', $warehouse)
            ->where('branch_id', $context->branchId())->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')->where('expiry_date', '<=', now()->addDays($horizonDays)->toDateString())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('stock_balances')
                ->whereColumn('stock_balances.tenant_id', 'product_batches.tenant_id')
                ->whereColumn('stock_balances.warehouse_id', 'product_batches.warehouse_id')
                ->whereColumn('stock_balances.product_id', 'product_batches.product_id')
                ->whereNotNull('lot_activation_movement_id'))
            ->with('product')->orderBy('expiry_date')->orderBy('ulid');
        if (! (bool) ($input['include_expired'] ?? false)) {
            $query->where('expiry_date', '>=', $today);
        }
        if (! empty($input['q'])) {
            $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $input['q']).'%';
            $query->where(fn ($q) => $q->where('batch_number', 'ilike', $needle)
                ->orWhereHas('product', fn ($p) => $p->forTenant($tenant)->where(fn ($p) =>
                    $p->where('name', 'ilike', $needle)->orWhere('product_number', 'ilike', $needle))));
        }
        $page = $query->paginate($perPage, ['*'], 'page', $pageNumber);
        return [
            'data' => $page->getCollection()->map(fn ($lot) => [
                'ulid' => $lot->ulid, 'product' => ['ulid' => $lot->product->ulid, 'name' => $lot->product->name,
                    'product_number' => $lot->product->product_number],
                'batch_number' => $lot->batch_number, 'expiry_date' => $lot->expiry_date->toDateString(),
                'remaining_quantity' => (string) $lot->quantity, 'expired' => $lot->expiry_date->toDateString() < $today,
            ])->values(),
            'meta' => ['report_date' => $today, 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'total' => $page->total(), 'warehouse_ulid' => $context->warehouse()->ulid,
                'limitation' => 'Current remaining stock in activated and verified expiry lots only; legacy unclassified stock is excluded.'],
        ];
    }
}
