<?php

namespace App\Http\Requests\Bill;

use App\Support\UserDate;
use Illuminate\Foundation\Http\FormRequest;

/**
 * For adding a day and for changing one.
 */
class SaveBillEntryRequest extends FormRequest
{
    public const QUANTITY = ['numeric', 'decimal:0,3', 'min:0.001', 'max:99999'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $needed = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'entry_date' => [...$needed, 'date_format:Y-m-d', 'before_or_equal:'.UserDate::today()->toDateString()],
            'quantity' => [...$needed, ...self::QUANTITY],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'entry_date.before_or_equal' => 'The date cannot be in the future',
        ];
    }
}
