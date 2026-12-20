<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Database\Connection;
use PDO;
use Tests\TestCase;

abstract class BookApiTestCase extends TestCase
{
    protected Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }
        config([
            'database.default' => 'book_api_memory',
            'database.connections' => ['book_api_memory' => ['driver' => 'sqlite', 'database' => ':memory:']],
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        $this->db = $this->app['db']->connection('book_api_memory');
        $pdo = $this->db->getPdo();
        $this->assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame('', $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);

        $this->createFixtureSchema();
    }

    protected function createFixtureSchema(): void
    {
        $this->db->statement('CREATE TABLE books (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, author TEXT, isbn TEXT, published_date TEXT, description TEXT, image_url TEXT, created_at TEXT, updated_at TEXT)');
        $this->db->statement('CREATE TABLE genres (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->statement('CREATE TABLE book_genre (book_id INTEGER, genre_id INTEGER, created_at TEXT, updated_at TEXT)');
        $this->db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, password TEXT, remember_token TEXT)');
        $this->db->statement('CREATE TABLE reviews (id INTEGER PRIMARY KEY, book_id INTEGER, user_id INTEGER, rating INTEGER, comment TEXT, created_at TEXT)');
    }

    protected function book(int $id, array $fields = []): void
    {
        $this->db->table('books')->insert(array_merge([
            'id' => $id, 'user_id' => 9, 'title' => '本'.$id, 'author' => '著者',
            'isbn' => str_pad((string) $id, 13, '0', STR_PAD_LEFT), 'published_date' => '1905-01-01',
            'created_at' => '2026-01-01 00:00:00',
        ], $fields));
    }
}
