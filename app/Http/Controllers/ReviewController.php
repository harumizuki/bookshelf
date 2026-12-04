<?php

namespace App\Http\Controllers;

use App\Http\Requests\Review\StoreReviewRequest;
use App\Models\Book;
use App\Models\Review;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ReviewController extends Controller
{
    public function edit(Review $review): View
    {
        $this->authorize('update', $review);

        $review->load('book');

        return view('reviews.edit', compact('review'));
    }

    public function store(StoreReviewRequest $request, Book $book, Review $review): RedirectResponse
    {
        $this->authorize('create', [Review::class, $book]);

        $review->fill($request->safe()->only(['rating', 'comment']));
        $review->user_id = $request->user('web')->getAuthIdentifier();
        $review->book_id = $book->getKey();
        if ($review->save() === false) {
            throw new \RuntimeException('Failed to create review.');
        }

        return redirect()->route('books.show', $book)->with('success', 'レビューを投稿しました。');
    }
}
