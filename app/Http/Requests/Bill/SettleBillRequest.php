<?php

namespace App\Http\Requests\Bill;

use App\Rules\Owned;
use App\Support\UserDate;
use Illuminate\Foundation\Http\FormRequest;

class SettleBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => ['required', Owned::exists('accounts')->where('type', 'asset')->where('is_active', true)],
            'up_to' => ['required', 'date_format:Y-m-d'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.UserDate::today()->toDateString()],
            // The total the user saw, so that nothing else is paid by surprise.
            'expected_amount' => ['required', 'numeric'],
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.required' => 'Please select an account',
            'account_id.exists' => 'Please select one of your active bank, cash or wallet accounts',
            'payment_date.before_or_equal' => 'The payment date cannot be in the future',
        ];
    }
}
