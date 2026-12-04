<?php

namespace App\Http\Resources\Accounting\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'value' => $this->decimal($this->value, 2),
            'initial_quantity' => $this->decimal($this->initial_quantity, 3),
            'available_quantity' => $this->decimal($this->available_quantity, 3),
            'type' => $this->type?->value ?? $this->type,
            'cancellation_fee' => $this->decimal($this->cancellation_fee, 2),
            'description' => $this->description,
            'status' => $this->status?->value ?? $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function decimal(mixed $value, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return bcadd((string) $value, '0', $scale);
    }
}
