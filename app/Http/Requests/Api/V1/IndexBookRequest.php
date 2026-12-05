<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class IndexBookRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return [
            'keyword' => ['bail', 'nullable', 'string', 'max:255'],
            'genre_id' => ['bail', 'nullable', 'integer', 'min:1', 'exists:genres,id'],
            'page' => ['bail', 'sometimes', 'required', 'integer', 'between:1,100000'],
            'per_page' => ['bail', 'sometimes', 'required', 'integer', 'between:1,100'],
        ];
    }

    public function messages(): array
    {
        return [
            'keyword.string' => 'キーワードは文字列で指定してください。',
            'keyword.max' => 'キーワードは255文字以内で指定してください。',
            'genre_id.integer' => 'ジャンルIDは正の整数で指定してください。',
            'genre_id.min' => 'ジャンルIDは正の整数で指定してください。',
            'genre_id.exists' => '選択したジャンルは存在しません。',
            'page.*' => 'ページ番号は1から100000の整数で指定してください。',
            'per_page.*' => '1ページあたりの件数は1から100の整数で指定してください。',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => '入力内容に誤りがあります。',
            'errors' => $validator->errors(),
        ], 422));
    }
}
