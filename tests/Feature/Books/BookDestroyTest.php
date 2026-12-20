<?php

namespace Tests\Feature\Books;

use App\Http\Controllers\BookController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Book;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookDestroyTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        // Only binding results and delete() are mocked. No real SQL or CASCADE.
        $this->book = Mockery::mock(Book::class)->makePartial();
        $this->book->setRawAttributes(['id' => 42, 'user_id' => 7, 'title' => '削除対象']);
        $this->book->exists = true;
        $this->book->shouldReceive('resolveRouteBinding')->andReturnUsing(fn ($id, $field = null) => (string) $id === '42' ? $this->book : null);
        $this->book->shouldNotReceive('genres');
        $this->book->shouldNotReceive('reviews');
        $this->book->shouldNotReceive('favoritedByUsers');
        $this->app->bind(Book::class, fn () => $this->book);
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

    public function test_owner_deletes_bound_book_and_returns_to_first_page(): void
    {
        $this->login();
        $this->book->shouldReceive('delete')->once()->andReturnUsing(function () {
            $this->assertSame(42, $this->book->id);
            $this->assertSame(7, $this->book->user_id);

            return true;
        });
        $this->from('/books?page=2')->delete('/books/42', ['id' => 999, 'user_id' => 888])
            ->assertStatus(302)->assertRedirect('/books')
            ->assertSessionHas('success', '書籍を削除しました。');
    }

    public function test_guest_is_rejected_without_deletion(): void
    {
        $this->book->shouldNotReceive('delete');
        $this->delete('/books/42')->assertRedirect('/login')->assertSessionMissing('success');
        $this->deleteJson('/books/42')->assertUnauthorized();
    }

    public function test_other_user_cannot_forge_ownership(): void
    {
        $this->login(8);
        $before = $this->book->getAttributes();
        $this->book->shouldNotReceive('delete');
        $this->delete('/books/42', ['id' => 42, 'user_id' => 7])->assertForbidden()->assertSessionMissing('success');
        $this->assertSame($before, $this->book->getAttributes());
    }

    public function test_missing_book_is_404(): void
    {
        $this->login();
        $this->book->shouldNotReceive('delete');
        $this->delete('/books/999')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_policy_runs_before_delete(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('delete')->once()->with($user, $this->book)->globally()->ordered()->andReturn(true);
        $this->app->instance(BookPolicy::class, $policy);
        $this->book->shouldReceive('delete')->once()->globally()->ordered()->andReturn(true);
        $this->delete('/books/42')->assertRedirect('/books');
    }

    public function test_controller_honors_policy_denial(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('delete')->once()->with($user, $this->book)->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->book->shouldNotReceive('delete');
        $this->delete('/books/42')->assertForbidden()->assertSessionMissing('success');
    }

    public static function ownerIds(): array
    {
        return [[null, null, false], [null, 7, false], [7, null, false], [7, '7', true], [7, 8, false]];
    }

    #[DataProvider('ownerIds')]
    public function test_delete_policy_matches_update_policy(?int $userId, int|string|null $ownerId, bool $allowed): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => $userId]);
        $this->book->user_id = $ownerId;
        $this->assertSame($ownerId, $this->book->user_id);
        $this->assertSame($allowed, Gate::forUser($user)->allows('delete', $this->book));
        $this->assertSame($allowed, Gate::forUser($user)->allows('update', $this->book));
        $this->assertFalse(Gate::forUser(null)->allows('delete', $this->book));
    }

    public static function failures(): array
    {
        return [['false'], ['exception']];
    }

    #[DataProvider('failures')]
    public function test_delete_failure_never_returns_success(string $failure): void
    {
        $this->login();
        $exception = new \RuntimeException('Simulated database failure');
        $delete = $this->book->shouldReceive('delete')->once();
        if ($failure === 'false') {
            $delete->andReturn(false);
        } else {
            $delete->andThrow($exception);
        }
        $this->withoutExceptionHandling();
        try {
            $this->delete('/books/42');
            $this->fail('Deletion failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($failure === 'false') {
                $this->assertSame('Failed to delete book.', $caught->getMessage());
            } else {
                $this->assertSame($exception, $caught);
            }
            $this->assertFalse(session()->has('success'));
        }
    }

    private function enforceCsrf(): void
    {
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_missing_csrf_rejects_delete(): void
    {
        $this->login();
        $this->enforceCsrf();
        $this->book->shouldNotReceive('delete');
        $this->withSession(['_token' => 'expected-token'])->delete('/books/42')->assertStatus(419)->assertSessionMissing('success');
    }

    public function test_valid_csrf_and_delete_method_override(): void
    {
        $this->login();
        $this->enforceCsrf();
        $this->book->shouldReceive('delete')->once()->andReturn(true);
        $this->withSession(['_token' => 'expected-token'])->post('/books/42', ['_method' => 'DELETE', '_token' => 'expected-token'])
            ->assertRedirect('/books')->assertSessionHas('success', '書籍を削除しました。');
    }

    public function test_route_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/books/42', 'DELETE'));
        $this->assertSame('books.destroy', $route->getName());
        $this->assertSame('books/{book}', $route->uri());
        $this->assertSame(['DELETE'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(BookController::class.'@destroy', $route->getActionName());
        $this->assertInstanceOf(BookPolicy::class, Gate::getPolicyFor($this->book));
    }
}
