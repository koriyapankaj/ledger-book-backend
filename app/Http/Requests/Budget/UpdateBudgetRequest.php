<?php

namespace App\Http\Requests\Budget;

use App\Rules\Owned;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => [
                'sometimes',
                Owned::exists('categories')->where('type', 'expense'),
            ],
            'amount' => ['sometimes', 'numeric', 'min:0.01'],
            'period' => ['sometimes', Rule::in(['daily', 'weekly', 'monthly', 'yearly'])],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'include_subcategories' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Compare with the saved date when only one of the two is changed.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $budget = $this->route('budget');
            $start = $this->date('start_date') ?? $budget->start_date;
            $end = $this->has('end_date') ? $this->date('end_date') : $budget->end_date;

            if ($end !== null && $end->lte($start)) {
                $validator->errors()->add('end_date', 'End date must be after the start date');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'category_id.exists' => 'Please select one of your expense categories',
            'amount.min' => 'Amount must be greater than 0',
            'period.in' => 'Period must be daily, weekly, monthly or yearly',
        ];
    }
}
