<?php

namespace Tests\Feature\Reviews;

use App\Http\Controllers\ReviewLikeController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Review;
use App\Models\User;
use App\Policies\ReviewPolicy;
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

class ReviewLikeTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Review $review;

    private User $user;

    private BelongsToMany $likes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        $this->review = new Review;
        $this->review->setRawAttributes(['id' => 42, 'user_id' => 8, 'book_id' => 3]);
        $this->review->exists = true;
        Route::bind('review', fn ($id) => (string) $id === '42' ? $this->review : abort(404));
        $this->user = Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 7]);
        $this->likes = Mockery::mock(BelongsToMany::class);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function expectReviewLock(bool $commit, bool $reviewExists = true): void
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
            ->with('select `id` from `reviews` where `reviews`.`id` = ? limit 1 for update', [42], false)
            ->andReturnUsing(function () use ($connection, $reviewExists) {
                $this->assertSame(1, $connection->transactionLevel());

                return $reviewExists ? [(object) ['id' => 42]] : [];
            });
    }

    private function relation(bool $exists, bool $commit = true): void
    {
        $this->expectReviewLock($commit);
        $this->user->shouldReceive('likedReviews')->once()->globally()->ordered()->andReturn($this->likes);
        $this->likes->shouldReceive('whereKey')->once()->with(42)->andReturnSelf();
        $this->likes->shouldReceive('exists')->once()->andReturn($exists);
    }

    public static function owners(): array
    {
        return [[8], [9]];
    }

    #[DataProvider('owners')]
    public function test_add_uses_authenticated_user_and_route_review_only(int $reviewOwner): void
    {
        $this->review->user_id = $reviewOwner;
        $this->actingAs($this->user, 'web');
        $this->relation(false);
        $pivot = Mockery::mock(Pivot::class)->makePartial();
        $this->likes->shouldReceive('newPivot')->once()->with(['user_id' => 7, 'review_id' => 42])->andReturn($pivot);
        $this->likes->shouldNotReceive('detach');
        $pivot->shouldReceive('save')->once()->andReturnUsing(function () use ($pivot) {
            $this->assertTrue($pivot->timestamps);

            return true;
        });
        $this->from('/favorites')->post('/reviews/42/like', ['id' => 999, 'user_id' => 8, 'book_id' => 999, 'review_id' => 999])
            ->assertRedirect('/books/3')->assertSessionHas('success', 'いいねしました。');
    }

    public function test_existing_like_is_removed_without_inserting_duplicate(): void
    {
        $this->actingAs($this->user, 'web');
        $this->relation(true);
        $this->likes->shouldNotReceive('newPivot');
        $this->likes->shouldReceive('detach')->once()->with(42)->andReturn(1);
        $this->post('/reviews/42/like', ['user_id' => 999])->assertRedirect('/books/3')
            ->assertSessionHas('success', 'いいねを解除しました。');
    }

    public function test_guest_and_missing_review_do_not_access_relation(): void
    {
        $this->user->shouldNotReceive('likedReviews');
        $this->post('/reviews/42/like')->assertRedirect('/login');
        $this->postJson('/reviews/42/like')->assertUnauthorized();
        $this->actingAs($this->user, 'web');
        $this->post('/reviews/999/like')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_review_deleted_after_route_binding_returns_404_without_toggling(): void
    {
        $this->actingAs($this->user, 'web');
        $this->expectReviewLock(commit: false, reviewExists: false);
        $this->user->shouldNotReceive('likedReviews');

        $this->post('/reviews/42/like')->assertNotFound()->assertSessionMissing('success');
    }

    public function test_controller_honors_policy_denial_before_relation_access(): void
    {
        $this->actingAs($this->user, 'web');
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('like')->once()->with($this->user, $this->review)->andReturn(false);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->user->shouldNotReceive('likedReviews');
        $this->post('/reviews/42/like')->assertForbidden()->assertSessionMissing('success');
    }

    public function test_self_like_is_denied_without_relation_access(): void
    {
        $this->actingAs($this->user, 'web');
        $this->review->user_id = '7';
        $this->user->shouldNotReceive('likedReviews');
        $this->post('/reviews/42/like', ['user_id' => 8, 'review_id' => 999, 'book_id' => 999])
            ->assertForbidden()->assertSessionMissing('success');
    }

    public static function ownerIds(): array
    {
        return [[null, null, false], [null, 8, false], [7, null, false], [7, '7', false], [7, '8', true]];
    }

    #[DataProvider('ownerIds')]
    public function test_like_policy_handles_null_and_numeric_string_ids(?int $userId, int|string|null $ownerId, bool $allowed): void
    {
        $this->user->id = $userId;
        $this->review->user_id = $ownerId;
        $this->assertSame($allowed, (new ReviewPolicy)->like($this->user, $this->review));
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
        $exception = new QueryException('testing', 'review_likes mutation', [], new \RuntimeException('Simulated SQL failure, including unique conflict'));
        if ($existing) {
            $call = $this->likes->shouldReceive('detach')->once()->with(42);
        } else {
            $pivot = Mockery::mock(Pivot::class)->makePartial();
            $this->likes->shouldReceive('newPivot')->once()->with(['user_id' => 7, 'review_id' => 42])->andReturn($pivot);
            $call = $pivot->shouldReceive('save')->once();
        }
        if ($throws) {
            $call->andThrow($exception);
        } else {
            $call->andReturn($existing ? 0 : false);
        }
        $this->withoutExceptionHandling();
        try {
            $this->post('/reviews/42/like');
            $this->fail('Failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($throws) {
                $this->assertSame($exception, $caught);
            } else {
                $this->assertSame($existing ? 'Failed to remove review like.' : 'Failed to add review like.', $caught->getMessage());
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
        $this->withSession(['_token' => 'expected'])->post('/reviews/42/like')->assertStatus(419);
        $this->relation(true);
        $this->likes->shouldReceive('detach')->once()->with(42)->andReturn(1);
        $this->post('/reviews/42/like', ['_token' => 'expected'])->assertRedirect('/books/3');
    }

    public function test_route_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/reviews/42/like', 'POST'));
        $this->assertSame('reviews.like', $route->getName());
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(ReviewLikeController::class.'@toggle', $route->getActionName());
        $this->assertSame('reviews/{review}/like', $route->uri());
    }
}
