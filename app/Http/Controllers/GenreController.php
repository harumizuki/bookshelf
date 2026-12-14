<?php

namespace App\Http\Controllers;

use App\Http\Requests\Genre\StoreGenreRequest;
use App\Http\Requests\Genre\UpdateGenreRequest;
use App\Models\Genre;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class GenreController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Genre::class);

        $genres = Genre::withCount('books')->orderBy('id')->get();

        return view('genres.index', compact('genres'));
    }

    public function show(Genre $genre): View
    {
        $this->authorize('view', $genre);

        $books = $genre->books()->with('genres')->orderBy('books.id')->paginate(10);

        return view('genres.show', compact('genre', 'books'));
    }

    public function create(): View
    {
        $this->authorize('create', Genre::class);

        return view('genres.create');
    }

    public function store(StoreGenreRequest $request, Genre $genre): RedirectResponse
    {
        $this->authorize('create', Genre::class);

        $genre->fill($request->validated());
        if ($genre->save() === false) {
            throw new \RuntimeException('Failed to create genre.');
        }

        return redirect()->route('genres.index')->with('success', 'ジャンルを登録しました。');
    }

    public function edit(Genre $genre): View
    {
        $this->authorize('update', $genre);

        return view('genres.edit', compact('genre'));
    }

    public function update(UpdateGenreRequest $request, Genre $genre): RedirectResponse
    {
        $this->authorize('update', $genre);

        $genre->fill($request->validated());
        if ($genre->save() === false) {
            throw new \RuntimeException('Failed to update genre.');
        }

        return redirect()->route('genres.index')->with('success', 'ジャンルを更新しました。');
    }

    public function destroy(Genre $genre): RedirectResponse
    {
        $this->authorize('delete', $genre);

        try {
            if ($genre->delete() === false) {
                throw new \RuntimeException('Failed to delete genre.');
            }
        } catch (QueryException $e) {
            // DELETE can wait for a book's shared lock after the policy check.
            // Only this RESTRICT violation means the genre is now in use.
            if (($e->errorInfo[1] ?? null) === 1451
                && str_contains($e->errorInfo[2] ?? '', 'CONSTRAINT `book_genre_genre_id_foreign`')) {
                abort(403);
            }

            throw $e;
        }

        return redirect()->route('genres.index')->with('success', 'ジャンルを削除しました。');
    }
}
