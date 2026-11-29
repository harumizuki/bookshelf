<?php

namespace App\Http\Requests\Genre;

use App\Models\Genre;
use Illuminate\Validation\Rule;
use LogicException;

class UpdateGenreRequest extends StoreGenreRequest
{
    public function rules(): array
    {
        $genre = $this->route('genre');

        if (! $genre instanceof Genre || $genre->getKey() === null) {
            throw new LogicException('UpdateGenreRequest requires a route-bound Genre with a primary key.');
        }

        $rules = parent::rules();
        $rules['name'] = ['bail', 'required', 'string', 'max:255', Rule::unique('genres', 'name')->ignore($genre)];

        return $rules;
    }
}
