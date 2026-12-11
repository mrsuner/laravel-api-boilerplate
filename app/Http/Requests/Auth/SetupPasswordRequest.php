<?php

namespace App\Http\Requests\Auth;

use Illuminate\Validation\Rules\Password;

class SetupPasswordRequest extends SensitiveAuthRequest
{
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'challenge_id' => ['required', 'ulid'],
            'challenge_code' => ['required', 'string', 'digits:6'],
            'current_password' => ['prohibited'],
        ];
    }
}
