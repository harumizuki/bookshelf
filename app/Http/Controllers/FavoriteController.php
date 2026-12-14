<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FavoriteController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewFavorites', Book::class);

        $books = $request->user('web')->favoriteBooks()
            ->orderByPivot('created_at', 'desc')
            ->orderByPivot('id', 'desc')
            ->paginate(10);

        return view('favorites.index', compact('books'));
    }

    public function toggle(Request $request, Book $book): RedirectResponse
    {
        $this->authorize('favorite', $book);

        $user = $request->user('web');
        $message = $book->getConnection()->transaction(function () use ($book, $user): string {
            // The book exists even when there is no favorite row to lock.
            $book->newQuery()->lockForUpdate()->findOrFail($book->getKey(), ['id']);

            $favorites = $user->favoriteBooks();
            if ($favorites->whereKey($book->getKey())->exists()) {
                if ($favorites->detach($book->getKey()) !== 1) {
                    throw new \RuntimeException('Failed to remove favorite.');
                }

                return 'お気に入りを解除しました。';
            }

            $pivot = $favorites->newPivot([
                'user_id' => $user->getAuthIdentifier(),
                'book_id' => $book->getKey(),
            ]);
            $pivot->timestamps = true;
            if ($pivot->save() === false) {
                throw new \RuntimeException('Failed to add favorite.');
            }

            return 'お気に入りに追加しました。';
        });

        return redirect()->route('books.show', $book)->with('success', $message);
    }
}
