<?php

namespace App\Attendance;

use App\Enums\BranchAccess;
use App\Enums\MembershipStatus;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Builder;

final class AttendanceMemberships
{
    /** Use existing tenant staff identity and actual branch access; never infer
     * employee identity from a matching name or user ID from another tenant.
     */
    public function eligible(int $tenantId, int $branchId): Builder
    {
        return Membership::query()->where('tenant_id', $tenantId)->where('status', MembershipStatus::Active->value)
            ->where(function ($q) use ($tenantId, $branchId) {
                $q->whereHas('roles', fn ($roles) => $roles->where('roles.tenant_id', $tenantId)->where('roles.is_active', true)->where('roles.branch_access', BranchAccess::AllBranches->value))
                    ->orWhere(fn ($selected) => $selected->whereHas('roles', fn ($roles) => $roles->where('roles.tenant_id', $tenantId)->where('roles.is_active', true)->where('roles.branch_access', BranchAccess::SelectedBranches->value))->whereHas('branches', fn ($branches) => $branches->where('branches.tenant_id', $tenantId)->where('branches.id', $branchId)));
            });
    }
}
