<?php

namespace App\Http\Requests\Auth;

use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

class LoginRequest extends FortifyLoginRequest
{
    protected function prepareForValidation(): void
    {
        // Persistent login is not supported, even if a client submits remember=true.
        $this->merge(['remember' => false]);
    }

    public function messages(): array
    {
        return [
            Fortify::username().'.required' => 'メールアドレスを入力してください。',
            Fortify::username().'.string' => 'メールアドレスは文字列で入力してください。',
            'password.required' => 'パスワードを入力してください。',
            'password.string' => 'パスワードは文字列で入力してください。',
        ];
    }
}
