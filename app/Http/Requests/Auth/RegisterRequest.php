<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'max:255', 'email', 'unique:users,email'],
            'password' => [
                'bail', 'required', 'string', 'min:8',
                // Developer decisions for bcrypt: byte limit and no NUL bytes.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    if (strlen($value) > 72) {
                        $fail('パスワードはUTF-8で72バイト以内で入力してください。');
                    }
                    if (str_contains($value, "\0")) {
                        $fail('パスワードにNUL文字は使用できません。');
                    }
                },
            ],
            'password_confirmation' => ['bail', 'required', 'string', 'same:password'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.required' => 'パスワードを入力してください。',
            'password.string' => 'パスワードは文字列で入力してください。',
            'password.min' => 'パスワードは8文字以上で入力してください。',
            'password_confirmation.required' => '確認用パスワードを入力してください。',
            'password_confirmation.string' => '確認用パスワードは文字列で入力してください。',
            'password_confirmation.same' => '確認用パスワードが一致しません。',
            // Developer-defined limits matching the existing VARCHAR(255) columns.
            'name.max' => 'お名前は255文字以内で入力してください。',
            'email.max' => 'メールアドレスは255文字以内で入力してください。',
            'name.required' => 'お名前を入力してください。',
            'name.string' => 'お名前は文字列で入力してください。',
            'email.required' => 'メールアドレスを入力してください。',
            'email.string' => 'メールアドレスは文字列で入力してください。',
            'email.email' => '有効なメールアドレスを入力してください。',
            'email.unique' => 'このメールアドレスは既に登録されています。',
        ];
    }
}
