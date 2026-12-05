<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookIndexTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }
        config([
            'database.default' => 'ap01_memory',
            'database.connections' => ['ap01_memory' => ['driver' => 'sqlite', 'database' => ':memory:']],
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        $this->db = $this->app['db']->connection('ap01_memory');
        $pdo = $this->db->getPdo();
        $this->assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame('', $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);

        $this->db->statement('CREATE TABLE books (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, author TEXT, isbn TEXT, published_date TEXT, description TEXT, image_url TEXT, created_at TEXT, updated_at TEXT)');
        $this->db->statement('CREATE TABLE genres (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->statement('CREATE TABLE book_genre (book_id INTEGER, genre_id INTEGER, created_at TEXT, updated_at TEXT)');
        $this->db->statement('CREATE TABLE reviews (id INTEGER PRIMARY KEY, book_id INTEGER, user_id INTEGER, rating INTEGER, comment TEXT)');
    }

    private function book(int $id, array $fields = []): void
    {
        $this->db->table('books')->insert(array_merge([
            'id' => $id, 'user_id' => 9, 'title' => '本'.$id, 'author' => '著者',
            'isbn' => str_pad((string) $id, 13, '0', STR_PAD_LEFT), 'published_date' => '1905-01-01',
            'created_at' => '2026-01-01 00:00:00',
        ], $fields));
    }

    private function searchIds(array $query): array
    {
        $response = $this->get('/api/v1/books?'.http_build_query($query))->assertOk();

        return array_column($response->json('data'), 'id');
    }

    public function test_combined_search_returns_all_genres_and_aggregate_for_each_book(): void
    {
        $this->book(1, ['title' => '夏目の本']);
        $this->book(2, ['author' => '作家 夏目']);
        $this->book(3, ['title' => '夏目選集']);
        $this->book(4);
        $this->db->table('genres')->insert([['id' => 2, 'name' => '随筆'], ['id' => 1, 'name' => '小説']]);
        foreach ([[1, 2], [1, 1], [2, 2], [3, 1], [4, 2]] as [$book, $genre]) {
            $this->db->table('book_genre')->insert(['book_id' => $book, 'genre_id' => $genre]);
        }
        foreach ([[7, 1], [7, 5], [8, 5]] as [$user, $rating]) {
            $this->db->table('reviews')->insert(['user_id' => $user, 'rating' => $rating, 'book_id' => 1, 'comment' => '非公開の一覧外項目']);
        }
        $this->assertSame([3, 2, 1], $this->searchIds(['keyword' => '夏目']));
        $this->assertSame([4, 2, 1], $this->searchIds(['genre_id' => 2]));
        $this->db->enableQueryLog();
        $response = $this->getJson('/api/v1/books?'.http_build_query(['keyword' => '夏目', 'genre_id' => 2]))->assertOk();
        $this->assertCount(4, $this->db->getQueryLog()); // genre exists, count, page, eager load
        [$second, $first] = $response->json('data');
        $this->assertSame([2, 1], array_column($response->json('data'), 'id'));
        $this->assertNull($second['reviews_avg_rating']);
        $this->assertSame(0, $second['reviews_count']);
        $this->assertSame([
            'id' => 1, 'user_id' => 9, 'title' => '夏目の本', 'author' => '著者',
            'isbn' => '0000000000001', 'published_date' => '1905-01-01', 'description' => null,
            'image_url' => null, 'created_at' => '2026-01-01T00:00:00.000000Z', 'updated_at' => null,
            'genres' => [['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '随筆']],
            'reviews_count' => 3, 'reviews_avg_rating' => 3.67,
        ], $first);
        $this->assertSame(['data', 'links', 'meta'], array_keys($response->json()));
    }

    public function test_literal_keyword_and_empty_filters(): void
    {
        $this->book(1, ['title' => '上下!%_巻', 'author' => '夏目 漱石']);
        $this->book(2, ['title' => '上下!ab巻', 'author' => '漱石 夏目']);
        $this->book(3, ['title' => '数字0', 'author' => '別人']);
        foreach (['%', '_', '!%_', '夏目 漱石'] as $word) {
            $this->assertSame([1], $this->searchIds(['keyword' => $word]));
        }
        $this->assertSame([3], $this->searchIds(['keyword' => '0']));
        $this->assertSame([], $this->searchIds(['keyword' => '0000000000001']));
        $this->assertSame([3, 2, 1], $this->searchIds(['unknown' => 'ignored', 'genre_id' => '', 'keyword' => '']));
        $this->assertSame([], $this->searchIds(['keyword' => str_repeat('あ', 255)]));
    }

    public static function pageSizes(): array
    {
        return [[0, 1, 20], [2, 2, 1], [20, 1, 20], [21, 1, 20], [21, 2, 20], [21, 100000, 20], [101, 1, 100]];
    }

    #[DataProvider('pageSizes')]
    public function test_pagination_and_stable_order(int $total, int $page, int $perPage): void
    {
        $this->db->table('genres')->insert(['id' => 1, 'name' => '小説']);
        for ($id = 1; $id <= $total; $id++) {
            $this->book($id, ['created_at' => $id === 1 ? '2026-02-02' : '2026-01-01']);
            $this->db->table('book_genre')->insert(['book_id' => $id, 'genre_id' => 1]);
        }
        $params = ['keyword' => '本', 'genre_id' => 1, 'unknown' => 'omit'];
        if ($perPage !== 20) {
            $params['per_page'] = $perPage;
        }
        if ($page !== 1) {
            $params['page'] = $page;
        }
        $response = $this->get('/api/v1/books?'.http_build_query($params))->assertOk();
        $offset = ($page - 1) * $perPage;
        $ids = $total > 0 ? [1] : [];
        for ($id = $total; $id >= 2; $id--) {
            $ids[] = $id;
        }
        $slice = array_slice($ids, $offset, $perPage);
        $this->assertSame($slice, array_column($response->json('data'), 'id'));
        $this->assertEqualsCanonicalizing(['current_page', 'last_page', 'per_page', 'from', 'to', 'total'], array_keys($response->json('meta')));
        $this->assertEquals([
            'total' => $total, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage, 'from' => $slice ? $offset + 1 : null, 'to' => $slice ? $offset + count($slice) : null,
        ], $response->json('meta'));
        $links = $response->json('links');
        $this->assertSame(['first', 'last', 'prev', 'next'], array_keys($links));
        $this->assertSame($page > 1, $links['prev'] !== null);
        $this->assertSame($page * $perPage < $total, $links['next'] !== null);
        foreach (array_filter($links) as $link) {
            parse_str(parse_url($link, PHP_URL_QUERY), $query);
            $this->assertSame('/api/v1/books', parse_url($link, PHP_URL_PATH));
            $this->assertSame('本', $query['keyword']);
            $this->assertSame('1', $query['genre_id']);
            if ($perPage !== 20) {
                $this->assertSame((string) $perPage, $query['per_page']);
            }
            $this->assertArrayNotHasKey('unknown', $query);
        }
    }

    public static function invalidInputs(): array
    {
        return [
            ['keyword', ['x'], 'キーワードは文字列で指定してください。'],
            ['keyword', str_repeat('あ', 256), 'キーワードは255文字以内で指定してください。'],
            ['genre_id', 0, 'ジャンルIDは正の整数で指定してください。'],
            ['genre_id', ['1'], 'ジャンルIDは正の整数で指定してください。'],
            ['genre_id', 999, '選択したジャンルは存在しません。'],
            ...array_map(fn ($v) => ['page', $v, 'ページ番号は1から100000の整数で指定してください。'], ['', 0, 100001, '1.5', [1]]),
            ...array_map(fn ($v) => ['per_page', $v, '1ページあたりの件数は1から100の整数で指定してください。'], ['', 0, 101, 'abc', [1]]),
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_queries_return_japanese_json_even_without_accept(string $field, mixed $value, string $message): void
    {
        $url = '/api/v1/books?'.http_build_query([$field => $value]);
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $this->get($url, $headers)->assertStatus(422)->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => '入力内容に誤りがあります。', 'errors' => [$field => [$message]]]);
        }
    }
}
