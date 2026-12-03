<?php

namespace App\Http\Requests\Book;

use App\Models\Book;
use Illuminate\Validation\Rule;
use LogicException;

class UpdateBookRequest extends StoreBookRequest
{
    protected function prepareForValidation(): void
    {
        // Omitted optional fields clear their saved values on a full form update.
        $this->mergeIfMissing(['description' => null, 'image_url' => null]);
    }

    private function routeBook(): Book
    {
        $book = $this->route('book');
        if (! $book instanceof Book || $book->getKey() === null) {
            throw new LogicException('UpdateBookRequest requires a route-bound Book with a primary key.');
        }

        return $book;
    }

    public function authorize(): bool
    {
        // FormRequest authorizes before validation; the Controller also authorizes.
        return $this->user('web')?->can('update', $this->routeBook()) ?? false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['isbn'] = ['bail', 'required', 'string', 'regex:/\A[0-9]{13}\z/', Rule::unique('books', 'isbn')->ignore($this->routeBook())];

        return $rules;
    }

    protected function getRedirectUrl(): string
    {
        return $this->redirector->getUrlGenerator()->route('books.edit', $this->routeBook());
    }
}
