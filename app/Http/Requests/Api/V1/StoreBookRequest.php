<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\TrimStrings;
use App\Http\Requests\Book\StoreBookRequest as WebStoreBookRequest;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pipeline\Pipeline;
use JsonException;
use stdClass;

class StoreBookRequest extends WebStoreBookRequest
{
    public function validationData(): array
    {
        $mediaType = explode(';', $this->header('Content-Type', ''), 2)[0];
        if (strtolower(trim($mediaType)) !== 'application/json') {
            throw new HttpResponseException(response()->json(['message' => 'JSON形式で送信してください。'], 415));
        }

        try {
            $body = json_decode($this->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpResponseException(response()->json(['message' => 'JSONの形式が正しくありません。'], 400));
        }

        if (! $body instanceof stdClass) {
            throw new HttpResponseException(response()->json(['message' => 'リクエスト本文はオブジェクトで指定してください。'], 422));
        }

        // Laravel 10's JSON detection is case-sensitive. Its global middleware skipped
        // the JSON bag for e.g. Application/JSON; apply the same normalization there.
        if (! $this->isJson()) {
            $this->headers->set('Content-Type', 'application/json');
            app(Pipeline::class)->send($this)->through([TrimStrings::class, ConvertEmptyStringsToNull::class])->thenReturn();
        }

        // Use the middleware-normalized JSON body only. Laravel decodes JSON objects
        // as associative arrays, so preserve an object's type for the genres array rule.
        $data = $this->json()->all();
        if (isset($body->genres) && is_object($body->genres)) {
            $data['genres'] = $body->genres;
        }

        return $data;
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'user_id' => [
                'bail', 'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! is_string($value)) {
                        $fail('登録者IDは整数で指定してください。');
                    }
                },
                'integer', 'min:1', 'exists:users,id',
            ],
        ];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'user_id' => '登録者ID'];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'user_id.integer' => '登録者IDは整数で指定してください。',
            'user_id.min' => '登録者IDは1以上で指定してください。',
            'user_id.exists' => '指定した登録者は存在しません。',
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
