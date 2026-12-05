<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    public function toggle(Request $request, Book $book): RedirectResponse
    {
        $this->authorize('favorite', $book);

        $user = $request->user('web');
        $favorites = $user->favoriteBooks();
        if ($favorites->whereKey($book->getKey())->exists()) {
            if ($favorites->detach($book->getKey()) !== 1) {
                throw new \RuntimeException('Failed to remove favorite.');
            }
            $message = 'お気に入りを解除しました。';
        } else {
            $pivot = $favorites->newPivot([
                'user_id' => $user->getAuthIdentifier(),
                'book_id' => $book->getKey(),
            ]);
            $pivot->timestamps = true;
            if ($pivot->save() === false) {
                throw new \RuntimeException('Failed to add favorite.');
            }
            $message = 'お気に入りに追加しました。';
        }

        return redirect()->route('books.show', $book)->with('success', $message);
    }
}
