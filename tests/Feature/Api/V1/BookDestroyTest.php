<?php

namespace Tests\Feature\Api\V1;

use PHPUnit\Framework\Attributes\DataProvider;

class BookDestroyTest extends BookApiTestCase
{
    protected function createFixtureSchema(): void
    {
        // The parent has already verified the SQLite driver and the in-memory database.
        $this->db->statement('PRAGMA foreign_keys = ON');
        $this->assertSame(1, (int) $this->db->scalar('PRAGMA foreign_keys'));
        $this->db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->statement('CREATE TABLE genres (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->statement('CREATE TABLE books (
            id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users ON DELETE RESTRICT ON UPDATE RESTRICT,
            title TEXT, author TEXT, isbn TEXT UNIQUE, published_date TEXT, description TEXT, image_url TEXT, created_at TEXT, updated_at TEXT
        )');
        $this->db->statement('CREATE TABLE book_genre (
            id INTEGER PRIMARY KEY, book_id INTEGER NOT NULL REFERENCES books ON DELETE CASCADE ON UPDATE RESTRICT,
            genre_id INTEGER NOT NULL REFERENCES genres ON DELETE RESTRICT ON UPDATE RESTRICT,
            created_at TEXT, updated_at TEXT, UNIQUE(book_id, genre_id)
        )');
        $this->db->statement('CREATE TABLE reviews (
            id INTEGER PRIMARY KEY, book_id INTEGER NOT NULL REFERENCES books ON DELETE CASCADE ON UPDATE RESTRICT,
            user_id INTEGER NOT NULL REFERENCES users ON DELETE RESTRICT ON UPDATE RESTRICT,
            rating INTEGER NOT NULL CHECK(rating BETWEEN 1 AND 5), comment TEXT NOT NULL, created_at TEXT, updated_at TEXT
        )');
        $this->db->statement('CREATE TABLE favorites (
            id INTEGER PRIMARY KEY, book_id INTEGER NOT NULL REFERENCES books ON DELETE CASCADE ON UPDATE RESTRICT,
            user_id INTEGER NOT NULL REFERENCES users ON DELETE CASCADE ON UPDATE RESTRICT, UNIQUE(user_id, book_id)
        )');
        $this->db->statement('CREATE TABLE review_likes (
            id INTEGER PRIMARY KEY, review_id INTEGER NOT NULL REFERENCES reviews ON DELETE CASCADE ON UPDATE RESTRICT,
            user_id INTEGER NOT NULL REFERENCES users ON DELETE CASCADE ON UPDATE RESTRICT, UNIQUE(user_id, review_id)
        )');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('users')->insert([['id' => 9, 'name' => '登録者'], ['id' => 10, 'name' => '読者']]);
        $this->db->table('genres')->insert([['id' => 11, 'name' => '共有'], ['id' => 12, 'name' => '随筆']]);
    }

    private function addBookWithRelations(int $id): void
    {
        $this->book($id);
        $this->db->table('book_genre')->insert(['book_id' => $id, 'genre_id' => 11]);
        foreach ([9, 10] as $user) {
            $review = $this->db->table('reviews')->insertGetId([
                'book_id' => $id, 'user_id' => $user, 'rating' => 4, 'comment' => '感想'.$id,
            ]);
            $this->db->table('review_likes')->insert(['review_id' => $review, 'user_id' => $user === 9 ? 10 : 9]);
            $this->db->table('favorites')->insert(['book_id' => $id, 'user_id' => $user]);
        }
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['users', 'genres', 'books', 'reviews', 'review_likes', 'favorites', 'book_genre'] as $table) {
            $snapshot[$table] = $this->db->table($table)->orderBy('id')->get()->all();
        }

        return $snapshot;
    }

    public function test_guest_deletes_only_the_url_book_and_its_dependents(): void
    {
        $this->addBookWithRelations(42);
        $survivors = $this->snapshot();
        $this->addBookWithRelations(41);
        $this->db->table('book_genre')->insert(['book_id' => 41, 'genre_id' => 12]);

        $this->delete('/api/v1/books/00041?id=42', ['id' => 42, 'user_id' => 10])->assertNoContent();
        $this->assertEquals($survivors, $this->snapshot());
        $this->get('/api/v1/books/41')->assertNotFound()->assertExactJson(['message' => '書籍が見つかりません。']);
        $this->assertSame([42], array_column($this->get('/api/v1/books')->assertOk()->json('data'), 'id'));
        $this->deleteJson('/api/v1/books/41')->assertNotFound()->assertExactJson(['message' => '書籍が見つかりません。']);
        $this->assertEquals($survivors, $this->snapshot());
    }

    public static function missingIds(): array
    {
        return [
            ['999'], ['41abc'], ['41.0'], ['41e0'], ['+41'], ['-41'], [' 41'], ['４１'],
            ['9223372036854775808'], ['18446744073709551615'], ['18446744073709551616'], [str_repeat('9', 128)],
        ];
    }

    #[DataProvider('missingIds')]
    public function test_invalid_or_missing_id_returns_json_and_preserves_every_row(string $id): void
    {
        $this->addBookWithRelations(41);
        $this->book(PHP_INT_MAX, ['isbn' => '0000000000099']);
        $before = $this->snapshot();
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $this->delete('/api/v1/books/'.rawurlencode($id), [], $headers)->assertNotFound()
                ->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => '書籍が見つかりません。']);
        }
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_adjacent_ids_above_double_precision_remain_distinguishable(): void
    {
        $this->book(9007199254740992, ['isbn' => '0000000000088']);
        $this->book(9007199254740993, ['isbn' => '0000000000089']);
        $this->delete('/api/v1/books/9007199254740993')->assertNoContent();
        $this->assertSame([9007199254740992], $this->db->table('books')->pluck('id')->all());
    }

    public function test_cascade_failure_returns_generic_json_and_rolls_back_the_whole_delete(): void
    {
        $this->addBookWithRelations(41);
        $this->addBookWithRelations(42);
        $before = $this->snapshot();
        $this->db->statement("CREATE TRIGGER reject_like_delete AFTER DELETE ON review_likes
            BEGIN SELECT RAISE(ABORT, 'private diagnostic'); END");
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $this->delete('/api/v1/books/41', [], $headers)->assertStatus(500)
                ->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => '処理に失敗しました。']);
            $this->assertEquals($before, $this->snapshot());
        }
    }
}
