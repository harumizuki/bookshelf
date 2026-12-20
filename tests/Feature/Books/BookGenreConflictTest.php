<?php

namespace Tests\Feature\Books;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\V1\BookApiTestCase;

class BookGenreConflictTest extends BookApiTestCase
{
    public static function requests(): array
    {
        return [
            'Web create' => ['POST', '/books', '/books/create'],
            'Web update' => ['PUT', '/books/41', '/books/41/edit'],
            'API create' => ['POST', '/api/v1/books', null],
            'API update' => ['PUT', '/api/v1/books/41', null],
        ];
    }

    #[DataProvider('requests')]
    public function test_genre_removed_after_validation_prevents_writes(string $method, string $url, ?string $form): void
    {
        $this->db->table('users')->insert(['id' => 9, 'name' => '登録者']);
        $this->db->table('genres')->insert([
            ['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '歴史'], ['id' => 3, 'name' => '科学'],
        ]);
        $this->book(41);
        $this->db->table('book_genre')->insert(['book_id' => 41, 'genre_id' => 1]);
        $books = $this->db->table('books')->get()->all();
        $links = $this->db->table('book_genre')->get()->all();
        $input = [
            'title' => '変更内容', 'author' => '著者', 'isbn' => '0000000000042',
            'published_date' => '2026-01-01', 'genres' => ['3', '2'],
        ];

        // Simulate a committed deletion after the existence query, before the transaction.
        // SQLite does not exercise MySQL's row locks.
        $removed = false;
        $this->db->listen(function (QueryExecuted $query) use (&$removed): void {
            if (! $removed && str_starts_with($query->sql, 'select count(*)')
                && str_contains($query->sql, 'from "genres"') && (int) $query->bindings[0] === 2) {
                $this->assertSame(0, $this->db->transactionLevel());
                $removed = true;
                $this->db->table('genres')->where('id', 2)->delete();
            }
        });

        $message = '選択したジャンルは存在しません。';
        if ($form !== null) {
            $this->withoutVite();
            $this->actingAs(User::findOrFail(9), 'web');
            $this->call($method, $url, $input)->assertRedirect($form)
                ->assertSessionHasErrors(['genres.1' => $message])
                ->assertSessionHas('_old_input.title', $input['title'])
                ->assertSessionHas('_old_input.genres', $input['genres'])
                ->assertSessionMissing('success');
            $this->get($form)->assertOk()->assertSee($message)->assertSee('変更内容');
        } else {
            $this->call($method, $url, [], [], [], ['CONTENT_TYPE' => 'application/json'],
                json_encode($input + ['user_id' => 9]))->assertUnprocessable()->assertExactJson([
                    'message' => '入力内容に誤りがあります。', 'errors' => ['genres.1' => [$message]],
                ]);
        }

        $this->assertTrue($removed);
        $this->assertSame(0, $this->db->transactionLevel());
        $this->assertSame([1, 3], $this->db->table('genres')->orderBy('id')->pluck('id')->all());
        $this->assertEquals($books, $this->db->table('books')->get()->all());
        $this->assertEquals($links, $this->db->table('book_genre')->get()->all());
    }
}
