<?php

namespace App\Http\Requests\Inventory;

use App\Authz\PermissionService;
use Illuminate\Foundation\Http\FormRequest;

class ActivateProductLotTrackingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(PermissionService::class)->can('inventory.adjust');
    }

    public function rules(): array
    {
        return [
            'expected_last_movement_ulid' => ['nullable', 'string', 'size:26'],
            'physical_count_verified' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'max:500'],
            'lots' => ['present', 'array', 'max:250'],
            'lots.*.batch_number' => ['nullable', 'string', 'max:100'],
            'lots.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lots.*.quantity' => ['required', 'string'],
        ];
    }
}
