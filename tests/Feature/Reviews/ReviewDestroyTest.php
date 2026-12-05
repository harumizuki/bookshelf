<?php

namespace Tests\Feature\Reviews;

use App\Http\Controllers\ReviewController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use App\Policies\ReviewPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReviewDestroyTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Review $review;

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
        $this->review = Mockery::mock(Review::class)->makePartial();
        $this->review->setRawAttributes(['id' => 42, 'book_id' => 3, 'user_id' => 7, 'rating' => 4, 'comment' => '削除対象']);
        $this->review->exists = true;
        $this->review->shouldReceive('resolveRouteBinding')->andReturnUsing(fn ($id, $field = null) => (string) $id === '42' ? $this->review : null);
        $book = new Book;
        $book->setRawAttributes(['id' => 3, 'user_id' => 8]);
        $this->review->setRelation('book', $book);
        $this->review->shouldNotReceive('likedByUsers');
        $this->review->shouldNotReceive('load');
        $this->app->bind(Review::class, fn () => $this->review);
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

    public function test_owner_deletes_bound_review_and_returns_to_its_book(): void
    {
        $this->login();
        $this->review->shouldReceive('delete')->once()->andReturnUsing(function () {
            $this->assertSame(42, $this->review->id);
            $this->assertSame(7, $this->review->user_id);

            return true;
        });
        $this->from('/books?page=2')->delete('/reviews/42', ['id' => 999, 'user_id' => 888, 'book_id' => 999])
            ->assertStatus(302)->assertRedirect('/books/3')
            ->assertSessionHas('success', 'レビューを削除しました。');
    }

    public function test_guest_is_rejected_without_deletion(): void
    {
        $this->review->shouldNotReceive('delete');
        $this->delete('/reviews/42')->assertRedirect('/login')->assertSessionMissing('success');
        $this->deleteJson('/reviews/42')->assertUnauthorized();
    }

    public static function nonOwners(): array
    {
        return [[8], [9]];
    }

    #[DataProvider('nonOwners')]
    public function test_other_user_including_book_owner_cannot_forge_ownership(int $userId): void
    {
        $this->login($userId);
        $before = $this->review->getAttributes();
        $this->review->shouldNotReceive('delete');
        $this->delete('/reviews/42', ['id' => 42, 'user_id' => 7, 'book_id' => 999])->assertForbidden()->assertSessionMissing('success');
        $this->assertSame($before, $this->review->getAttributes());
    }

    public function test_missing_review_is_404(): void
    {
        $this->login();
        $this->review->shouldNotReceive('delete');
        $this->delete('/reviews/999')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_policy_runs_before_delete(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('delete')->once()->with($user, $this->review)->globally()->ordered()->andReturn(true);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldReceive('delete')->once()->globally()->ordered()->andReturn(true);
        $this->delete('/reviews/42')->assertRedirect('/books/3');
    }

    public function test_controller_honors_policy_denial(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('delete')->once()->with($user, $this->review)->andReturn(false);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldNotReceive('delete');
        $this->delete('/reviews/42')->assertForbidden()->assertSessionMissing('success');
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
        $this->review->user_id = $ownerId;
        $this->assertSame($ownerId, $this->review->user_id);
        $this->assertSame($allowed, Gate::forUser($user)->allows('delete', $this->review));
        $this->assertSame($allowed, Gate::forUser($user)->allows('update', $this->review));
        $this->assertFalse(Gate::forUser(null)->allows('delete', $this->review));
    }

    public static function failures(): array
    {
        return [['false'], ['exception']];
    }

    #[DataProvider('failures')]
    public function test_delete_failure_never_returns_success(string $failure): void
    {
        $this->login();
        $exception = new QueryException('testing', 'delete from reviews', [], new \RuntimeException('Simulated database failure'));
        $delete = $this->review->shouldReceive('delete')->once();
        if ($failure === 'false') {
            $delete->andReturn(false);
        } else {
            $delete->andThrow($exception);
        }
        $this->withoutExceptionHandling();
        try {
            $this->delete('/reviews/42');
            $this->fail('Deletion failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($failure === 'false') {
                $this->assertSame('Failed to delete review.', $caught->getMessage());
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
        $this->review->shouldNotReceive('delete');
        $this->withSession(['_token' => 'expected-token'])->delete('/reviews/42')->assertStatus(419)->assertSessionMissing('success');
    }

    public function test_valid_csrf_and_delete_method_override(): void
    {
        $this->login();
        $this->enforceCsrf();
        $this->review->shouldReceive('delete')->once()->andReturn(true);
        $this->withSession(['_token' => 'expected-token'])->post('/reviews/42', ['_method' => 'DELETE', '_token' => 'expected-token'])
            ->assertRedirect('/books/3')->assertSessionHas('success', 'レビューを削除しました。');
    }

    public function test_route_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/reviews/42', 'DELETE'));
        $this->assertSame('reviews.destroy', $route->getName());
        $this->assertSame('reviews/{review}', $route->uri());
        $this->assertSame(['DELETE'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(ReviewController::class.'@destroy', $route->getActionName());
        $this->assertInstanceOf(ReviewPolicy::class, Gate::getPolicyFor($this->review));
    }
}
