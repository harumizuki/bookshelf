<?php

namespace App\Http\Controllers;

use App\Models\Review;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewLikeController extends Controller
{
    public function toggle(Request $request, Review $review): RedirectResponse
    {
        $this->authorize('like', $review);

        $user = $request->user('web');
        $likes = $user->likedReviews();
        if ($likes->whereKey($review->getKey())->exists()) {
            if ($likes->detach($review->getKey()) !== 1) {
                throw new \RuntimeException('Failed to remove review like.');
            }
            $message = 'いいねを解除しました。';
        } else {
            $pivot = $likes->newPivot([
                'user_id' => $user->getAuthIdentifier(),
                'review_id' => $review->getKey(),
            ]);
            $pivot->timestamps = true;
            if ($pivot->save() === false) {
                throw new \RuntimeException('Failed to add review like.');
            }
            $message = 'いいねしました。';
        }

        return redirect()->route('books.show', $review->book_id)->with('success', $message);
    }
}
