<?php
namespace App\Http\Requests\Inventory;

final class InventoryLotInputRules
{
    public static function rules(bool $count = false, string $prefix = ''): array
    {
        $key = $prefix.'lot_inputs';
        return [
            $key => ['sometimes', 'nullable', 'array:verified,entries'.($count ? ',expected_last_movement_ulid' : '')],
            $key.'.verified' => ['sometimes', 'accepted'],
            $key.'.entries' => ['sometimes', 'array', 'max:'.($count ? 500 : 100)],
            $key.'.entries.*' => ['array:lot_ulid,batch_number,expiry_date,quantity'],
            $key.'.entries.*.lot_ulid' => ['nullable', 'string', 'size:26'],
            $key.'.entries.*.batch_number' => ['nullable', 'string', 'max:100'],
            $key.'.entries.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            $key.'.entries.*.quantity' => ['required', 'string'],
            ...($count ? [$key.'.expected_last_movement_ulid' => ['sometimes', 'string', 'size:26']] : []),
        ];
    }
}
