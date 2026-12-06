<?php

namespace Tests\Feature\Api\V1;

use App\Models\Book;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

class BookStoreTest extends BookApiTestCase
{
    private const URI = '/api/v1/books';

    private array $valid = [
        'title' => '書籍', 'author' => '著者', 'isbn' => '0000000000001',
        'published_date' => '2024-02-29', 'genres' => [2, 1], 'user_id' => 7,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // These indexes exist in MySQL too. Only exercise them on the verified in-memory connection.
        $this->db->statement('CREATE UNIQUE INDEX books_isbn_unique ON books (isbn)');
        $this->db->statement('CREATE UNIQUE INDEX book_genre_pair ON book_genre (book_id, genre_id)');
        $this->db->table('genres')->insert([['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '随筆']]);
        $this->db->table('users')->insert(['id' => 7, 'name' => '登録者']);
    }

    public function test_guest_creates_book_and_genres_and_receives_its_public_representation(): void
    {
        $this->travelTo(now()->setDateTime(2026, 12, 6, 12, 0));
        $payload = array_merge($this->valid, [
            'title' => '  書籍  ', 'id' => 98, 'created_at' => '1999-01-01', 'updated_at' => '1999-01-01',
            'reviews_count' => 99, 'unknown' => 'ignore',
        ]);
        $response = $this->postJson(self::URI, $payload)->assertCreated();
        $location = route('api.v1.books.show', 1);
        $timestamp = '2026-12-06T12:00:00.000000Z';
        $response->assertHeader('Location', $location)->assertExactJson(['data' => [
            'id' => 1, 'user_id' => 7, 'title' => '書籍', 'author' => '著者', 'isbn' => '0000000000001',
            'published_date' => '2024-02-29', 'description' => null, 'image_url' => null,
            'created_at' => $timestamp, 'updated_at' => $timestamp,
            'genres' => [['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '随筆']],
            'reviews_count' => 0, 'reviews_avg_rating' => null,
        ]]);
        $this->assertSame(7, $this->db->table('books')->where('id', 1)->value('user_id'));
        $this->assertSame([1, 2], $this->db->table('book_genre')->where('book_id', 1)->orderBy('genre_id')->pluck('genre_id')->all());
        $this->getJson($location)->assertOk()->assertExactJson(['data' => [...$response->json('data'), 'reviews' => []]]);
    }

    public function test_size_and_date_boundaries_and_optional_values(): void
    {
        $url = 'https://example.com/'.str_repeat('a', 2028);
        $payload = array_merge($this->valid, [
            'title' => str_repeat('本', 255), 'author' => str_repeat('人', 255), 'description' => str_repeat('文', 10000),
            'image_url' => $url, 'published_date' => '1000-01-01', 'genres' => ['1'],
        ]);
        $this->postJson(self::URI, $payload)->assertCreated()
            ->assertJsonPath('data.description', $payload['description'])->assertJsonPath('data.image_url', $url)
            ->assertJsonPath('data.published_date', '1000-01-01');
        $this->postJson(self::URI, array_merge($payload, [
            'isbn' => '0000000000002', 'description' => null, 'image_url' => null, 'published_date' => '9999-12-31',
        ]))->assertCreated()->assertJsonPath('data.description', null)->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.published_date', '9999-12-31');
    }

    public function test_case_insensitive_json_media_type_keeps_web_string_normalization(): void
    {
        $body = json_encode(array_merge($this->valid, ['title' => '  本  ', 'description' => ' ', 'image_url' => '']));
        $this->call('POST', self::URI, [], [], [], ['CONTENT_TYPE' => 'Application/JSON; charset=UTF-8'], $body)
            ->assertCreated()->assertJsonPath('data.title', '本')->assertJsonPath('data.description', null)
            ->assertJsonPath('data.image_url', null);
    }

    public static function invalidFields(): array
    {
        return [
            ['title', str_repeat('本', 256)], ['title', true], ['author', str_repeat('著', 256)], ['author', []],
            ['isbn', 1234567890123], ['isbn', '１２３４５６７８９０１２３'], ['isbn', '123456789012'],
            ['isbn', '12345678901234'], ['isbn', '123-567890123'],
            ['published_date', '2025-02-29'], ['published_date', '2025-2-01'], ['published_date', '0999-12-31'],
            ['published_date', '10000-01-01'], ['published_date', []],
            ['description', str_repeat('文', 10001)], ['description', []],
            ['image_url', 'https://example.com/'.str_repeat('a', 2029)], ['image_url', 'ftp://example.com/a'],
            ['image_url', 7], ['genres', []], ['genres', '1'], ['genres', (object) [0 => 1]],
            ['genres', [2, '2'], 'genres.0'], ['genres', [99], 'genres.0'], ['genres', [0], 'genres.0'],
            ['genres', [true], 'genres.0'], ['genres', [[1]], 'genres.0'], ['genres', [1.2], 'genres.0'],
            ['user_id', 0], ['user_id', 9], ['user_id', 7.5], ['user_id', true], ['user_id', [7]],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_field_does_not_write(string $field, mixed $value, ?string $errorKey = null): void
    {
        $response = $this->postJson(self::URI, array_merge($this->valid, [$field => $value]))
            ->assertUnprocessable()->assertJsonPath('message', '入力内容に誤りがあります。');
        $errors = $response->json('errors');
        $this->assertArrayHasKey($errorKey ?? $field, $errors);
        $this->assertMatchesRegularExpression('/[ぁ-んァ-ヶ一-龯]/u', $errors[$errorKey ?? $field][0]);
        $this->assertEmptyTables();
    }

    public function test_required_values_must_come_from_json_body_even_without_accept(): void
    {
        $this->call('POST', self::URI.'?'.http_build_query($this->valid), [], [], [], [
            'CONTENT_TYPE' => 'application/json; charset=UTF-8',
        ], '{}')->assertUnprocessable()->assertHeader('Content-Type', 'application/json')->assertExactJson([
            'message' => '入力内容に誤りがあります。',
            'errors' => [
                'title' => ['タイトルを入力してください。'], 'author' => ['著者を入力してください。'],
                'isbn' => ['ISBNを入力してください。'], 'published_date' => ['出版日を入力してください。'],
                'genres' => ['ジャンルを1つ以上選択してください。'], 'user_id' => ['登録者IDを入力してください。'],
            ],
        ]);
        $this->assertEmptyTables();
    }

    public static function invalidBodies(): array
    {
        return [
            ['text/plain', '{}', 415, 'JSON形式で送信してください。'],
            ['application/x-www-form-urlencoded', 'user_id=7', 415, 'JSON形式で送信してください。'],
            ['application/json', '', 400, 'JSONの形式が正しくありません。'],
            ['application/json', '{"title":', 400, 'JSONの形式が正しくありません。'],
            ...array_map(fn ($body) => ['application/json', $body, 422, 'リクエスト本文はオブジェクトで指定してください。'],
                ['[]', '[{}]', '"書籍"', '0', 'true', 'null']),
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_body_errors_are_json_without_accept(string $type, string $body, int $status, string $message): void
    {
        $this->call('POST', self::URI, [], [], [], ['CONTENT_TYPE' => $type], $body)
            ->assertStatus($status)->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => $message]);
        $this->assertEmptyTables();
    }

    #[DataProvider('conflictTimings')]
    public function test_duplicate_isbn_before_or_after_validation_returns_the_same_field_error(bool $afterCheck): void
    {
        if ($afterCheck) {
            // Insert immediately after the uniqueness SELECT has read zero matches.
            $this->db->listen(function (QueryExecuted $query): void {
                if (str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'from "books"')) {
                    $this->book(99, ['user_id' => 7, 'isbn' => $this->valid['isbn']]);
                }
            });
        } else {
            $this->book(99, ['user_id' => 7, 'isbn' => $this->valid['isbn']]);
        }
        $this->call('POST', self::URI, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($this->valid))
            ->assertUnprocessable()->assertExactJson([
                'message' => '入力内容に誤りがあります。', 'errors' => ['isbn' => ['このISBNは既に登録されています。']],
            ]);
        $this->assertSame([99], $this->db->table('books')->pluck('id')->all());
        $this->assertSame(0, $this->db->table('book_genre')->count());
    }

    public static function conflictTimings(): array
    {
        return [[false], [true]];
    }

    public function test_unrelated_pivot_unique_failure_rolls_back_the_book_and_links(): void
    {
        Book::created(fn (Book $book) => $book->genres()->attach(1));
        $this->postJson(self::URI, $this->valid)->assertStatus(500)
            ->assertExactJson(['message' => '処理に失敗しました。']);
        $this->assertEmptyTables();
    }

    public function test_cancelled_book_save_returns_json_error_without_accept(): void
    {
        Book::creating(fn () => false);
        $this->call('POST', self::URI, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($this->valid))
            ->assertStatus(500)->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => '処理に失敗しました。']);
        $this->assertEmptyTables();
    }

    private function assertEmptyTables(): void
    {
        $this->assertSame(0, $this->db->table('books')->count());
        $this->assertSame(0, $this->db->table('book_genre')->count());
    }
}
