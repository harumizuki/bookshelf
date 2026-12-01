<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\View\View;

class BookController extends Controller
{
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
