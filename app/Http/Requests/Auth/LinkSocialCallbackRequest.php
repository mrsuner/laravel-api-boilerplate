<?php

namespace App\Http\Requests\Auth;

class LinkSocialCallbackRequest extends SocialCallbackRequest
{
    public function rules(): array
    {
        return array_replace(parent::rules(), ['state' => ['required', 'string', 'max:128']]);
    }

    public function messages(): array
    {
        return ['state.required' => 'The original link request state is required.'];
    }
}
