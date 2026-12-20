<?php

namespace Tests\Feature\Reviews;

use App\Models\Review;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seeders\SeederTestCase;

class ReviewLikeConflictTest extends SeederTestCase
{
    private User $owner;

    private User $reader;

    private Review $review;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->reader = User::factory()->create();
        $book = $this->owner->books()->create([
            'title' => '対象書籍', 'author' => '著者', 'isbn' => '0000000000042', 'published_date' => '2026-01-01',
        ]);
        $this->review = $book->reviews()->create([
            'user_id' => $this->owner->id, 'rating' => 4, 'comment' => '対象レビュー',
        ]);
    }

    public static function initialStates(): array
    {
        return ['both initially adding' => [false], 'both initially removing' => [true]];
    }

    #[DataProvider('initialStates')]
    public function test_two_toggles_from_the_same_initial_state_restore_it(bool $liked): void
    {
        if ($liked) {
            $this->reader->likedReviews()->attach($this->review);
        }

        // Both requests see the same initial state before taking turns.
        // SQLite covers the resulting writes, not the InnoDB lock wait.
        $first = $this->reader->load('likedReviews');
        $second = $this->reader->fresh('likedReviews');
        $url = route('reviews.like', $this->review);
        foreach ([$first, $second] as $index => $reader) {
            $this->assertSame($liked, $reader->likedReviews->contains($this->review));
            $expected = $index === 0 ? ! $liked : $liked;
            $this->actingAs($reader, 'web')->post($url)
                ->assertRedirect(route('books.show', $this->review->book_id))
                ->assertSessionHas('success', $expected ? 'いいねしました。' : 'いいねを解除しました。');
            $this->assertSame((int) $expected, $this->review->likedByUsers()->count());
            $this->assertSame($expected, $reader->likedReviews()->whereKey($this->review)->exists());
            $this->assertSame(0, DB::transactionLevel());
        }
    }

    public function test_repeated_toggles_change_only_the_current_readers_like(): void
    {
        $other = User::factory()->create();
        $url = route('reviews.like', $this->review);
        $this->actingAs($other, 'web')->post($url)->assertSessionHas('success', 'いいねしました。');
        $otherLike = (array) DB::table('review_likes')->where('user_id', $other->id)->first();
        $this->assertSame($this->review->id, $otherLike['review_id']);

        $this->actingAs($this->reader, 'web');
        foreach ([true, false, true] as $added) {
            $this->post($url, ['user_id' => $other->id])
                ->assertSessionHas('success', $added ? 'いいねしました。' : 'いいねを解除しました。');
            $this->assertSame($added ? 2 : 1, $this->review->likedByUsers()->count());
            $this->assertDatabaseHas('review_likes', $otherLike);
            $this->assertSame($added, $this->reader->likedReviews()->whereKey($this->review)->exists());
        }
    }

    public static function deletionTargets(): array
    {
        return ['review' => [false], 'book cascade' => [true]];
    }

    #[DataProvider('deletionTargets')]
    public function test_deletion_removes_a_completed_like_and_blocks_a_pending_toggle(bool $deleteBook): void
    {
        $url = route('reviews.like', $this->review);
        $this->actingAs($this->reader, 'web')->post($url)->assertSessionHas('success', 'いいねしました。');
        $this->assertDatabaseCount('review_likes', 1);

        $target = $deleteBook
            ? route('books.destroy', $this->review->book_id)
            : route('reviews.destroy', $this->review);
        $this->actingAs($this->owner, 'web')->delete($target)->assertRedirect();
        $this->assertDatabaseCount('books', $deleteBook ? 0 : 1);
        $this->assertDatabaseCount('reviews', 0);
        $this->assertDatabaseCount('review_likes', 0);

        // The pending request already resolved this review before the deletion.
        Route::bind('review', fn () => $this->review);
        $this->actingAs($this->reader, 'web')->post($url)->assertNotFound()->assertSessionMissing('success');
        $this->assertDatabaseCount('review_likes', 0);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
