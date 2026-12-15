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
        $removed = $book->getConnection()->transaction(function () use ($book, $user): bool {
            // The book exists even when there is no favorite row to lock.
            $book->newQuery()->lockForUpdate()->findOrFail($book->getKey(), ['id']);

            $favorites = $user->favoriteBooks();
            if ($favorites->whereKey($book->getKey())->exists()) {
                if ($favorites->detach($book->getKey()) !== 1) {
                    throw new \RuntimeException('Failed to remove favorite.');
                }

                return true;
            }

            $pivot = $favorites->newPivot([
                'user_id' => $user->getAuthIdentifier(),
                'book_id' => $book->getKey(),
            ]);
            $pivot->timestamps = true;
            if ($pivot->save() === false) {
                throw new \RuntimeException('Failed to add favorite.');
            }

            return false;
        });

        // Use the Referer only to identify the list, never as a redirect URL.
        $source = explode('?', (string) $request->headers->get('referer'), 2)[0];
        if ($removed && in_array($source, [route('favorites.index'), route('favorites.index', absolute: false)], true)) {
            return redirect()->route('favorites.index');
        }

        return redirect()->route('books.show', $book)
            ->with('success', $removed ? 'お気に入りを解除しました。' : 'お気に入りに追加しました。');
    }
}
