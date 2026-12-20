<?php

namespace Tests\Feature\Books;

use App\Http\Controllers\BookController;
use App\Models\Book;
use App\Models\Genre;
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

class BookCreateTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private $database;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $this->database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $this->database);
        Model::setConnectionResolver($this->database);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function login(int $id = 1): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id, 'name' => '閲覧者', 'email' => 'reader@example.com']);
        $this->actingAs($user, 'web');
    }

    private function expectGenres(array $rows): void
    {
        // Construct the real query, but simulate SELECT results. PDO must never open.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $connection->shouldReceive('select')->once()->andReturnUsing(function ($sql, $bindings) use ($rows) {
            $this->assertSame('select * from `genres` order by `id` asc', $sql);
            $this->assertSame([], $bindings);

            return array_map(fn ($row) => (object) $row, $rows);
        });
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }

    public static function visitors(): array
    {
        return [[1, false], [2, false], [1, true], [2, true]];
    }

    #[DataProvider('visitors')]
    public function test_authenticated_users_can_view_all_genres_with_an_enabled_submission_form(int $id, bool $hasGenres): void
    {
        $this->login($id);
        $rows = $hasGenres ? [['id' => 3, 'name' => '小説'], ['id' => 9, 'name' => '技術書']] : [];
        $this->expectGenres($rows);
        $response = $this->get('/books/create')->assertOk()->assertViewIs('books.create')->assertSee('書籍の登録');
        $this->assertSame(array_column($rows, 'id'), $response->viewData('genres')->modelKeys());
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//main//form[@method="POST"][@action="'.route('books.store').'"]')->length);
        $this->assertSame(0, $xpath->query('//main//fieldset[@disabled]')->length);
        $this->assertSame(1, $xpath->query('//main//form//button[@type="submit"][not(@disabled)]')->length);
        foreach (['title', 'author', 'isbn', 'published_date', 'description', 'image_url'] as $name) {
            $this->assertSame(1, $xpath->query('//main//form//*[@name="'.$name.'"]')->length);
        }
        $this->assertSame(count($rows), $xpath->query('//main//input[@type="checkbox"][@name="genres[]"]')->length);
        foreach ($rows as $row) {
            $response->assertSee($row['name']);
            $this->assertSame(1, $xpath->query('//main//input[@name="genres[]"][@value="'.$row['id'].'"]')->length);
        }
        if (! $hasGenres) {
            $response->assertSee('ジャンルが登録されていません。先にジャンルを登録してください。');
        }
        $response->assertSee('href="'.route('books.index').'"', false)->assertDontSee('href="#"', false);
        $this->assertTrue(Route::has('books.store'));
    }

    public function test_guests_are_redirected_and_json_requests_are_unauthorized_before_queries(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->get('/books/create')->assertRedirect(route('login'));
        $this->getJson('/books/create')->assertUnauthorized();
    }

    public function test_policy_denial_precedes_genre_query(): void
    {
        $this->login();
        $this->database->shouldNotReceive('connection');
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('create')->once()->with(Mockery::type(User::class))->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->get('/books/create')->assertForbidden();
    }

    public function test_route_resolution_policy_and_post_endpoint(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->match(Request::create('/books/create', 'GET'));
        $this->assertSame('books.create', $route->getName());
        $this->assertSame(BookController::class.'@create', $route->getActionName());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame('books.show', Route::getRoutes()->match(Request::create('/books/3', 'GET'))->getName());
        $this->assertFalse(Gate::forUser(null)->allows('create', Book::class));
        $this->assertTrue(Gate::forUser(new User)->allows('create', Book::class));
        $this->assertTrue(Route::has('books.store'));
        $post = Route::getRoutes()->match(Request::create('/books', 'POST'));
        $this->assertSame('books.store', $post->getName());
        $this->assertSame(['web', 'auth:web'], $post->gatherMiddleware());
        $this->assertSame(BookController::class.'@store', $post->getActionName());
    }

    public static function malformedGenres(): array
    {
        return [['3'], [null], [true], [[['nested']]], [[true]], [[false]], [[null]], [[[3]]]];
    }

    #[DataProvider('malformedGenres')]
    public function test_malformed_old_input_does_not_break_rendering(mixed $genres): void
    {
        $this->login();
        $this->expectGenres([['id' => 3, 'name' => '小説']]);
        $old = array_fill_keys(['title', 'author', 'isbn', 'published_date', 'description', 'image_url'], ['invalid']);
        $old['genres'] = $genres;
        $response = $this->withSession(['_old_input' => $old])->get('/books/create')->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(0, $xpath->query('//main//input[@name="genres[]"][@checked]')->length);
        $this->assertSame('', $xpath->query('//main//input[@name="title"]')->item(0)->getAttribute('value'));
    }

    public static function validGenreSelections(): array
    {
        return [[['3']], [[3]], [['3', true, false, null, [9]]]];
    }

    #[DataProvider('validGenreSelections')]
    public function test_valid_old_input_is_escaped_and_genre_selection_is_preserved(array $genres): void
    {
        $this->login();
        $this->expectGenres([['id' => 3, 'name' => '小説'], ['id' => 9, 'name' => '技術書']]);
        $response = $this->withSession(['_old_input' => ['title' => '<script>alert(1)</script>', 'description' => '入力した説明', 'genres' => $genres]])
            ->get('/books/create')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('入力した説明');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//main//input[@name="genres[]"][@value="3"][@checked]')->length);
        $this->assertSame(1, $xpath->query('//main//input[@name="genres[]"][@checked]')->length);
    }

    public function test_shared_form_keeps_existing_book_values_and_date_format(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->withViewErrors([]);
        $genre = new Genre;
        $genre->setRawAttributes(['id' => 3, 'name' => '小説']);
        $book = new Book;
        $book->setRawAttributes(['title' => '既存の本', 'author' => '著者', 'isbn' => '9781234567890', 'published_date' => '2026-11-01', 'description' => '説明', 'image_url' => 'https://example.com/book.png']);
        $book->setRelation('genres', collect([$genre]));
        $view = $this->view('books._form', ['book' => $book, 'genres' => collect([$genre])]);
        $view->assertSee('既存の本')->assertSee('value="2026-11-01"', false)->assertSee('https://example.com/book.png');
        $this->assertSame(1, $this->xpath((string) $view)->query('//input[@name="genres[]"][@checked]')->length);
    }
}
