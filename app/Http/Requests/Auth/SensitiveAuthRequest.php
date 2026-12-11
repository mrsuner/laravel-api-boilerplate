<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class SensitiveAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['nullable', 'string', 'required_without:challenge_id', 'prohibits:challenge_id,challenge_code'],
            'challenge_id' => ['nullable', 'ulid', 'required_without:current_password'],
            'challenge_code' => ['nullable', 'string', 'digits:6', 'required_with:challenge_id'],
        ];
    }

    public function messages(): array
    {
        return ['current_password.required_without' => 'Provide your current password or a security challenge.',
            'challenge_id.required_without' => 'Provide your current password or a security challenge.'];
    }
}
