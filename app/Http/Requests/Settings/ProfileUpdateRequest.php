<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
        ];
    }

    /**
     * Changing the email requires the current password. A name-only save does not.
     */
    protected function prepareForValidation(): void
    {
        //
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $email = strtolower((string) $this->input('email'));
            $current = strtolower((string) $this->user()->email);

            if ($email === $current) {
                return;
            }

            if (! $this->filled('current_password')) {
                $validator->errors()->add('current_password', 'Enter your current password to change your email address.');

                return;
            }

            if (! Hash::check((string) $this->input('current_password'), $this->user()->password)) {
                $validator->errors()->add('current_password', __('The password is incorrect.'));
            }
        });
    }
}
