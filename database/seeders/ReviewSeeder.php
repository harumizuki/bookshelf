<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReviewSeeder extends Seeder
{
    public function run(): void
    {
        $reviewsByIsbn = require __DIR__.'/data/reviews.php';

        DB::transaction(function () use ($reviewsByIsbn) {
            $emails = collect($reviewsByIsbn)->collapse()->pluck(0)->unique();
            $userIds = User::whereIn('email', $emails)->pluck('id', 'email');

            foreach ($reviewsByIsbn as $isbn => $reviews) {
                $book = Book::where('isbn', (string) $isbn)->firstOrFail();
                foreach ($reviews as [$email, $rating, $comment]) {
                    $book->reviews()->create([
                        'user_id' => $userIds[$email],
                        'rating' => $rating,
                        'comment' => $comment,
                    ]);
                }
            }
        });
    }
}
