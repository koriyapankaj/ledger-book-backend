<?php

namespace App\Http\Requests\Bill;

use App\Rules\Owned;
use Illuminate\Foundation\Http\FormRequest;

class StoreBillAccountRequest extends FormRequest
{
    public const RATE = ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'category_id' => ['required', Owned::exists('categories')->where('type', 'expense')->where('is_active', true)],
            'unit' => ['required', 'string', 'max:20'],
            'rate' => self::RATE,
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'category_id.required' => 'Please select a category',
            'category_id.exists' => 'Please select one of your active expense categories',
        ];
    }
}
