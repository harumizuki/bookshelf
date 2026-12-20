<?php

namespace App\Http\Requests\Book;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookRequest extends FormRequest
{
    protected $redirectRoute = 'books.create';

    public function authorize(): bool
    {
        // Authentication is middleware-owned; the Controller must also call BookPolicy.
        return true;
    }

    public function rules(): array
    {
        // Title length and ISBN length are PM-approved; other details are developer decisions.
        return [
            'title' => ['bail', 'required', 'string', 'max:255'],
            'author' => ['bail', 'required', 'string', 'max:255'],
            'isbn' => ['bail', 'required', 'string', 'regex:/\A[0-9]{13}\z/', Rule::unique('books', 'isbn')],
            'published_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'description' => ['bail', 'nullable', 'string', 'max:10000'],
            'image_url' => ['bail', 'nullable', 'string', 'max:2048', 'url:http,https'],
            'genres' => ['bail', 'required', 'array', 'min:1'],
            'genres.*' => [
                'bail', 'required',
                // PHP's integer filter also accepts true and integral floats. IDs must be
                // integers or form numeric strings, never booleans, floats or nested data.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! is_string($value)) {
                        $fail('ジャンルIDは整数で指定してください。');
                    }
                },
                'integer', 'min:1', 'distinct', Rule::exists('genres', 'id'),
            ],
        ];
    }

    // Call inside the book transaction, before locking/writing the book or its pivot.
    public function lockValidatedGenres(Connection $connection): array
    {
        $genres = $this->validated('genres');
        $ids = array_map('intval', $genres);
        $ordered = $ids;
        sort($ordered);

        // Concurrent books can share a genre, but DELETE must wait until commit.
        $locked = $connection->table('genres')->whereIn('id', $ordered)
            ->orderBy('id')->sharedLock()->pluck('id')->all();

        $missing = array_diff($ids, $locked);
        if ($missing) {
            $validator = $this->getValidatorInstance();
            $message = $this->messages()['genres.*.exists'];
            foreach (array_keys($missing) as $index) {
                $validator->errors()->add("genres.$index", $message);
            }
            $this->failedValidation($validator);
        }

        return $genres;
    }

    public function messages(): array
    {
        return [
            'required' => ':attributeを入力してください。',
            'string' => ':attributeは文字列で入力してください。',
            'max' => ':attributeは:max文字以内で入力してください。',
            'isbn.regex' => 'ISBNは半角数字13桁で入力してください。',
            'isbn.unique' => 'このISBNは既に登録されています。',
            'published_date.date_format' => '出版日はYYYY-MM-DD形式の有効な日付で入力してください。',
            'published_date.after_or_equal' => '出版日は1000-01-01以降の日付で入力してください。',
            'published_date.before_or_equal' => '出版日は9999-12-31以前の日付で入力してください。',
            'image_url.url' => '画像URLはHTTPまたはHTTPSのURLで入力してください。',
            'genres.required' => 'ジャンルを1つ以上選択してください。',
            'genres.array' => 'ジャンルは配列で指定してください。',
            'genres.min' => 'ジャンルを1つ以上選択してください。',
            'genres.*.required' => 'ジャンルIDを指定してください。',
            'genres.*.integer' => 'ジャンルIDは整数で指定してください。',
            'genres.*.min' => 'ジャンルIDは1以上で指定してください。',
            'genres.*.distinct' => '同じジャンルを重複して選択しないでください。',
            'genres.*.exists' => '選択したジャンルは存在しません。',
        ];
    }

    public function attributes(): array
    {
        return [
            'title' => 'タイトル',
            'author' => '著者',
            'isbn' => 'ISBN',
            'published_date' => '出版日',
            'description' => '説明',
            'image_url' => '画像URL',
            'genres' => 'ジャンル',
            'genres.*' => 'ジャンルID',
        ];
    }
}
