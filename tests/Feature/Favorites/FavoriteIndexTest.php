<?php

namespace Tests\Feature\Favorites;

use App\Http\Controllers\FavoriteController;
use App\Models\Book;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FavoriteIndexTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private DatabaseManager $database;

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

    private function login(int $id = 7): User
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id, 'name' => '利用者']);
        $this->actingAs($user, 'web');

        return $user;
    }

    public static function pages(): array
    {
        return [[0, 1, 7], [1, 1, 7], [10, 1, 7], [11, 1, 7], [11, 2, 7], [1, 1, 8]];
    }

    #[DataProvider('pages')]
    public function test_own_favorites_query_pagination_and_rendering(int $total, int $page, int $userId): void
    {
        $this->login($userId);
        // Real relation SQL and pagination; SELECT results are simulated and PDO is forbidden.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $offset = ($page - 1) * 10;
        $ids = array_slice($total ? range($total, 1) : [], $offset, 10);
        $queries = 0;
        $connection->shouldReceive('select')->times($total ? 2 : 1)
            ->andReturnUsing(function ($sql, $bindings) use ($total, $offset, $ids, $userId, &$queries) {
                $queries++;
                $this->assertStringContainsString('inner join `favorites` on `books`.`id` = `favorites`.`book_id`', $sql);
                $this->assertStringContainsString('where `favorites`.`user_id` = ?', $sql);
                $this->assertSame([$userId], $bindings);
                if (str_starts_with($sql, 'select count(*)')) {
                    return [(object) ['aggregate' => $total]];
                }
                $this->assertStringContainsString('order by `favorites`.`created_at` desc, `favorites`.`id` desc', $sql);
                $this->assertStringContainsString('limit 10 offset '.$offset, $sql);

                return array_map(fn ($id) => (object) [
                    'id' => $id, 'title' => '本人の本'.$id, 'author' => '著者'.$id, 'isbn' => '9781234567890',
                    'image_url' => $id % 2 ? null : 'https://example.com/book.png',
                    'pivot_user_id' => $userId, 'pivot_book_id' => $id,
                ], $ids);
            });
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);

        $response = $this->get('/favorites?page='.$page.'&user_id=999')->assertOk()->assertViewIs('favorites.index');
        $books = $response->viewData('books');
        $this->assertSame($total, $books->total());
        $this->assertSame(10, $books->perPage());
        $this->assertSame($page, $books->currentPage());
        $this->assertSame($ids, $books->pluck('id')->all());
        $this->assertSame($total ? 2 : 1, $queries);
        foreach ($books as $book) {
            $this->assertSame($userId, $book->pivot->user_id);
            $response->assertSee('本人の本'.$book->id)->assertSee('著者'.$book->id)->assertSee('9781234567890')
                ->assertSee('href="'.route('books.show', $book).'"', false)
                ->assertSee('action="'.route('favorites.toggle', $book).'"', false);
            $response->assertSee($book->image_url ?: 'No Image');
        }
        if (! $total) {
            $response->assertSee('お気に入りに登録された書籍はありません。')
                ->assertSee('href="'.route('books.index').'"', false);
        }
        if ($total > 10) {
            $response->assertSee('page='.($page === 1 ? 2 : 1), false);
        }
        // Both desktop and mobile navigation link to the newly registered GET route.
        $this->assertSame(2, substr_count($response->getContent(), 'href="'.route('favorites.index').'"'));
    }

    public function test_guests_do_not_query_database(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->get('/favorites')->assertRedirect('/login');
        $this->getJson('/favorites')->assertUnauthorized();
    }

    public function test_controller_authorizes_before_query(): void
    {
        $user = $this->login();
        $this->database->shouldNotReceive('connection');
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('viewFavorites')->once()->with($user)->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->get('/favorites')->assertForbidden();
    }

    public function test_route_and_policy(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->getByName('favorites.index');
        $this->assertSame('favorites', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(FavoriteController::class.'@index', $route->getActionName());
        $this->assertTrue(Gate::forUser(new User)->allows('viewFavorites', Book::class));
        $this->assertFalse(Gate::forUser(null)->allows('viewFavorites', Book::class));
    }
}
