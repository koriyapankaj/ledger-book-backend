<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['bail', 'required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'Enter your current password',
            // A login alone is not enough to add a password: it could be a stolen one.
            'current_password.current_password' => $this->user()->password === null
                ? 'You have no password yet. Use the link we email you to set one.'
                : 'Your current password is not correct',
            'password.confirmed' => 'Password confirmation does not match',
            'password.different' => 'Choose a password you are not using now',
        ];
    }
}
