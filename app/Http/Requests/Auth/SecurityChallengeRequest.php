<?php

namespace App\Http\Requests\Auth;

use App\Enums\SecurityPurpose;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SecurityChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'purpose' => ['required', Rule::enum(SecurityPurpose::class)],
            'provider' => ['nullable', 'string', 'max:64', 'required_if:purpose,social_link,social_unlink',
                Rule::in(array_keys(array_filter(config('boilerplate.auth.socialite_providers', []))))],
            'email' => ['prohibited'], 'recipient' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['purpose.required' => 'Choose a security operation.', 'provider.required_if' => 'Choose the social provider for this operation.'];
    }
}
