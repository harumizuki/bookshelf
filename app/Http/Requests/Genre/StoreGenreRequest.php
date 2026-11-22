<?php

namespace App\Http\Requests\Genre;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenreRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authentication belongs to middleware; the Controller must call GenrePolicy.
        return true;
    }

    public function rules(): array
    {
        // max:255 remains a proposal; complete the storage boundary before enabling writes.
        return ['name' => ['bail', 'required', 'string', Rule::unique('genres', 'name')]];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'ジャンル名を入力してください。',
            'name.string' => 'ジャンル名は文字列で入力してください。',
            'name.unique' => 'このジャンル名は既に登録されています。',
        ];
    }
}
