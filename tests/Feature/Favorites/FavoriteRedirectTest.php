<?php

namespace Tests\Feature\Favorites;

use App\Models\Book;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seeders\SeederTestCase;

class FavoriteRedirectTest extends SeederTestCase
{
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->reader = User::factory()->create();
        $this->actingAs($this->reader, 'web');
    }

    private function book(int $number): Book
    {
        return $this->reader->books()->create([
            'title' => "書籍【{$number}】", 'author' => '著者',
            'isbn' => sprintf('%013d', $number), 'published_date' => '2026-01-01',
        ]);
    }

    public function test_adding_and_removing_from_detail_return_to_the_book_with_the_existing_message(): void
    {
        $book = $this->book(1);
        $detail = route('books.show', $book);
        foreach (['お気に入りに追加しました。', 'お気に入りを解除しました。'] as $index => $message) {
            $this->from($detail)->post(route('favorites.toggle', $book))
                ->assertRedirect($detail)->assertSessionHas('success', $message);
            $this->get($detail)->assertOk()->assertSee($message);
            $this->assertDatabaseCount('favorites', $index === 0 ? 1 : 0);
        }
    }

    public static function listPages(): array
    {
        return [
            'first page' => [2, 1, true],
            'last item on page two' => [11, 2, true],
            'last favorite with relative referer' => [1, 1, false],
        ];
    }

    #[DataProvider('listPages')]
    public function test_removing_from_list_returns_to_the_first_page(int $total, int $page, bool $absolute): void
    {
        for ($i = 1; $i <= $total; $i++) {
            $this->reader->favoriteBooks()->attach($this->book($i));
        }
        $index = route('favorites.index');
        $source = route('favorites.index', $page === 1 ? [] : ['page' => $page], $absolute);
        $books = $this->get($source)->assertOk()->viewData('books');
        $this->assertSame($page, $books->currentPage());
        $removed = $books->first();

        $this->from($source)->post(route('favorites.toggle', $removed))
            ->assertRedirect($index)->assertSessionMissing('success');
        $this->assertDatabaseMissing('favorites', ['user_id' => $this->reader->id, 'book_id' => $removed->id]);
        $response = $this->get($index)->assertOk()->assertDontSee($removed->title);
        $remaining = $response->viewData('books');
        $this->assertSame(1, $remaining->currentPage());
        $this->assertSame($total - 1, $remaining->total());
        if ($total === 1) {
            $response->assertSee('お気に入りに登録された書籍はありません。');
        }
    }

    public static function otherSources(): array
    {
        return [
            'missing' => [null],
            'other path' => ['/favorites/other'],
            'external' => ['https://example.org/favorites?page=2'],
            'scheme relative' => ['//example.org/favorites'],
            'different port' => ['http://localhost:9999/favorites'],
            'malformed' => ['not a URL'],
        ];
    }

    #[DataProvider('otherSources')]
    public function test_unknown_or_external_source_falls_back_to_detail(?string $referer): void
    {
        $book = $this->book(1);
        $this->reader->favoriteBooks()->attach($book);
        $this->get('/favorites')->assertOk();
        if ($referer !== null) {
            $this->withHeader('Referer', $referer);
        }

        $this->post(route('favorites.toggle', $book), ['redirect' => 'https://example.org/'])
            ->assertRedirect(route('books.show', $book))->assertSessionHas('success', 'お気に入りを解除しました。');
        $this->assertDatabaseCount('favorites', 0);
    }
}
