<?php

namespace App\Http\Requests\Bill;

use App\Rules\Owned;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBillAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'category_id' => ['sometimes', 'required', Owned::exists('categories')->where('type', 'expense')->where('is_active', true)],
            'unit' => ['sometimes', 'required', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return (new StoreBillAccountRequest)->messages();
    }
}
