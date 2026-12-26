<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            // Some browsers still use older names, such as Asia/Calcutta.
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all_with_bc'],
        ];
    }

    public function messages(): array
    {
        return ['name.required' => 'Please enter your name'];
    }
}
