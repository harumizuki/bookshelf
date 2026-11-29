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
        // Developer-defined limit matching the existing VARCHAR(255) column.
        return ['name' => ['bail', 'required', 'string', 'max:255', Rule::unique('genres', 'name')]];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'ジャンル名を入力してください。',
            'name.string' => 'ジャンル名は文字列で入力してください。',
            'name.max' => 'ジャンル名は255文字以内で入力してください。',
            'name.unique' => 'このジャンル名は既に登録されています。',
        ];
    }
}
