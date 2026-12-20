<?php

namespace Tests\Feature\Genre;

use App\Http\Controllers\GenreController;
use App\Models\Genre;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreRoutesTest extends TestCase
{
    private ConnectionResolverInterface $originalResolver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->originalResolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        // No test routes or explicit route bindings: inspect the production collection.
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->originalResolver);
        parent::tearDown();
    }

    public static function routes(): array
    {
        return [
            ['GET', '/genres', 'genres', 'index'],
            ['GET', '/genres/create', 'genres/create', 'create'],
            ['POST', '/genres', 'genres', 'store'],
            ['GET', '/genres/7', 'genres/{genre}', 'show'],
            ['GET', '/genres/7/edit', 'genres/{genre}/edit', 'edit'],
            ['PUT', '/genres/7', 'genres/{genre}', 'update'],
            ['DELETE', '/genres/7', 'genres/{genre}', 'destroy'],
        ];
    }

    #[DataProvider('routes')]
    public function test_production_route_definition_and_matching(string $method, string $url, string $uri, string $action): void
    {
        $route = Route::getRoutes()->match(Request::create($url, $method));
        $this->assertSame('genres.'.$action, $route->getName());
        $this->assertSame($uri, $route->uri());
        $this->assertSame($method === 'GET' ? ['GET', 'HEAD'] : [$method], $route->methods());
        $this->assertSame(GenreController::class.'@'.$action, $route->getActionName());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('auth:web', $route->gatherMiddleware());
        $this->assertSame(url($url), route('genres.'.$action, str_contains($uri, '{genre}') ? ['genre' => 7] : []));
        $this->assertSame(str_contains($uri, '{genre}') ? '7' : null, $route->parameter('genre'));
    }

    #[DataProvider('routes')]
    public function test_guest_html_requires_login_before_db_access(string $method, string $url, string $uri, string $action): void
    {
        // Standard Feature tests bypass CSRF; this checks auth, not CSRF protection.
        $this->call($method, $url)->assertRedirect('/login');
        $this->assertGuest('web');
    }

    #[DataProvider('routes')]
    public function test_guest_json_is_unauthorized_before_db_access(string $method, string $url, string $uri, string $action): void
    {
        $this->json($method, $url)->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_no_duplicate_names_or_method_uri_pairs_and_exactly_seven_genre_routes(): void
    {
        $names = [];
        $pairs = [];
        $genres = [];
        foreach (Route::getRoutes() as $route) {
            if ($route->getName() !== null) {
                $this->assertNotContains($route->getName(), $names);
                $names[] = $route->getName();
            }
            foreach ($route->methods() as $method) {
                $pair = $method.' '.$route->uri();
                $this->assertNotContains($pair, $pairs);
                $pairs[] = $pair;
            }
            if (str_starts_with($route->uri(), 'genres')) {
                $genres[] = $route;
            }
        }
        $this->assertCount(7, $genres);
        $this->patchJson('/genres/7')->assertStatus(405);
    }

    public static function boundActions(): array
    {
        return [['GET', '/genres/7'], ['GET', '/genres/7/edit'], ['PUT', '/genres/7'], ['DELETE', '/genres/7']];
    }

    #[DataProvider('boundActions')]
    public function test_implicit_binding_uses_url_value_not_body_id(string $method, string $url): void
    {
        $genre = new Genre;
        $genre->setRawAttributes(['id' => 7, 'name' => '小説']);
        $lookup = Mockery::mock(Genre::class)->makePartial();
        // Only database lookup is replaced; Laravel's implicit-binding machinery runs.
        $lookup->shouldReceive('resolveRouteBinding')->once()->with('7', null)->andReturn($genre);
        $this->app->bind(Genre::class, fn () => $lookup);
        $route = Route::getRoutes()->match(Request::create($url, $method, ['id' => 999, 'genre' => 999]));
        $this->app['router']->substituteImplicitBindings($route);
        $this->assertSame($genre, $route->parameter('genre'));
    }
}
