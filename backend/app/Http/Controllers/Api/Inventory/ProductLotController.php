<?php

namespace App\Http\Controllers\Api\Inventory;

use App\Actions\Inventory\ActivateProductLotTrackingAction;
use App\Actions\Inventory\ProductLotAllocator;
use App\Authz\PermissionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ActivateProductLotTrackingRequest;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class ProductLotController extends Controller
{
    public function show(string $productUlid, Request $request, TenantContext $context, ProductLotAllocator $allocator, PermissionService $permissions): array
    {
        abort_unless($permissions->can('inventory.view') || $permissions->can('inventory.adjust') || $permissions->can('inventory.opening_balance.edit'), 403);
        $product = Product::query()->forTenant($context->tenantId())->where('ulid', $productUlid)->firstOrFail();
        $warehouse = $context->warehouse();
        $balance = StockBalance::query()->forTenant($context->tenantId())->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->first();
        $active = (bool) $balance?->lot_activation_movement_id;
        if ($active) {
            $allocator->assertProjection($balance);
        }
        $last = $balance?->last_movement_id
            ? StockMovement::query()->forTenant($context->tenantId())->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product->id)->whereKey($balance->last_movement_id)->value('ulid')
            : null;
        $lots = $active ? $allocator->batches($context->tenantId(), $warehouse->id, $product->id)
            ->when(! $request->boolean('include_zero'), fn ($query) => $query->where('quantity', '>', 0))->orderByRaw('expiry_date ASC NULLS LAST')->orderBy('ulid')->limit(501)->get() : collect();
        if ($lots->count() > 500) {
            abort(422, 'Too many lots for this selection.');
        }

        return [
            'product_ulid' => $product->ulid, 'warehouse_ulid' => $warehouse->ulid,
            'active' => $active, 'activation_enabled' => (bool) config('inventory.lot_activation_enabled') && $permissions->can('inventory.adjust'),
            'track_batch' => (bool) $product->track_batch, 'track_expiry' => (bool) $product->track_expiry,
            'quantity' => (string) ($balance?->quantity ?? '0.000000'),
            'unclassified_quantity' => $active ? '0.000000' : (string) ($balance?->quantity ?? '0.000000'),
            'last_movement_ulid' => $last,
            'lots' => $lots->map(fn ($lot) => [
                'ulid' => $lot->ulid, 'batch_number' => $lot->batch_number,
                'expiry_date' => $lot->expiry_date?->toDateString(), 'quantity' => (string) $lot->quantity,
                'eligible' => ! $lot->expiry_date || $lot->expiry_date->toDateString() >= now()->toDateString(),
            ])->values(),
        ];
    }

    public function activate(string $productUlid, ActivateProductLotTrackingRequest $request, TenantContext $context, ActivateProductLotTrackingAction $action): array
    {
        $product = Product::query()->forTenant($context->tenantId())->where('ulid', $productUlid)->firstOrFail();
        $action->execute($product, $request->validated(), trim((string) $request->header('Idempotency-Key')));
        return ['active' => true, 'product_ulid' => $product->ulid];
    }
}
