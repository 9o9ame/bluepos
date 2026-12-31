<?php

namespace App\Http\Resources\Inventory;

use App\Models\InventoryOpeningBalanceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InventoryOpeningBalanceLine
 */
class OpeningBalanceLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'ulid' => $this->ulid,
            'lot_inputs' => $this->lot_inputs ? array_intersect_key($this->lot_inputs, array_flip(['verified','entries','expected_last_movement_ulid'])) : null,
            'quantity' => $this->quantity,
            'unit_cost' => $this->unit_cost,
            'total_cost' => $this->total_cost,
            'notes' => $this->notes,
            'product' => $this->whenLoaded('product', function () {
                return [
                    'ulid' => $this->product->ulid,
                    'product_number' => $this->product->product_number,
                    'sku' => $this->product->sku,
                    'name' => $this->product->name,
                    'track_batch' => (bool) $this->product->track_batch,
                    'track_expiry' => (bool) $this->product->track_expiry,
                    'is_active' => $this->product->is_active,
                ];
            }),
        ];
    }
}
