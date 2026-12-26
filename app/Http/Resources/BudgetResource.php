<?php

namespace App\Http\Resources;

use App\Services\BudgetService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            // Also when the category was deleted later: the budgets page needs its name.
            'category' => new CategoryResource($this->category()->withTrashed()->first()),
            'amount' => (float) $this->amount,
            'period' => $this->period,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'is_active' => $this->is_active,
            'include_subcategories' => $this->include_subcategories,
            ...app(BudgetService::class)->progress($this->resource),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
