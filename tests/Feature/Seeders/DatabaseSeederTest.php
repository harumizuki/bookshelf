<?php

namespace Tests\Feature\Seeders;

use App\Models\Book;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class DatabaseSeederTest extends SeederTestCase
{
    public function test_default_seed_command_populates_the_initial_dataset(): void
    {
        $this->artisan('db:seed')->assertSuccessful();

        foreach ([
            'users' => 5, 'genres' => 10, 'books' => 11, 'book_genre' => 16,
            'reviews' => 32, 'favorites' => 19, 'review_likes' => 48,
        ] as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->assertEqualsCanonicalizing([
            'yamada@example.com', 'suzuki@example.com', 'tanaka@example.com', 'sato@example.com', 'takahashi@example.com',
        ], User::pluck('email')->all());
        $this->assertEqualsCanonicalizing([
            '9784101010014', '9784422100524', '9784873115658', '9784863940246', '9784101010021',
            '9784309226712', '9784048930598', '9784478025819', '9784163902302', '9784822289607', '9784822251468',
        ], Book::pluck('isbn')->all());
        $owner = User::where('email', 'yamada@example.com')->firstOrFail();
        $this->assertSame('山田太郎', $owner->name);
        $this->assertSame(11, $owner->books()->count());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertFalse(DB::table('review_likes')->join('reviews', 'reviews.id', '=', 'review_likes.review_id')
            ->whereColumn('review_likes.user_id', 'reviews.user_id')->exists());
    }
}
