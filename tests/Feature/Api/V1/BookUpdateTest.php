<?php

namespace Tests\Feature\Api\V1;

use App\Models\Book;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;

class BookUpdateTest extends BookApiTestCase
{
    private const URI = '/api/v1/books/41';

    private array $valid = [
        'user_id' => 7, 'title' => '改訂版', 'author' => '新しい著者', 'isbn' => '0000000000041',
        'published_date' => '2024-02-29', 'genres' => [4, 2],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->statement('CREATE UNIQUE INDEX books_isbn_unique ON books (isbn)');
        $this->db->statement('CREATE UNIQUE INDEX book_genre_pair ON book_genre (book_id, genre_id)');
        $this->db->table('users')->insert([['id' => 7, 'name' => '新登録者'], ['id' => 8, 'name' => '旧登録者']]);
        $this->db->table('genres')->insert([
            ['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '随筆'], ['id' => 4, 'name' => '科学'],
        ]);
        $this->book(41, ['user_id' => 8, 'description' => '元の説明', 'image_url' => 'https://example.com/old']);
        $this->db->table('book_genre')->insert([['book_id' => 41, 'genre_id' => 1], ['book_id' => 41, 'genre_id' => 2]]);
    }

    private function savedState(): array
    {
        return [
            $this->db->table('books')->where('id', 41)->first(),
            $this->db->table('book_genre')->where('book_id', 41)->orderBy('genre_id')->get()->all(),
        ];
    }

    public function test_guest_replaces_book_and_genres_and_preserves_related_data(): void
    {
        $this->travelTo(now()->setDateTime(2026, 12, 6, 12, 0));
        $this->db->statement('CREATE TABLE favorites (user_id INTEGER, book_id INTEGER)');
        $this->db->statement('CREATE TABLE review_likes (user_id INTEGER, review_id INTEGER)');
        $this->db->table('favorites')->insert(['user_id' => 8, 'book_id' => 41]);
        foreach ([5, 5, 1] as $i => $rating) {
            $this->db->table('reviews')->insert(['id' => $i + 1, 'book_id' => 41, 'user_id' => 7, 'rating' => $rating, 'comment' => '投稿'.$i]);
        }
        $this->db->table('review_likes')->insert(['user_id' => 8, 'review_id' => 1]);
        $reviews = $this->db->table('reviews')->orderBy('id')->get()->all();
        $this->book(98, ['user_id' => 8]);
        $other = $this->db->table('books')->where('id', 98)->first();
        $payload = array_merge($this->valid, [
            'title' => '  改訂版  ', 'id' => 98, 'created_at' => '1999-01-01', 'updated_at' => '1999-01-01',
            'reviews_count' => 99, 'unknown' => 'ignore',
        ]);
        $this->call('PUT', self::URI, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload))
            ->assertOk()->assertHeader('Content-Type', 'application/json')->assertExactJson(['data' => [
                'id' => 41, 'user_id' => 7, 'title' => '改訂版', 'author' => '新しい著者', 'isbn' => '0000000000041',
                'published_date' => '2024-02-29', 'description' => null, 'image_url' => null,
                'created_at' => '2026-01-01T00:00:00.000000Z', 'updated_at' => '2026-12-06T12:00:00.000000Z',
                'genres' => [['id' => 2, 'name' => '随筆'], ['id' => 4, 'name' => '科学']],
                'reviews_count' => 3, 'reviews_avg_rating' => 3.67,
            ]]);

        [$saved, $links] = $this->savedState();
        $this->assertSame(7, $saved->user_id);
        $this->assertNull($saved->description);
        $this->assertNull($saved->image_url);
        $this->assertSame([2, 4], array_column($links, 'genre_id'));
        $this->assertEquals($other, $this->db->table('books')->where('id', 98)->first());
        $this->assertEquals($reviews, $this->db->table('reviews')->orderBy('id')->get()->all());
        $this->assertSame([['user_id' => 8, 'book_id' => 41]], $this->db->table('favorites')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame([['user_id' => 8, 'review_id' => 1]], $this->db->table('review_likes')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_size_date_boundaries_changed_isbn_and_explicit_null(): void
    {
        $url = 'https://example.com/'.str_repeat('a', 2028);
        $payload = array_merge($this->valid, [
            'title' => str_repeat('本', 255), 'author' => str_repeat('人', 255), 'description' => str_repeat('文', 10000),
            'image_url' => $url, 'isbn' => '0000000000097', 'published_date' => '1000-01-01', 'genres' => ['+1'],
        ]);
        $this->putJson(self::URI, $payload)->assertOk()->assertJsonPath('data.description', $payload['description'])
            ->assertJsonPath('data.image_url', $url)->assertJsonPath('data.isbn', $payload['isbn'])
            ->assertJsonPath('data.published_date', '1000-01-01')->assertJsonPath('data.genres', [['id' => 1, 'name' => '小説']]);
        $this->putJson(self::URI, array_merge($payload, [
            'description' => null, 'image_url' => null, 'published_date' => '9999-12-31',
        ]))->assertOk()->assertJsonPath('data.description', null)->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.published_date', '9999-12-31');
    }

    #[DataProviderExternal(BookStoreTest::class, 'invalidFields')]
    public function test_invalid_field_leaves_original_data_intact(string $field, mixed $value, ?string $errorKey = null): void
    {
        $before = $this->savedState();
        $response = $this->putJson(self::URI, array_merge($this->valid, [$field => $value]))
            ->assertUnprocessable()->assertJsonPath('message', '入力内容に誤りがあります。');
        $this->assertMatchesRegularExpression('/[ぁ-んァ-ヶ一-龯]/u', $response->json('errors')[$errorKey ?? $field][0]);
        $this->assertEquals($before, $this->savedState());
    }

    public function test_missing_required_fields_are_not_filled_from_query_or_saved_data(): void
    {
        $before = $this->savedState();
        $this->call('PUT', self::URI.'?'.http_build_query($this->valid), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')
            ->assertUnprocessable()->assertHeader('Content-Type', 'application/json')->assertExactJson([
                'message' => '入力内容に誤りがあります。',
                'errors' => [
                    'title' => ['タイトルを入力してください。'], 'author' => ['著者を入力してください。'],
                    'isbn' => ['ISBNを入力してください。'], 'published_date' => ['出版日を入力してください。'],
                    'genres' => ['ジャンルを1つ以上選択してください。'], 'user_id' => ['登録者IDを入力してください。'],
                ],
            ]);
        $this->assertEquals($before, $this->savedState());
    }

    #[DataProviderExternal(BookStoreTest::class, 'invalidBodies')]
    public function test_invalid_body_returns_json_without_accept(string $type, string $body, int $status, string $message): void
    {
        $before = $this->savedState();
        $this->call('PUT', self::URI, [], [], [], ['CONTENT_TYPE' => $type], $body)->assertStatus($status)
            ->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => $message]);
        $this->assertEquals($before, $this->savedState());
    }

    public static function missingIds(): array
    {
        return [['999'], ['41abc'], ['41.0'], ['+41']];
    }

    #[DataProvider('missingIds')]
    public function test_missing_or_malformed_id_takes_precedence_over_body_errors(string $id): void
    {
        $before = $this->savedState();
        foreach ([['application/json', '{'], ['text/plain', 'invalid'], ['application/json', '{}']] as [$type, $body]) {
            $this->call('PUT', '/api/v1/books/'.$id, [], [], [], ['CONTENT_TYPE' => $type], $body)
                ->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => '書籍が見つかりません。']);
        }
        $this->assertEquals($before, $this->savedState());
    }

    #[DataProviderExternal(BookStoreTest::class, 'conflictTimings')]
    public function test_another_books_isbn_is_rejected_even_with_its_id_in_the_body(bool $afterCheck): void
    {
        $before = $this->savedState();
        $isbn = '0000000000099';
        if ($afterCheck) {
            $this->db->listen(function (QueryExecuted $query) use ($isbn): void {
                if (str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'from "books"')) {
                    $this->book(99, ['isbn' => $isbn, 'user_id' => 8]);
                }
            });
        } else {
            $this->book(99, ['isbn' => $isbn, 'user_id' => 8]);
        }
        $this->putJson(self::URI, array_merge($this->valid, ['id' => 99, 'isbn' => $isbn]))
            ->assertUnprocessable()->assertExactJson([
                'message' => '入力内容に誤りがあります。', 'errors' => ['isbn' => ['このISBNは既に登録されています。']],
            ]);
        $this->assertEquals($before, $this->savedState());
        $this->assertSame($isbn, $this->db->table('books')->where('id', 99)->value('isbn'));
    }

    public function test_failure_after_detach_rolls_back_book_and_genres(): void
    {
        $before = $this->savedState();
        // An unrelated constraint fails during the attach phase of sync().
        $this->db->statement("CREATE TRIGGER reject_new_genre BEFORE INSERT ON book_genre
            WHEN NEW.genre_id = 4 BEGIN SELECT RAISE(ABORT, 'test pivot failure'); END");
        $this->call('PUT', self::URI, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($this->valid))
            ->assertStatus(500)->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => '処理に失敗しました。']);
        $this->assertEquals($before, $this->savedState());
    }

    public function test_cancelled_save_does_not_replace_genres(): void
    {
        $before = $this->savedState();
        Book::updating(fn () => false);
        $this->putJson(self::URI, $this->valid)->assertStatus(500)->assertExactJson(['message' => '処理に失敗しました。']);
        $this->assertEquals($before, $this->savedState());
    }
}
