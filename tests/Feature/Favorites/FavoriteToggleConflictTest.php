<?php

namespace Tests\Feature\Favorites;

use App\Models\Book;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seeders\SeederTestCase;

class FavoriteToggleConflictTest extends SeederTestCase
{
    private User $reader;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = User::factory()->create();
        $this->book = $this->reader->books()->create([
            'title' => '対象書籍', 'author' => '著者', 'isbn' => '0000000000042', 'published_date' => '2026-01-01',
        ]);
        $this->actingAs($this->reader, 'web');
    }

    public static function initialStates(): array
    {
        return ['both initially adding' => [false], 'both initially removing' => [true]];
    }

    #[DataProvider('initialStates')]
    public function test_toggle_observes_a_preceding_change_and_restores_the_initial_state(bool $registered): void
    {
        if ($registered) {
            $this->reader->favoriteBooks()->attach($this->book);
        }

        // Simulate the first toggle completing after route binding, before the
        // second request locks the book. SQLite does not model InnoDB lock waits.
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $registered) {
            if (! $changed && str_starts_with($query->sql, 'select * from "books"')) {
                $changed = true;
                $this->assertSame(0, $query->connection->transactionLevel());
                if ($registered) {
                    $this->assertSame(1, $this->reader->favoriteBooks()->detach($this->book));
                } else {
                    $this->reader->favoriteBooks()->attach($this->book);
                }
            }
        });

        $this->post(route('favorites.toggle', $this->book))
            ->assertRedirect(route('books.show', $this->book))
            ->assertSessionHas('success', $registered ? 'お気に入りに追加しました。' : 'お気に入りを解除しました。');

        $this->assertTrue($changed);
        $this->assertDatabaseCount('favorites', (int) $registered);
        $this->assertSame($registered, $this->reader->favoriteBooks()->whereKey($this->book)->exists());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_repeated_toggles_preserve_another_readers_favorite_until_book_deletion(): void
    {
        $other = User::factory()->create();
        $url = route('favorites.toggle', $this->book);
        $this->actingAs($other, 'web')->post($url)->assertRedirect(route('books.show', $this->book));
        $otherFavorite = (array) DB::table('favorites')->where('user_id', $other->id)->first();
        $this->assertSame($this->book->id, $otherFavorite['book_id']);

        $this->actingAs($this->reader, 'web');
        foreach ([true, false, true] as $added) {
            $this->post($url, ['user_id' => $other->id])
                ->assertRedirect(route('books.show', $this->book))
                ->assertSessionHas('success', $added ? 'お気に入りに追加しました。' : 'お気に入りを解除しました。');
            $this->assertDatabaseCount('favorites', $added ? 2 : 1);
            $this->assertDatabaseHas('favorites', $otherFavorite);
            $this->assertSame($added, $this->reader->favoriteBooks()->whereKey($this->book)->exists());
        }

        $this->delete(route('books.destroy', $this->book))->assertRedirect(route('books.index'));
        $this->assertDatabaseCount('favorites', 0);
        $this->post($url)->assertNotFound();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
