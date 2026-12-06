<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Book;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;

class UpdateBookRequest extends StoreBookRequest
{
    protected function prepareForValidation(): void
    {
        $id = $this->route()->originalParameter('book');
        $book = $this->route('book');
        // MySQL can match a numeric key against a non-integer string. Verify
        // the bound row matches the URL exactly, allowing leading zeroes.
        if (! ctype_digit($id) || ltrim($id, '0') !== ltrim((string) $book->getKey(), '0')) {
            throw (new ModelNotFoundException)->setModel(Book::class);
        }
    }

    public function validationData(): array
    {
        return parent::validationData() + ['description' => null, 'image_url' => null];
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['isbn'] = ['bail', 'required', 'string', 'regex:/\A[0-9]{13}\z/', Rule::unique('books', 'isbn')->ignore($this->route('book'))];

        return $rules;
    }
}
