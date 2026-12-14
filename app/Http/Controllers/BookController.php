<?php

namespace App\Http\Controllers;

use App\Http\Requests\Book\StoreBookRequest;
use App\Http\Requests\Book\UpdateBookRequest;
use App\Models\Book;
use App\Models\Genre;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class BookController extends Controller
{
    public function create(): View
    {
        $this->authorize('create', Book::class);

        $genres = Genre::orderBy('id')->get();

        return view('books.create', compact('genres'));
    }

    public function store(StoreBookRequest $request, Book $book): RedirectResponse
    {
        $this->authorize('create', Book::class);

        $data = $request->safe()->only(['title', 'author', 'isbn', 'published_date', 'description', 'image_url']);

        $book->getConnection()->transaction(function () use ($book, $request, $data): void {
            $genreIds = $request->lockValidatedGenres($book->getConnection());
            $book->fill($data);
            $book->user_id = $request->user('web')->getAuthIdentifier();
            if ($book->save() === false) {
                throw new \RuntimeException('Failed to create book.');
            }
            $book->genres()->attach($genreIds);
        });

        return redirect()->route('books.show', $book)->with('success', '書籍を登録しました。');
    }

    public function edit(Book $book): View
    {
        $this->authorize('update', $book);

        $book->load('genres');
        $genres = Genre::orderBy('id')->get();

        return view('books.edit', compact('book', 'genres'));
    }

    public function update(UpdateBookRequest $request, Book $book): RedirectResponse
    {
        $this->authorize('update', $book);

        $data = $request->safe()->only(['title', 'author', 'isbn', 'published_date', 'description', 'image_url']);

        $book->getConnection()->transaction(function () use ($book, $request, $data): void {
            $genreIds = $request->lockValidatedGenres($book->getConnection());
            $book->fill($data);
            if ($book->save() === false) {
                throw new \RuntimeException('Failed to update book.');
            }
            $book->genres()->sync($genreIds);
        });

        return redirect()->route('books.show', $book)->with('success', '書籍を更新しました。');
    }

    public function destroy(Book $book): RedirectResponse
    {
        $this->authorize('delete', $book);

        if ($book->delete() === false) {
            throw new \RuntimeException('Failed to delete book.');
        }

        return redirect()->route('books.index')->with('success', '書籍を削除しました。');
    }

    public function show(Book $book): View
    {
        $this->authorize('view', $book);

        $book->load(['genres', 'reviews.user', 'reviews.likedByUsers']);
        auth()->user()?->loadMissing(['favoriteBooks', 'likedReviews']);

        return view('books.show', compact('book'));
    }

    public function index(): View
    {
        $this->authorize('viewAny', Book::class);

        $books = Book::with('genres')->withAvg('reviews', 'rating')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(10);

        return view('books.index', compact('books'));
    }
}
