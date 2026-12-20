<?php

namespace Tests\Feature\Favorites;

use App\Http\Controllers\FavoriteController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Book;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FavoriteToggleTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Book $book;

    private User $user;

    private BelongsToMany $favorites;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        $this->book = new Book;
        $this->book->setRawAttributes(['id' => 42, 'user_id' => 8]);
        $this->book->exists = true;
        Route::bind('book', fn ($id) => (string) $id === '42' ? $this->book : abort(404));
        $this->user = Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 7]);
        $this->favorites = Mockery::mock(BelongsToMany::class);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function expectBookLock(bool $commit, bool $bookExists = true): void
    {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
        if ($commit) {
            $pdo->shouldReceive('commit')->once()->andReturn(true);
            $pdo->shouldNotReceive('rollBack');
        } else {
            $pdo->shouldReceive('inTransaction')->once()->andReturn(true);
            $pdo->shouldReceive('rollBack')->once()->andReturn(true);
            $pdo->shouldNotReceive('commit');
        }

        $connection = Mockery::mock(MySqlConnection::class.'[select]', [$pdo, 'testing'])->makePartial();
        $this->app['db']->shouldReceive('connection')->with(null)->andReturn($connection);
        $connection->shouldReceive('select')->once()->globally()->ordered()
            ->with('select `id` from `books` where `books`.`id` = ? limit 1 for update', [42], false)
            ->andReturnUsing(function () use ($connection, $bookExists) {
                $this->assertSame(1, $connection->transactionLevel());

                return $bookExists ? [(object) ['id' => 42]] : [];
            });
    }

    private function relation(bool $exists, bool $commit = true): void
    {
        $this->expectBookLock($commit);
        $this->user->shouldReceive('favoriteBooks')->once()->globally()->ordered()->andReturn($this->favorites);
        $this->favorites->shouldReceive('whereKey')->once()->with(42)->andReturnSelf();
        $this->favorites->shouldReceive('exists')->once()->andReturn($exists);
    }

    public static function owners(): array
    {
        return [[7], [8]];
    }

    #[DataProvider('owners')]
    public function test_add_uses_authenticated_user_and_route_book_only(int $bookOwner): void
    {
        $this->book->user_id = $bookOwner;
        $this->actingAs($this->user, 'web');
        $this->relation(false);
        $pivot = Mockery::mock(Pivot::class)->makePartial();
        $this->favorites->shouldReceive('newPivot')->once()->with(['user_id' => 7, 'book_id' => 42])->andReturn($pivot);
        $this->favorites->shouldNotReceive('detach');
        $pivot->shouldReceive('save')->once()->andReturnUsing(function () use ($pivot) {
            $this->assertTrue($pivot->timestamps);

            return true;
        });
        $this->from('/favorites')->post('/books/42/favorites', ['id' => 999, 'user_id' => 8, 'book_id' => 999])
            ->assertRedirect('/books/42')->assertSessionHas('success', 'お気に入りに追加しました。');
    }

    public function test_existing_favorite_is_removed_without_inserting_duplicate(): void
    {
        $this->actingAs($this->user, 'web');
        $this->relation(true);
        $this->favorites->shouldNotReceive('newPivot');
        $this->favorites->shouldReceive('detach')->once()->with(42)->andReturn(1);
        $this->post('/books/42/favorites', ['user_id' => 999])->assertRedirect('/books/42')
            ->assertSessionHas('success', 'お気に入りを解除しました。');
    }

    public function test_guest_and_missing_book_do_not_access_relation(): void
    {
        $this->user->shouldNotReceive('favoriteBooks');
        $this->post('/books/42/favorites')->assertRedirect('/login');
        $this->postJson('/books/42/favorites')->assertUnauthorized();
        $this->actingAs($this->user, 'web');
        $this->post('/books/999/favorites')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_book_deleted_after_route_binding_returns_404_without_toggling(): void
    {
        $this->actingAs($this->user, 'web');
        $this->expectBookLock(commit: false, bookExists: false);
        $this->user->shouldNotReceive('favoriteBooks');

        $this->post('/books/42/favorites')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_controller_honors_policy_denial_before_relation_access(): void
    {
        $this->actingAs($this->user, 'web');
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('favorite')->once()->with($this->user, $this->book)->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->user->shouldNotReceive('favoriteBooks');
        $this->post('/books/42/favorites')->assertForbidden()->assertSessionMissing('success');
    }

    public static function failures(): array
    {
        return [[false, false], [false, true], [true, false], [true, true]];
    }

    #[DataProvider('failures')]
    public function test_failures_propagate_without_success(bool $existing, bool $throws): void
    {
        $this->actingAs($this->user, 'web');
        $this->relation($existing, commit: false);
        $exception = new QueryException('testing', 'favorites mutation', [], new \RuntimeException('Simulated SQL failure, including unique conflict'));
        if ($existing) {
            $call = $this->favorites->shouldReceive('detach')->once()->with(42);
        } else {
            $pivot = Mockery::mock(Pivot::class)->makePartial();
            $this->favorites->shouldReceive('newPivot')->once()->with(['user_id' => 7, 'book_id' => 42])->andReturn($pivot);
            $call = $pivot->shouldReceive('save')->once();
        }
        if ($throws) {
            $call->andThrow($exception);
        } else {
            $call->andReturn($existing ? 0 : false);
        }
        $this->withoutExceptionHandling();
        try {
            $this->post('/books/42/favorites');
            $this->fail('Failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($throws) {
                $this->assertSame($exception, $caught);
            } else {
                $this->assertSame($existing ? 'Failed to remove favorite.' : 'Failed to add favorite.', $caught->getMessage());
            }
            $this->assertFalse(session()->has('success'));
        }
    }

    public function test_csrf_missing_is_419_and_valid_token_allows_toggle(): void
    {
        $this->actingAs($this->user, 'web');
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->withSession(['_token' => 'expected'])->post('/books/42/favorites')->assertStatus(419);
        $this->relation(true);
        $this->favorites->shouldReceive('detach')->once()->with(42)->andReturn(1);
        $this->post('/books/42/favorites', ['_token' => 'expected'])->assertRedirect('/books/42');
    }

    public function test_route_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/books/42/favorites', 'POST'));
        $this->assertSame('favorites.toggle', $route->getName());
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(FavoriteController::class.'@toggle', $route->getActionName());
        $this->assertTrue(Route::has('favorites.index'));
    }
}
