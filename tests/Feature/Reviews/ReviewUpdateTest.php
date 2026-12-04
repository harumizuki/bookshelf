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
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReviewUpdateTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Review $review;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        $this->resolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        // Binding, relation loading and saving are mocked; no PDO or real DB access.
        $this->review = Mockery::mock(Review::class)->makePartial();
        $this->review->setRawAttributes(['id' => 42, 'book_id' => 3, 'user_id' => 7, 'rating' => 4, 'comment' => '保存済み', 'created_at' => '2026-12-01 12:00:00'], true);
        $this->review->exists = true;
        $book = new Book;
        $book->setRawAttributes(['id' => 3, 'user_id' => 8, 'title' => '対象書籍']);
        $this->review->setRelation('book', $book);
        $this->review->shouldReceive('resolveRouteBinding')->andReturnUsing(fn ($id, $field = null) => (string) $id === '42' ? $this->review : null);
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

    private function input(array $overrides = []): array
    {
        return array_replace(['rating' => '3', 'comment' => '更新後'], $overrides);
    }

    public static function validInputs(): array
    {
        return [[1, '短文'], ['5', str_repeat('あ', 1000)], ['3', '<script>感想</script>']];
    }

    #[DataProvider('validInputs')]
    public function test_owner_updates_only_rating_and_comment(int|string $rating, string $comment): void
    {
        $this->login();
        $before = $this->review->getAttributes();
        $this->review->shouldReceive('save')->once()->andReturnUsing(function () use ($before, $rating, $comment) {
            $this->assertTrue($this->review->exists);
            $this->assertSame(array_replace($before, ['rating' => $rating, 'comment' => $comment]), $this->review->getAttributes());

            return true;
        });
        $this->put('/reviews/42', $this->input(['rating' => $rating, 'comment' => $comment, 'id' => 999, 'user_id' => 8, 'book_id' => 999, 'created_at' => '2000-01-01']))
            ->assertStatus(302)->assertRedirect('/books/3')->assertSessionHas('success', 'レビューを更新しました。');
    }

    public function test_guest_and_missing_review_do_not_save(): void
    {
        $this->review->shouldNotReceive('save');
        $this->put('/reviews/42', $this->input())->assertRedirect('/login');
        $this->putJson('/reviews/42', $this->input())->assertUnauthorized();
        $this->login();
        $this->put('/reviews/999', $this->input())->assertNotFound()->assertSessionMissing('success');
    }

    public static function nonOwners(): array
    {
        return [[8], [9]];
    }

    #[DataProvider('nonOwners')]
    public function test_other_user_even_book_owner_is_forbidden_before_validation(int $id): void
    {
        $this->login($id);
        $before = $this->review->getAttributes();
        $this->review->shouldNotReceive('save');
        $this->put('/reviews/42?user_id=7', $this->input(['user_id' => 7, 'book_id' => 3]))->assertForbidden();
        $this->put('/reviews/42', ['rating' => [], 'user_id' => 7, 'book_id' => 3])->assertForbidden()->assertSessionMissing('errors')->assertSessionMissing('success');
        $this->assertSame($before, $this->review->getAttributes());
    }

    public function test_request_and_controller_both_authorize_before_save(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('update')->twice()->with($user, $this->review)->globally()->ordered()->andReturn(true);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldReceive('save')->once()->globally()->ordered()->andReturn(true);
        $this->put('/reviews/42', $this->input())->assertRedirect('/books/3');
    }

    public function test_controller_honors_denial_after_request_authorization(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('update')->twice()->with($user, $this->review)->andReturn(true, false);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldNotReceive('save');
        $this->put('/reviews/42', $this->input())->assertForbidden()->assertSessionMissing('success');
    }

    public static function invalidInputs(): array
    {
        // Registration and update intentionally share the same validation contract.
        return ReviewStoreTest::invalidInputs();
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_returns_to_edit_and_preserves_data(string $field, mixed $value, bool $missing, string $message): void
    {
        $this->login();
        $before = $this->review->getAttributes();
        $this->review->shouldNotReceive('save');
        $data = $this->input([$field => $value]);
        if ($missing) {
            unset($data[$field]);
        }
        $this->from('/books/999')->put('/reviews/42', $data)->assertRedirect('/reviews/42/edit')
            ->assertSessionHasErrors([$field => $message])->assertSessionMissing('success');
        $this->assertSame($before, $this->review->getAttributes());
        $this->review->shouldReceive('load')->once()->with('book')->andReturnSelf();
        $this->get('/reviews/42/edit')->assertOk()->assertSee($message);
    }

    public function test_error_keeps_valid_rating_and_escapes_comment(): void
    {
        $this->login();
        $this->review->shouldNotReceive('save');
        $this->review->shouldReceive('load')->with('book')->andReturnSelf();
        $this->put('/reviews/42', $this->input(['comment' => '']))->assertSessionHasInput('rating', '3');
        $this->get('/reviews/42/edit')->assertOk()->assertSee('x-data="{ rating: 3 }"', false);
        $this->put('/reviews/42', $this->input(['rating' => 6, 'comment' => '<script>旧入力</script>']))->assertSessionHasInput('comment', '<script>旧入力</script>');
        $this->get('/reviews/42/edit')->assertOk()->assertSee('<script>旧入力</script>')->assertDontSee('<script>旧入力</script>', false);
    }

    public static function failures(): array
    {
        return [['false'], ['exception']];
    }

    #[DataProvider('failures')]
    public function test_save_failures_propagate_without_success(string $failure): void
    {
        $this->login();
        $exception = new QueryException('testing', 'update reviews', [], new \RuntimeException('Simulated failure'));
        $save = $this->review->shouldReceive('save')->once();
        if ($failure === 'false') {
            $save->andReturn(false);
        } else {
            $save->andThrow($exception);
        }
        $this->withoutExceptionHandling();
        try {
            $this->put('/reviews/42', $this->input());
            $this->fail('Save failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($failure === 'false') {
                $this->assertSame('Failed to update review.', $caught->getMessage());
            } else {
                $this->assertSame($exception, $caught);
            }
            $this->assertFalse(session()->has('success'));
        }
    }

    public function test_csrf_and_put_method_override(): void
    {
        $this->login();
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->review->shouldReceive('save')->once()->andReturn(true);
        $this->withSession(['_token' => 'expected'])->put('/reviews/42', $this->input())->assertStatus(419);
        $this->post('/reviews/42', $this->input(['_method' => 'PUT', '_token' => 'expected']))
            ->assertRedirect('/books/3')->assertSessionHas('success', 'レビューを更新しました。');
    }

    public function test_route_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/reviews/42', 'PUT'));
        $this->assertSame('reviews.update', $route->getName());
        $this->assertSame(['PUT'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(ReviewController::class.'@update', $route->getActionName());
        $this->assertFalse(Route::has('reviews.destroy'));
    }
}
