<?php

namespace App\Http\Requests\Review;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authentication is enforced by middleware; the Controller calls the Policy.
        return true;
    }

    public function rules(): array
    {
        return [
            'rating' => ['bail', 'required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) && ! is_string($value)) {
                    $fail('評価は1から5の整数で選択してください。');
                }
            }, 'integer', 'between:1,5'],
            'comment' => ['bail', 'required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'rating.required' => '評価を選択してください。',
            'rating.integer' => '評価は1から5の整数で選択してください。',
            'rating.between' => '評価は1から5の整数で選択してください。',
            'comment.required' => 'レビューコメントを入力してください。',
            'comment.string' => 'レビューコメントは文字列で入力してください。',
            'comment.max' => 'レビューコメントは1000文字以内で入力してください。',
        ];
    }

    public function attributes(): array
    {
        return ['rating' => '評価', 'comment' => 'レビューコメント'];
    }

    protected function getRedirectUrl(): string
    {
        return $this->redirector->getUrlGenerator()->route('books.show', $this->route('book'));
    }
}
