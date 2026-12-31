<?php

namespace App\Http\Requests\Reports;

use App\Authz\PermissionService;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateSalesmanCommissionRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permissions = app(PermissionService::class);

        return $permissions->can('reports.accounting') && $permissions->can('settings.financial');
    }

    public function rules(): array
    {
        return [
            'commission_percent' => ['present', 'nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,8})?$/', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
