<?php

namespace Tests\Feature\Books;

use App\Http\Controllers\BookController;
use App\Models\Book;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookEditTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private $database;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        $this->resolver = Model::getConnectionResolver();
        $this->database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $this->database);
        Model::setConnectionResolver($this->database);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function login(int $id = 7): User
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id, 'name' => '利用者']);
        $this->actingAs($user, 'web');

        return $user;
    }

    private function bookRow(): object
    {
        return (object) ['id' => 3, 'user_id' => 7, 'title' => '編集対象<script>', 'author' => '著者', 'isbn' => '0000000000001', 'published_date' => '2026-11-01', 'description' => '既存の説明', 'image_url' => 'https://example.com/book.png'];
    }

    private function selectUsing(callable $rows): void
    {
        // Real implicit binding and query construction, but no real PDO or database.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $connection->shouldReceive('select')->andReturnUsing($rows);
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);
    }

    public static function genreCounts(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('genreCounts')]
    public function test_owner_sees_existing_values_and_an_enabled_form(bool $hasGenres): void
    {
        $this->login();
        $queries = [];
        $this->selectUsing(function ($sql, $bindings) use (&$queries, $hasGenres) {
            $queries[] = $sql;
            if (count($queries) === 1) {
                $this->assertStringContainsString('from `books`', $sql);
                $this->assertEquals(['3'], $bindings);

                return [$this->bookRow()];
            }
            if (count($queries) === 2) {
                $this->assertStringContainsString('inner join `book_genre`', $sql);
                $this->assertStringContainsString('`book_genre`.`book_id` in (3)', $sql);

                return $hasGenres ? [(object) ['id' => 9, 'name' => '技術書', 'pivot_book_id' => 3, 'pivot_genre_id' => 9]] : [];
            }
            $this->assertCount(3, $queries);
            $this->assertSame('select * from `genres` order by `id` asc', $sql);

            return $hasGenres ? [(object) ['id' => 5, 'name' => '小説'], (object) ['id' => 9, 'name' => '技術書']] : [];
        });
        $response = $this->get('/books/3/edit')->assertOk()->assertViewIs('books.edit');
        $this->assertCount(3, $queries);
        $this->assertTrue($response->viewData('book')->relationLoaded('genres'));
        $this->assertSame($hasGenres ? [5, 9] : [], $response->viewData('genres')->modelKeys());
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//main//form[@method="POST"][@action="'.route('books.update', 3).'"]')->length);
        $this->assertSame(0, $xpath->query('//main//fieldset[@disabled]')->length);
        $this->assertSame('PUT', $xpath->query('//main//input[@name="_method"]')->item(0)->getAttribute('value'));
        $this->assertSame(session()->token(), $xpath->query('//main//input[@name="_token"]')->item(0)->getAttribute('value'));
        $this->assertSame(1, $xpath->query('//main//form//button[@type="submit"]')->length);
        foreach (['title', 'author', 'isbn', 'published_date', 'image_url'] as $field) {
            $input = $xpath->query('//main//form//input[@name="'.$field.'"]')->item(0);
            $this->assertNotNull($input);
            $this->assertSame($this->bookRow()->{$field}, $input->getAttribute('value'));
        }
        $this->assertSame('既存の説明', $xpath->query('//main//form//textarea[@name="description"]')->item(0)->textContent);
        $this->assertSame($hasGenres ? 2 : 0, $xpath->query('//main//input[@name="genres[]"]')->length);
        $this->assertSame($hasGenres ? 1 : 0, $xpath->query('//main//input[@name="genres[]"][@checked]')->length);
        if ($hasGenres) {
            $this->assertSame('9', $xpath->query('//main//input[@name="genres[]"][@checked]')->item(0)->getAttribute('value'));
        } else {
            $response->assertSee('ジャンルが登録されていません。先にジャンルを登録してください。');
        }
        $response->assertSee('href="'.route('books.show', 3).'"', false)
            ->assertSee('編集対象&lt;script&gt;', false)->assertDontSee('編集対象<script>', false);
        $this->assertTrue(Route::has('books.update'));
    }

    public function test_guest_is_rejected_before_binding(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->get('/books/3/edit')->assertRedirect(route('login'));
        $this->getJson('/books/3/edit')->assertUnauthorized();
    }

    public function test_other_user_cannot_load_relations_even_with_forged_input(): void
    {
        $this->login(8);
        $queries = 0;
        $this->selectUsing(function ($sql) use (&$queries) {
            $queries++;
            $this->assertStringContainsString('from `books`', $sql);

            return [$this->bookRow()];
        });
        $this->get('/books/3/edit?user_id=7&id=7')->assertForbidden();
        $this->assertSame(1, $queries);
    }

    public function test_controller_policy_denial_prevents_related_queries(): void
    {
        $user = $this->login();
        $queries = 0;
        $this->selectUsing(function ($sql) use (&$queries) {
            $queries++;
            $this->assertStringContainsString('from `books`', $sql);

            return [$this->bookRow()];
        });
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('update')->once()->with($user, Mockery::on(fn ($book) => $book->id === 3))->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->get('/books/3/edit')->assertForbidden();
        $this->assertSame(1, $queries);
    }

    public function test_missing_book_returns_404(): void
    {
        $this->login();
        $queries = 0;
        $this->selectUsing(function ($sql, $bindings) use (&$queries) {
            $queries++;
            $this->assertStringContainsString('from `books`', $sql);
            $this->assertEquals(['999'], $bindings);

            return [];
        });
        $this->get('/books/999/edit')->assertNotFound();
        $this->assertSame(1, $queries);
    }

    public static function ownerIds(): array
    {
        return [
            'both null' => [null, null, false],
            'user null' => [null, 7, false],
            'owner null' => [7, null, false],
            'integer and numeric string' => [7, '7', true],
            'different ids' => [7, 8, false],
        ];
    }

    #[DataProvider('ownerIds')]
    public function test_owner_policy_requires_non_null_matching_ids(?int $userId, int|string|null $ownerId, bool $allowed): void
    {
        $this->database->shouldNotReceive('connection');
        $user = new User;
        $user->setRawAttributes(['id' => $userId]);
        $book = new Book;
        $book->setRawAttributes(['id' => 3, 'user_id' => $ownerId]);

        $this->assertSame($userId, $user->getAuthIdentifier());
        $this->assertSame($ownerId, $book->user_id);
        $this->assertSame($allowed, Gate::forUser($user)->allows('update', $book));
    }

    public function test_route_and_owner_policy(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->match(Request::create('/books/3/edit', 'GET'));
        $this->assertSame('books.edit', $route->getName());
        $this->assertSame('books/{book}/edit', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(BookController::class.'@edit', $route->getActionName());
        $update = Route::getRoutes()->match(Request::create('/books/3', 'PUT'));
        $this->assertSame('books.update', $update->getName());
        $this->assertSame(['PUT'], $update->methods());
        $this->assertSame(['web', 'auth:web'], $update->gatherMiddleware());
        $this->assertSame(BookController::class.'@update', $update->getActionName());
        $this->assertTrue(Route::has('books.update'));
        $book = new Book;
        $book->setRawAttributes((array) $this->bookRow());
        $this->assertInstanceOf(BookPolicy::class, Gate::getPolicyFor($book));
        $this->assertFalse(Gate::forUser(null)->allows('update', $book));
        $this->assertTrue(Gate::forUser($this->login())->allows('update', $book));
        $this->assertFalse(Gate::forUser($this->login(8))->allows('update', $book));
    }
}
