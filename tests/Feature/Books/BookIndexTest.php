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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookIndexTest extends TestCase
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

    public static function pages(): array
    {
        $cases = [];
        foreach ([false, true] as $authenticated) {
            foreach ([[0, 1], [1, 1], [10, 1], [11, 1], [11, 2]] as [$total, $page]) {
                $cases[] = [$authenticated, $total, $page];
            }
        }

        return $cases;
    }

    #[DataProvider('pages')]
    public function test_public_index_query_pagination_and_rendering(bool $authenticated, int $total, int $page): void
    {
        if ($authenticated) {
            $user = new User;
            $user->setRawAttributes(['id' => 1, 'name' => '利用者', 'email' => 'reader@example.com']);
            $this->actingAs($user, 'web');
        }
        // Real query construction, pagination and eager-loading; SELECT rows are simulated.
        // No SQL is sent to a database, and PDO access fails immediately.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $offset = ($page - 1) * 10;
        $ids = array_slice($total ? range($total, 1) : [], $offset, 10);
        $queries = [];
        $connection->shouldReceive('select')->times($total === 0 ? 1 : 3)
            ->andReturnUsing(function ($sql, $bindings) use ($total, $offset, $ids, &$queries) {
                $queries[] = $sql;
                if (str_starts_with($sql, 'select count(*) as aggregate from `books`')) {
                    return [(object) ['aggregate' => $total]];
                }
                if (str_contains($sql, 'from `books`')) {
                    $this->assertStringContainsString('avg(`reviews`.`rating`)', $sql);
                    $this->assertStringContainsString('`books`.`id` = `reviews`.`book_id`', $sql);
                    $this->assertStringContainsString('as `reviews_avg_rating`', $sql);
                    $this->assertStringNotContainsString('distinct', strtolower($sql));
                    $this->assertStringNotContainsString('group by', strtolower($sql));
                    $this->assertStringContainsString('order by `created_at` desc, `id` desc', $sql);
                    $this->assertStringContainsString('limit 10 offset '.$offset, $sql);

                    return array_map(fn ($id) => (object) [
                        'id' => $id, 'title' => '書籍'.$id, 'author' => '著者'.$id,
                        'image_url' => $id % 2 ? null : 'https://example.com/book.png',
                        'reviews_avg_rating' => $id % 2 ? 11 / 3 : null,
                    ], $ids);
                }
                $this->assertStringContainsString('from `genres` inner join `book_genre`', $sql);
                $eagerIds = $ids;
                sort($eagerIds);
                $this->assertStringContainsString('`book_genre`.`book_id` in ('.implode(', ', $eagerIds).')', $sql);

                return array_map(fn ($id) => (object) [
                    'id' => 5, 'name' => '小説', 'pivot_book_id' => $id, 'pivot_genre_id' => 5,
                ], $ids);
            });
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);

        $response = $this->get('/books?page='.$page)->assertOk()->assertViewIs('books.index');
        $books = $response->viewData('books');
        $this->assertSame($total, $books->total());
        $this->assertSame(10, $books->perPage());
        $this->assertSame($page, $books->currentPage());
        $this->assertSame($ids, $books->pluck('id')->all());
        $this->assertSame($total === 0 ? 1 : 3, count($queries));
        foreach ($books as $book) {
            $this->assertTrue($book->relationLoaded('genres'));
            $this->assertSame('小説', $book->genres->first()->name);
            $response->assertSee('書籍'.$book->id)->assertSee('著者'.$book->id);
        }
        if ($total === 0) {
            $response->assertSee('書籍が登録されていません。');
        } else {
            $response->assertSee('小説');
            if (collect($ids)->contains(fn ($id) => $id % 2 === 1)) {
                $response->assertSee('(3.7)')->assertSee('画像なし');
            }
        }
        if ($total > 10) {
            $response->assertSee('page='.($page === 1 ? 2 : 1), false);
        }
        $this->assertTrue(Route::has('books.create'));
        $response->assertSee('href="'.route('books.create').'"', false);
        $this->assertTrue(Route::has('books.show'));
        foreach ($books as $book) {
            $response->assertSee('href="'.route('books.show', $book).'"', false);
        }
        $response->assertSee('href="'.route('ranking.index').'"', false)->assertDontSee('href="#"', false);
    }

    public function test_route_and_policy_allow_guests_and_users(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->getByName('books.index');
        $this->assertSame('books', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(BookController::class.'@index', $route->getActionName());
        $this->assertSame(['web'], $route->gatherMiddleware());
        $this->assertInstanceOf(BookPolicy::class, Gate::getPolicyFor(Book::class));
        $this->assertTrue(Gate::forUser(null)->allows('viewAny', Book::class));
        $this->assertTrue(Gate::forUser(new User)->allows('viewAny', Book::class));
    }

    public function test_controller_authorizes_before_querying(): void
    {
        $this->database->shouldNotReceive('connection');
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('viewAny')->once()->with(null)->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->get('/books')->assertForbidden();
    }
}
