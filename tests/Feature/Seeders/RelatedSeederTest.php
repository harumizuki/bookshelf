<?php

namespace Tests\Feature\Seeders;

use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\BookSeeder;
use Database\Seeders\FavoriteSeeder;
use Database\Seeders\GenreSeeder;
use Database\Seeders\ReviewLikeSeeder;
use Database\Seeders\ReviewSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;

class RelatedSeederTest extends SeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // SQLite requires the rating CHECK in CREATE TABLE rather than ALTER TABLE.
        DB::statement('CREATE TABLE reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users ON DELETE RESTRICT ON UPDATE RESTRICT,
            book_id INTEGER NOT NULL REFERENCES books ON DELETE CASCADE ON UPDATE RESTRICT,
            rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5), comment TEXT NOT NULL,
            created_at TEXT, updated_at TEXT
        )');
        (require database_path('migrations/2026_11_19_000005_create_favorites_table.php'))->up();
        (require database_path('migrations/2026_11_19_000006_create_review_likes_table.php'))->up();

        // Start away from 1 to catch relationships that assume fixed primary keys.
        DB::table('sqlite_sequence')->insert([
            ['name' => 'users', 'seq' => 40], ['name' => 'books', 'seq' => 70], ['name' => 'reviews', 'seq' => 90],
        ]);
        $this->seed([UserSeeder::class, GenreSeeder::class, BookSeeder::class, ReviewSeeder::class]);
    }

    public function test_reviews_cover_all_books_and_authors_and_exercise_api_rounding(): void
    {
        $reviews = Review::with('user')->get();
        $this->assertCount(32, $reviews);
        $this->assertCount(32, $reviews->pluck('comment')->unique());
        $this->assertEqualsCanonicalizing([
            'yamada@example.com', 'suzuki@example.com', 'tanaka@example.com', 'sato@example.com', 'takahashi@example.com',
        ], $reviews->pluck('user.email')->unique()->all());
        foreach ($reviews as $review) {
            $this->assertContains($review->rating, [3, 4, 5]);
            $this->assertMatchesRegularExpression('/[ぁ-んァ-ヶ一-龯]/u', $review->comment);
            $this->assertLessThanOrEqual(1000, mb_strlen($review->comment));
        }

        $books = Book::withCount('reviews')->withAvg('reviews', 'rating')->get()->keyBy('isbn');
        $this->assertCount(11, $books);
        foreach ([
            '9784101010014' => [4, 13], '9784422100524' => [3, 11], '9784873115658' => [4, 19],
            '9784863940246' => [2, 8], '9784101010021' => [3, 13], '9784309226712' => [3, 14],
            '9784048930598' => [3, 13], '9784478025819' => [2, 7], '9784163902302' => [3, 12],
            '9784822289607' => [3, 14], '9784822251468' => [2, 9],
        ] as $isbn => [$count, $ratingSum]) {
            $this->assertSame($count, $books[$isbn]->reviews_count);
            $this->assertEqualsWithDelta($ratingSum / $count, $books[$isbn]->reviews_avg_rating, 0.000001);
        }
        foreach (['9784101010014' => 3.3, '9784422100524' => 3.7] as $isbn => $rounded) {
            $this->getJson('/api/v1/books/'.$books[$isbn]->id)->assertOk()
                ->assertJsonPath('data.reviews_avg_rating', $rounded);
        }
    }

    public function test_favorites_and_likes_have_the_specified_distribution_and_survive_reruns(): void
    {
        $seeders = [FavoriteSeeder::class, ReviewLikeSeeder::class];
        $this->seed($seeders);
        $this->assertDatabaseCount('favorites', 19);
        $this->assertDatabaseCount('review_likes', 48);
        $users = User::with('favoriteBooks')->get()->keyBy('email');
        foreach ([
            'yamada@example.com' => ['9784101010014', '9784101010021', '9784163902302'],
            'suzuki@example.com' => ['9784422100524', '9784863940246', '9784478025819', '9784822289607'],
            'tanaka@example.com' => ['9784873115658', '9784048930598', '9784309226712', '9784822289607', '9784822251468'],
            'sato@example.com' => ['9784101010014', '9784309226712', '9784478025819', '9784163902302'],
            'takahashi@example.com' => ['9784048930598', '9784822251468', '9784873115658'],
        ] as $email => $isbns) {
            $this->assertEqualsCanonicalizing($isbns, $users[$email]->favoriteBooks->pluck('isbn')->all());
        }

        $reviews = Review::with('likedByUsers')->get();
        $counts = $reviews->map(fn (Review $review) => $review->likedByUsers->count())->countBy()->sortKeys();
        $this->assertSame([8, 8, 8, 8], $counts->all());
        foreach ($reviews as $review) {
            $this->assertNotContains($review->user_id, $review->likedByUsers->modelKeys());
        }

        // An existing favorite and a like on an unrelated review must survive re-seeding.
        $reader = $users['yamada@example.com'];
        $book = Book::where('isbn', '9784422100524')->firstOrFail();
        $reader->favoriteBooks()->attach($book);
        $otherReview = $book->reviews()->create([
            'user_id' => $users['suzuki@example.com']->id, 'rating' => 4, 'comment' => '既存の別のレビュー',
        ]);
        $reader->likedReviews()->attach($otherReview);
        $favorites = DB::table('favorites')->orderBy('id')->get();
        $likes = DB::table('review_likes')->orderBy('id')->get();

        $this->seed($seeders);
        $this->assertEquals($favorites, DB::table('favorites')->orderBy('id')->get());
        $this->assertEquals($likes, DB::table('review_likes')->orderBy('id')->get());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_review_seeder_appends_the_same_32_reviews_each_time(): void
    {
        $columns = ['user_id', 'book_id', 'rating', 'comment'];
        $before = DB::table('reviews')->orderBy('id')->get($columns);
        $this->seed(ReviewSeeder::class);
        $this->assertDatabaseCount('reviews', 64);
        $after = DB::table('reviews')->orderBy('id')->get($columns)->chunk(32);
        $this->assertEquals($before, $after[0]);
        $this->assertEquals($before, $after[1]->values());

        $this->seed(ReviewLikeSeeder::class);
        $this->assertDatabaseCount('review_likes', 96);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
