<?php

namespace Tests\Feature\Seeders;

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Database\Seeders\BookSeeder;
use Database\Seeders\GenreSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;
use Tests\TestCase;

class BasicSeederTest extends TestCase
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
    }

    public function test_seeders_create_the_specified_accounts_books_and_genre_links(): void
    {
        $this->seed([UserSeeder::class, GenreSeeder::class, BookSeeder::class]);

        $users = User::orderBy('id')->get();
        $this->assertSame([
            'yamada@example.com' => '山田太郎',
            'suzuki@example.com' => '鈴木花子',
            'tanaka@example.com' => '田中一郎',
            'sato@example.com' => '佐藤美咲',
            'takahashi@example.com' => '高橋健太',
        ], $users->pluck('name', 'email')->all());
        foreach ($users as $user) {
            $this->assertNotSame('password', $user->password);
            $this->assertTrue(Hash::check('password', $user->password));
        }
        $this->assertEqualsCanonicalizing(
            ['小説', 'ビジネス', '技術書', '自己啓発', 'エッセイ', '歴史', '科学', '芸術', '料理', '旅行'],
            Genre::pluck('name')->all()
        );

        $books = Book::with('genres')->get()->keyBy('isbn');
        $this->assertCount(11, $books);
        $this->assertDatabaseCount('book_genre', 16);
        foreach ([
            ['9784101010014', '吾輩は猫である', '夏目漱石', '1905-01-01', ['小説']],
            ['9784422100524', '人を動かす', 'D・カーネギー', '1936-10-01', ['ビジネス', '自己啓発']],
            ['9784873115658', 'リーダブルコード', 'Dustin Boswell', '2012-06-23', ['技術書']],
            ['9784863940246', '7つの習慣', 'スティーブン・R・コヴィー', '2013-08-30', ['ビジネス', '自己啓発']],
            ['9784101010021', '坊っちゃん', '夏目漱石', '1906-04-01', ['小説']],
            ['9784309226712', 'サピエンス全史', 'ユヴァル・ノア・ハラリ', '2016-09-08', ['歴史', '科学']],
            ['9784048930598', 'Clean Code', 'Robert C. Martin', '2017-12-18', ['技術書']],
            ['9784478025819', '嫌われる勇気', '岸見一郎・古賀史健', '2013-12-13', ['自己啓発']],
            ['9784163902302', '火花', '又吉直樹', '2015-03-11', ['小説']],
            ['9784822289607', 'FACTFULNESS', 'ハンス・ロスリング', '2019-01-11', ['ビジネス', '科学']],
            ['9784822251468', 'コンテナ物語', 'マルク・レビンソン', '2007-01-18', ['ビジネス', '歴史']],
        ] as $index => [$isbn, $title, $author, $date, $genres]) {
            $book = $books->get($isbn);
            $this->assertNotNull($book, $isbn);
            $this->assertSame($users->first()->id, $book->user_id);
            $this->assertSame($title, $book->title);
            $this->assertSame($author, $book->author);
            $this->assertSame($date, $book->published_date->toDateString());
            $this->assertMatchesRegularExpression('/[ぁ-んァ-ヶ一-龯]/u', $book->description);
            $this->assertSame('https://placehold.co/200x300/e2e8f0/475569?text='.($index + 1), $book->image_url);
            $this->assertEqualsCanonicalizing($genres, $book->genres->pluck('name')->all());
        }
    }

    public function test_rerunning_reuses_existing_records_and_restores_the_specified_links(): void
    {
        $seeders = [UserSeeder::class, GenreSeeder::class, BookSeeder::class];
        $this->seed($seeders);
        $passwords = User::pluck('password', 'id')->all();
        $book = Book::where('isbn', '9784422100524')->firstOrFail();
        $book->update(['description' => '既存の紹介文']);
        $book->genres()->sync([Genre::where('name', '旅行')->firstOrFail()->id]);

        $this->seed($seeders);

        $this->assertDatabaseCount('users', 5);
        $this->assertDatabaseCount('genres', 10);
        $this->assertDatabaseCount('books', 11);
        $this->assertDatabaseCount('book_genre', 16);
        $this->assertEquals($passwords, User::pluck('password', 'id')->all());
        $this->assertSame('既存の紹介文', $book->refresh()->description);
        $this->assertEqualsCanonicalizing(['ビジネス', '自己啓発'], $book->genres->pluck('name')->all());
    }
}
