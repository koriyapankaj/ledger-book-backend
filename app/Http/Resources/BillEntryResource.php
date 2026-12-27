<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BillEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entry_date' => $this->entry_date->toDateString(),
            'quantity' => (float) $this->quantity,
            'rate' => (float) $this->rate,
            'amount' => (float) $this->amount,
            'note' => $this->note,
            'transaction_id' => $this->transaction_id,
            'paid_on' => $this->transaction?->transaction_date->toDateString(),
        ];
    }
}
