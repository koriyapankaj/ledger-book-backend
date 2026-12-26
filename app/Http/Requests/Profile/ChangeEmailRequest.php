<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

class ChangeEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['bail', 'required', 'string', 'current_password:sanctum'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'Enter your current password',
            'current_password.current_password' => $this->user()->password === null
                ? 'Set a password first.'
                : 'Your current password is not correct',
            'email.unique' => 'This email is already registered',
        ];
    }
}
