<?php

namespace App\Http\Resources;

use App\Models\BillRate;
use App\Services\BillService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BillAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $bills = app(BillService::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'unit' => $this->unit,
            'category_id' => $this->category_id,
            // Also when the category was deleted later: the page needs its name.
            'category' => new CategoryResource($this->category()->withTrashed()->first()),
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'rate' => (float) $bills->rateOn($this->resource),
            'rates' => $this->rates->sortBy('effective_from')->values()->map(fn (BillRate $rate) => [
                'rate' => (float) $rate->rate,
                'effective_from' => $rate->effective_from?->toDateString(),
            ]),
            ...$bills->due($this->resource),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
