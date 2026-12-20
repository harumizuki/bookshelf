<?php

namespace Tests\Feature\Seeders;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

abstract class SeederTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }
        config([
            'database.default' => 'seeder_memory',
            'database.connections' => ['seeder_memory' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
            ]],
        ]);
        $pdo = DB::connection()->getPdo();
        $this->assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame('', $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());

        foreach ([
            '2014_10_12_000000_create_users_table',
            '2026_11_19_000001_create_genres_table',
            '2026_11_19_000002_create_books_table',
            '2026_11_19_000004_create_book_genre_table',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        // SQLite requires the rating CHECK in CREATE TABLE rather than ALTER TABLE.
        DB::statement('CREATE TABLE reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users ON DELETE RESTRICT ON UPDATE RESTRICT,
            book_id INTEGER NOT NULL REFERENCES books ON DELETE CASCADE ON UPDATE RESTRICT,
            rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5), comment TEXT NOT NULL,
            created_at TEXT, updated_at TEXT
        )');
        (require database_path('migrations/2026_11_19_000005_create_favorites_table.php'))->up();
        (require database_path('migrations/2026_11_19_000006_create_review_likes_table.php'))->up();
    }
}
