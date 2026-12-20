<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReviewLikeSeeder extends Seeder
{
    public function run(): void
    {
        $reviewsByIsbn = require __DIR__.'/data/reviews.php';

        DB::transaction(function () use ($reviewsByIsbn) {
            $emails = collect($reviewsByIsbn)->collapse()->pluck(0)->unique();
            $userIds = User::whereIn('email', $emails)->pluck('id', 'email');

            foreach ($reviewsByIsbn as $isbn => $entries) {
                $book = Book::where('isbn', (string) $isbn)->firstOrFail();
                foreach ($entries as [$email, $rating, $comment, $likers]) {
                    if ($likers === []) {
                        continue;
                    }
                    if (in_array($email, $likers, true)) {
                        throw new RuntimeException('レビュー投稿者は自身のレビューにいいねできません。');
                    }
                    $likerIds = array_map(fn ($liker) => $userIds[$liker], $likers);
                    $reviews = $book->reviews()->where('user_id', $userIds[$email])
                        ->where('rating', $rating)->where('comment', $comment)->get();
                    foreach ($reviews as $review) {
                        $review->likedByUsers()->syncWithoutDetaching($likerIds);
                    }
                }
            }
        });
    }
}
