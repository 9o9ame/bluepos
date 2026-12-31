<?php

namespace App\Http\Controllers\Api\Reports;

use App\Authz\PermissionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\UpdateSalesmanCommissionRateRequest;
use App\Models\PartyProfile;
use App\Security\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class SalesmanCommissionRateController extends Controller
{
    /** Identity-only choices; configuration rates require both permissions. */
    public function options(TenantContext $context, PermissionService $permissions): array
    {
        abort_unless($permissions->can('reports.accounting'), 403);

        return ['data' => PartyProfile::query()->forTenant($context->tenantId())
            ->whereHas('types', fn ($q) => $q->where('type', 'salesman'))
            ->orderBy('name')->orderBy('ulid')->get(['ulid', 'code', 'name'])
            ->map(fn (PartyProfile $profile) => [
                'ulid' => $profile->ulid, 'name' => $profile->name, 'code' => $profile->code,
            ])->all()];
    }

    public function index(TenantContext $context, PermissionService $permissions): array
    {
        abort_unless($permissions->can('reports.accounting') && $permissions->can('settings.financial'), 403);

        return ['data' => PartyProfile::query()->forTenant($context->tenantId())
            ->where('is_active', true)
            ->whereHas('types', fn ($q) => $q->where('type', 'salesman'))
            ->orderBy('name')->orderBy('ulid')
            ->get(['ulid', 'code', 'name', 'commission_percent'])
            ->map(fn (PartyProfile $profile) => $this->resource($profile))->all()];
    }

    public function update(
        UpdateSalesmanCommissionRateRequest $request,
        string $salesmanUlid,
        TenantContext $context,
        AuditLogger $audit,
    ): array {
        return DB::transaction(function () use ($request, $salesmanUlid, $context, $audit): array {
            $profile = PartyProfile::query()->forTenant($context->tenantId())
                ->where('ulid', $salesmanUlid)
                ->where('is_active', true)
                ->whereHas('types', fn ($q) => $q->where('type', 'salesman'))
                ->lockForUpdate()->firstOrFail();

            $previous = $profile->commission_percent;
            $rate = $request->validated('commission_percent');
            $profile->commission_percent = $rate === null ? null : bcadd((string) $rate, '0', 8);
            if ($profile->isDirty('commission_percent')) {
                $profile->save();
                $audit->record('SALESMAN_COMMISSION_RATE_CHANGED', [
                    'resource_type' => 'party_profile',
                    'resource_ulid' => $profile->ulid,
                    'previous_percent' => $previous,
                    'new_percent' => $profile->commission_percent,
                ]);
            }

            return ['data' => $this->resource($profile)];
        });
    }

    private function resource(PartyProfile $profile): array
    {
        return [
            'ulid' => $profile->ulid,
            'name' => $profile->name,
            'code' => $profile->code,
            'commission_percent' => $profile->commission_percent,
        ];
    }
}
