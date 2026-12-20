<?php

namespace App\Http\Controllers;

use App\Http\Requests\Review\StoreReviewRequest;
use App\Http\Requests\Review\UpdateReviewRequest;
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

    public function update(UpdateReviewRequest $request, Review $review): RedirectResponse
    {
        $this->authorize('update', $review);

        $review->fill($request->safe()->only(['rating', 'comment']));
        if ($review->save() === false) {
            throw new \RuntimeException('Failed to update review.');
        }

        return redirect()->route('books.show', $review->book_id)->with('success', 'レビューを更新しました。');
    }

    public function destroy(Review $review): RedirectResponse
    {
        $this->authorize('delete', $review);

        $bookId = $review->book_id;
        if ($review->delete() === false) {
            throw new \RuntimeException('Failed to delete review.');
        }

        return redirect()->route('books.show', $bookId)->with('success', 'レビューを削除しました。');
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
