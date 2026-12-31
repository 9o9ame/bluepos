<?php

namespace App\Http\Requests\Inventory;

final class ReturnLotInputRules
{
    /** Reused by both draft line endpoints. Mode and tenant/warehouse are server-resolved. */
    public static function rules(): array
    {
        return [
            'lot_inputs' => ['sometimes', 'nullable', 'array:verified,entries'],
            'lot_inputs.verified' => ['sometimes', 'accepted'],
            'lot_inputs.entries' => ['required_with:lot_inputs', 'array', 'min:1', 'max:100'],
            'lot_inputs.entries.*' => ['array:lot_ulid,batch_number,expiry_date,quantity'],
            'lot_inputs.entries.*.lot_ulid' => ['nullable', 'string', 'size:26'],
            'lot_inputs.entries.*.batch_number' => ['nullable', 'string', 'max:100'],
            'lot_inputs.entries.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lot_inputs.entries.*.quantity' => ['required_with:lot_inputs.entries', 'string'],
        ];
    }
}
