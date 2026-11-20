<?php

namespace Tests\Feature\Database;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

class DatabaseFoundationTest extends DatabaseTestCase
{
    private int $isbnSequence = 0;

    private function book(User $owner, array $attributes = []): Book
    {
        return Book::create(array_replace([
            'user_id' => $owner->id,
            'title' => 'テスト書籍',
            'author' => '著者',
            'isbn' => sprintf('978%010d', ++$this->isbnSequence),
            'published_date' => '2024-02-29',
            'description' => null,
            'image_url' => null,
        ], $attributes));
    }

    private function review(User $user, Book $book, array $attributes = []): Review
    {
        return Review::create(array_replace([
            'user_id' => $user->id,
            'book_id' => $book->id,
            'rating' => 3,
            'comment' => 'レビュー本文',
        ], $attributes));
    }

    private function assertMysqlError(int $number, callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertSame($number, (int) $exception->errorInfo[1], $exception->getMessage());

            return;
        }

        $this->fail("Expected MySQL error {$number}, but the operation succeeded.");
    }

    public function test_all_eloquent_relationships_and_pivot_timestamps(): void
    {
        [$owner, $reviewer, $reader] = User::factory()->count(3)->create()->all();
        $book = $this->book($owner);
        $otherBook = $this->book($reviewer);
        $genre = Genre::create(['name' => '小説']);
        $otherGenre = Genre::create(['name' => '技術']);
        $review = $this->review($reviewer, $book);
        $otherReview = $this->review($owner, $otherBook);
        $book->genres()->attach($genre);
        $otherBook->genres()->attach($otherGenre);
        $reader->favoriteBooks()->attach($book);
        $owner->favoriteBooks()->attach($otherBook);
        $reader->likedReviews()->attach($review);
        $reviewer->likedReviews()->attach($otherReview);

        $this->assertSame([$book->id], $owner->books()->pluck('books.id')->all());
        $this->assertTrue($book->fresh()->user->is($owner));
        $this->assertSame([$review->id], $reviewer->reviews()->pluck('reviews.id')->all());
        $this->assertSame([$review->id], $book->reviews()->pluck('reviews.id')->all());
        $this->assertTrue($review->fresh()->user->is($reviewer));
        $this->assertTrue($review->fresh()->book->is($book));

        foreach ([
            [$book->genres(), $genre], [$genre->books(), $book],
            [$reader->favoriteBooks(), $book], [$book->favoritedByUsers(), $reader],
            [$reader->likedReviews(), $review], [$review->likedByUsers(), $reader],
        ] as [$relation, $expected]) {
            $results = $relation->get();
            $this->assertCount(1, $results);
            $this->assertTrue($results->first()->is($expected));
            $this->assertNotNull($results->first()->pivot->created_at);
            $this->assertNotNull($results->first()->pivot->updated_at);
        }
    }

    public function test_same_user_can_save_multiple_reviews_for_their_own_book(): void
    {
        $user = User::factory()->create();
        $book = $this->book($user);
        $first = $this->review($user, $book, ['rating' => 1]);
        $second = $this->review($user, $book, ['rating' => 5]);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, $book->reviews()->where('user_id', $user->id)->count());
        $this->assertSame(3.0, (float) $book->reviews()->avg('rating'));
    }

    public function test_isbn_is_unique_on_insert_and_update(): void
    {
        $user = User::factory()->create();
        $first = $this->book($user);
        $second = $this->book($user);
        $original = $second->isbn;
        $this->assertMysqlError(1062, fn () => $this->book($user, ['isbn' => $first->isbn]));
        $this->assertMysqlError(1062, fn () => $second->update(['isbn' => $first->isbn]));
        $this->assertSame($original, $second->fresh()->isbn);
        $this->assertDatabaseCount('books', 2);
    }

    public function test_genre_name_is_unique_on_insert_and_update(): void
    {
        $first = Genre::create(['name' => '小説']);
        $second = Genre::create(['name' => '技術']);
        $this->assertMysqlError(1062, fn () => Genre::create(['name' => $first->name]));
        $this->assertMysqlError(1062, fn () => $second->update(['name' => $first->name]));
        $this->assertSame('技術', $second->fresh()->name);
        $this->assertDatabaseCount('genres', 2);
    }

    public static function pivots(): array
    {
        return [['book_genre'], ['favorites'], ['review_likes']];
    }

    #[DataProvider('pivots')]
    public function test_pivot_uniqueness_is_per_pair_not_per_column(string $table): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $bookA = $this->book($a);
        $bookB = $this->book($b);
        $genreA = Genre::create(['name' => '小説']);
        $genreB = Genre::create(['name' => '技術']);
        $author = User::factory()->create();
        $reviewA = $this->review($author, $bookA);
        $reviewB = $this->review($author, $bookB);
        [$left, $right, $leftA, $leftB, $rightA, $rightB] = match ($table) {
            'book_genre' => ['book_id', 'genre_id', $bookA->id, $bookB->id, $genreA->id, $genreB->id],
            'favorites' => ['user_id', 'book_id', $a->id, $b->id, $bookA->id, $bookB->id],
            'review_likes' => ['user_id', 'review_id', $a->id, $b->id, $reviewA->id, $reviewB->id],
        };
        $pair = [$left => $leftA, $right => $rightA];
        DB::table($table)->insert($pair);
        DB::table($table)->insert([$left => $leftA, $right => $rightB]);
        DB::table($table)->insert([$left => $leftB, $right => $rightA]);
        $this->assertMysqlError(1062, fn () => DB::table($table)->insert($pair));
        $this->assertDatabaseCount($table, 3);
    }

    public static function validRatings(): array
    {
        return [[1], [2], [3], [4], [5]];
    }

    #[DataProvider('validRatings')]
    public function test_rating_accepts_all_integers_in_range(int $rating): void
    {
        $user = User::factory()->create();
        $review = $this->review($user, $this->book($user), ['rating' => $rating]);
        $this->assertSame($rating, $review->fresh()->rating);
    }

    public static function invalidRatings(): array
    {
        return [[0, 'insert'], [6, 'insert'], [0, 'update'], [6, 'update']];
    }

    #[DataProvider('invalidRatings')]
    public function test_rating_check_rejects_out_of_range_values(int $rating, string $operation): void
    {
        $user = User::factory()->create();
        $book = $this->book($user);
        $review = $this->review($user, $book);
        $this->assertMysqlError(3819, fn () => $operation === 'insert'
            ? $this->review($user, $book, ['rating' => $rating])
            : $review->update(['rating' => $rating]));
        $this->assertDatabaseCount('reviews', 1);
        $this->assertSame(3, $review->fresh()->rating);
    }

    public static function writes(): array
    {
        return [['insert'], ['update']];
    }

    #[DataProvider('writes')]
    public function test_comment_cannot_be_null(string $operation): void
    {
        $user = User::factory()->create();
        $book = $this->book($user);
        $review = $this->review($user, $book);
        $this->assertMysqlError(1048, fn () => $operation === 'insert'
            ? $this->review($user, $book, ['comment' => null])
            : $review->update(['comment' => null]));
        $this->assertDatabaseCount('reviews', 1);
        $this->assertSame('レビュー本文', $review->fresh()->comment);
    }

    public static function foreignKeys(): array
    {
        return [
            ['books', 'user_id'], ['reviews', 'user_id'], ['reviews', 'book_id'],
            ['book_genre', 'book_id'], ['book_genre', 'genre_id'],
            ['favorites', 'user_id'], ['favorites', 'book_id'],
            ['review_likes', 'user_id'], ['review_likes', 'review_id'],
        ];
    }

    #[DataProvider('foreignKeys')]
    public function test_all_nine_foreign_keys_reject_missing_parents(string $table, string $column): void
    {
        $user = User::factory()->create();
        $book = $this->book($user);
        $review = $this->review($user, $book);
        $genre = Genre::create(['name' => '小説']);
        $row = match ($table) {
            'books' => ['user_id' => $user->id, 'title' => '別の本', 'author' => '著者', 'isbn' => '9789999999999', 'published_date' => '2024-02-29'],
            'reviews' => ['user_id' => $user->id, 'book_id' => $book->id, 'rating' => 3, 'comment' => '本文'],
            'book_genre' => ['book_id' => $book->id, 'genre_id' => $genre->id],
            'favorites' => ['user_id' => $user->id, 'book_id' => $book->id],
            'review_likes' => ['user_id' => $user->id, 'review_id' => $review->id],
        };
        $parent = match ($column) {
            'user_id' => 'users', 'book_id' => 'books', 'genre_id' => 'genres', 'review_id' => 'reviews',
        };
        $row[$column] = DB::table($parent)->max('id') + 1;
        $count = DB::table($table)->count();
        $this->assertMysqlError(1452, fn () => DB::table($table)->insert($row));
        $this->assertSame($count, DB::table($table)->count());
    }

    public static function restrictedParents(): array
    {
        return [['book_owner'], ['review_author'], ['attached_genre']];
    }

    #[DataProvider('restrictedParents')]
    public function test_restrict_preserves_parent_and_child(string $kind): void
    {
        [$owner, $author] = User::factory()->count(2)->create()->all();
        $book = $this->book($owner);
        $review = $this->review($author, $book);
        $genre = Genre::create(['name' => '小説']);
        $book->genres()->attach($genre);
        $parent = match ($kind) {
            'book_owner' => $owner, 'review_author' => $author, 'attached_genre' => $genre,
        };
        $this->assertMysqlError(1451, fn () => $parent->delete());
        $this->assertDatabaseHas($parent->getTable(), ['id' => $parent->id]);
        $this->assertDatabaseHas('books', ['id' => $book->id]);
        $this->assertDatabaseHas('reviews', ['id' => $review->id]);
        $this->assertDatabaseHas('book_genre', ['book_id' => $book->id, 'genre_id' => $genre->id]);
    }

    public function test_unattached_genre_can_be_deleted(): void
    {
        $genre = Genre::create(['name' => '未使用']);
        $genre->delete();
        $this->assertDatabaseMissing('genres', ['id' => $genre->id]);
    }

    public function test_book_deletion_cascades_without_deleting_unrelated_data(): void
    {
        [$owner, $author, $reader] = User::factory()->count(3)->create()->all();
        $book = $this->book($owner);
        $other = $this->book($owner);
        $genre = Genre::create(['name' => '共有ジャンル']);
        $review = $this->review($author, $book);
        $otherReview = $this->review($author, $other);
        foreach ([$book, $other] as $target) {
            $target->genres()->attach($genre);
            $reader->favoriteBooks()->attach($target);
        }
        $reader->likedReviews()->attach([$review->id, $otherReview->id]);
        $book->delete();
        $this->assertDatabaseMissing('books', ['id' => $book->id]);
        $this->assertDatabaseMissing('reviews', ['id' => $review->id]);
        $this->assertDatabaseMissing('book_genre', ['book_id' => $book->id]);
        $this->assertDatabaseMissing('favorites', ['book_id' => $book->id]);
        $this->assertDatabaseMissing('review_likes', ['review_id' => $review->id]);
        $this->assertDatabaseHas('books', ['id' => $other->id]);
        $this->assertDatabaseHas('reviews', ['id' => $otherReview->id]);
        $this->assertDatabaseHas('book_genre', ['book_id' => $other->id, 'genre_id' => $genre->id]);
        $this->assertDatabaseHas('favorites', ['user_id' => $reader->id, 'book_id' => $other->id]);
        $this->assertDatabaseHas('review_likes', ['user_id' => $reader->id, 'review_id' => $otherReview->id]);
        $this->assertDatabaseHas('genres', ['id' => $genre->id]);
        $this->assertDatabaseCount('users', 3);
    }

    public function test_review_deletion_cascades_to_likes_only(): void
    {
        [$owner, $reader] = User::factory()->count(2)->create()->all();
        $book = $this->book($owner);
        $review = $this->review($owner, $book);
        $other = $this->review($owner, $book);
        $reader->likedReviews()->attach([$review->id, $other->id]);
        $review->delete();
        $this->assertDatabaseMissing('reviews', ['id' => $review->id]);
        $this->assertDatabaseMissing('review_likes', ['review_id' => $review->id]);
        $this->assertDatabaseHas('reviews', ['id' => $other->id]);
        $this->assertDatabaseHas('review_likes', ['review_id' => $other->id]);
        $this->assertDatabaseHas('books', ['id' => $book->id]);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_user_without_books_or_reviews_can_be_deleted_with_their_pivots(): void
    {
        [$owner, $reader, $other] = User::factory()->count(3)->create()->all();
        $book = $this->book($owner);
        $review = $this->review($owner, $book);
        foreach ([$reader, $other] as $user) {
            $user->favoriteBooks()->attach($book);
            $user->likedReviews()->attach($review);
        }
        $reader->delete();
        $this->assertDatabaseMissing('users', ['id' => $reader->id]);
        $this->assertDatabaseMissing('favorites', ['user_id' => $reader->id]);
        $this->assertDatabaseMissing('review_likes', ['user_id' => $reader->id]);
        $this->assertDatabaseHas('favorites', ['user_id' => $other->id, 'book_id' => $book->id]);
        $this->assertDatabaseHas('review_likes', ['user_id' => $other->id, 'review_id' => $review->id]);
        $this->assertDatabaseHas('books', ['id' => $book->id]);
        $this->assertDatabaseHas('reviews', ['id' => $review->id]);
    }

    public static function dates(): array
    {
        return [['2024-02-29'], ['1000-01-01'], ['9999-12-31']];
    }

    #[DataProvider('dates')]
    public function test_published_date_survives_storage_and_renders_without_time(string $date): void
    {
        $user = User::factory()->create();
        $book = $this->book($user, ['published_date' => $date]);
        $fresh = $book->fresh();
        $this->assertSame($date, DB::table('books')->where('id', $book->id)->value('published_date'));
        $this->assertInstanceOf(\DateTimeInterface::class, $fresh->published_date);
        $this->assertSame($date, (string) $fresh->published_date);
        $this->assertSame($date, e($fresh->published_date));
        $this->assertSame($date, $fresh->toArray()['published_date']);
        $fresh->update(['published_date' => '2026-11-20']);
        $this->assertSame('2026-11-20', (string) $fresh->fresh()->published_date);
    }
}
