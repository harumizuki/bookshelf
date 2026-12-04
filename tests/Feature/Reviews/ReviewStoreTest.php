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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReviewStoreTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Book $book;

    private Review $review;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        $this->resolver = Model::getConnectionResolver();
        $db = Mockery::mock(DatabaseManager::class);
        $db->shouldNotReceive('connection');
        $this->app->instance('db', $db);
        Model::setConnectionResolver($db);
        // Binding and persistence are simulated; every real DB connection is forbidden.
        $this->book = Mockery::mock(Book::class)->makePartial();
        $this->book->setRawAttributes(['id' => 42, 'user_id' => 7, 'title' => '対象書籍', 'author' => '著者', 'isbn' => '9781234567890', 'published_date' => '2026-01-01']);
        $this->book->exists = true;
        $this->book->setRelation('genres', new Collection);
        $this->book->setRelation('reviews', new Collection);
        $this->book->shouldReceive('resolveRouteBinding')->andReturnUsing(fn ($id, $field = null) => (string) $id === '42' ? $this->book : null);
        $this->book->shouldReceive('load')->with(['genres', 'reviews.user', 'reviews.likedByUsers'])->andReturnSelf();
        $this->app->bind(Book::class, fn () => $this->book);
        $this->review = Mockery::mock(Review::class)->makePartial();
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
        $user->setRawAttributes(['id' => $id, 'name' => '投稿者']);
        $user->setRelation('favoriteBooks', new Collection);
        $user->setRelation('likedReviews', new Collection);
        $this->actingAs($user, 'web');

        return $user;
    }

    private function input(array $overrides = []): array
    {
        return array_replace(['rating' => '5', 'comment' => '感想です。'], $overrides);
    }

    public static function validInputs(): array
    {
        return [[7, 1], [7, 5], [8, '1'], [8, '5'], [7, 3]];
    }

    #[DataProvider('validInputs')]
    public function test_success_accepts_owners_and_other_users_and_ignores_forged_ids(int $userId, int|string $rating): void
    {
        $this->login($userId);
        $this->review->shouldReceive('save')->once()->andReturnUsing(function () use ($userId, $rating) {
            $this->assertFalse($this->review->exists);
            $this->assertSame((int) $rating, $this->review->rating);
            $this->assertSame(['rating' => $rating, 'comment' => str_repeat('あ', 1000), 'user_id' => $userId, 'book_id' => 42], $this->review->getAttributes());

            return true;
        });
        $this->post('/books/42/reviews', $this->input(['rating' => $rating, 'comment' => str_repeat('あ', 1000), 'id' => 999, 'user_id' => 888, 'book_id' => 777, 'created_at' => '2000-01-01']))
            ->assertStatus(302)->assertRedirect('/books/42')->assertSessionHas('success', 'レビューを投稿しました。');
    }

    public function test_repeated_posts_are_not_blocked_by_application(): void
    {
        $this->login();
        $models = [];
        $this->app->bind(Review::class, function () use (&$models) {
            $review = Mockery::mock(Review::class)->makePartial();
            $review->shouldReceive('save')->once()->andReturn(true);
            $models[] = $review;

            return $review;
        });
        $this->post('/books/42/reviews', $this->input())->assertRedirect('/books/42');
        $this->post('/books/42/reviews', $this->input())->assertRedirect('/books/42');
        $this->assertCount(2, $models);
        $this->assertNotSame($models[0], $models[1]);
    }

    public function test_guest_and_missing_book_do_not_save(): void
    {
        $this->review->shouldNotReceive('save');
        $this->post('/books/42/reviews', $this->input())->assertRedirect('/login');
        $this->postJson('/books/42/reviews', $this->input())->assertUnauthorized();
        $this->login();
        $this->post('/books/999/reviews', $this->input())->assertNotFound()->assertSessionMissing('success');
    }

    public function test_controller_authorizes_before_saving(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('create')->once()->with($user, $this->book)->globally()->ordered()->andReturn(true);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldReceive('save')->once()->globally()->ordered()->andReturn(true);
        $this->post('/books/42/reviews', $this->input())->assertRedirect('/books/42');
    }

    public function test_policy_denial_does_not_save(): void
    {
        $user = $this->login();
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('create')->once()->with($user, $this->book)->andReturn(false);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->review->shouldNotReceive('save');
        $this->post('/books/42/reviews', $this->input())->assertForbidden()->assertSessionMissing('success');
    }

    public static function invalidInputs(): array
    {
        $cases = [];
        foreach ([0, 6, -1, 1.5, 1.0, true, false, [], ['nested' => [5]], 'abc', '1.5'] as $value) {
            $cases[] = ['rating', $value, false, $value === [] ? '評価を選択してください。' : '評価は1から5の整数で選択してください。'];
        }
        foreach ([null, ''] as $value) {
            $cases[] = ['rating', $value, false, '評価を選択してください。'];
        }
        $cases[] = ['rating', null, true, '評価を選択してください。'];
        foreach ([null, '', '   ', []] as $value) {
            $cases[] = ['comment', $value, false, 'レビューコメントを入力してください。'];
        }
        foreach ([['nested' => ['bad']], true, false, 123] as $value) {
            $cases[] = ['comment', $value, false, 'レビューコメントは文字列で入力してください。'];
        }
        $cases[] = ['comment', null, true, 'レビューコメントを入力してください。'];
        $cases[] = ['comment', str_repeat('あ', 1001), false, 'レビューコメントは1000文字以内で入力してください。'];

        return $cases;
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_returns_to_book_with_japanese_errors_without_saving(string $field, mixed $value, bool $missing, string $message): void
    {
        $this->login();
        $this->review->shouldNotReceive('save');
        $data = $this->input([$field => $value]);
        if ($missing) {
            unset($data[$field]);
        }
        $this->from('/unrelated')->post('/books/42/reviews', $data)->assertRedirect('/books/42')
            ->assertSessionHasErrors([$field => $message])->assertSessionMissing('success');
        $this->get('/books/42')->assertOk()->assertSee($message);
    }

    public function test_old_input_is_preserved_and_escaped_and_form_is_enabled(): void
    {
        $this->login(8);
        $this->review->shouldNotReceive('save');
        $comment = '<script>alert(1)</script>';
        $this->post('/books/42/reviews', $this->input(['rating' => '6', 'comment' => $comment]))->assertSessionHasInput('comment', $comment)->assertSessionHasInput('rating', '6');
        $response = $this->get('/books/42')->assertOk()->assertSee($comment)->assertDontSee($comment, false);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@action="'.route('reviews.store', $this->book).'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame('POST', $form->getAttribute('method'));
        $this->assertSame(session()->token(), $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'));
        $this->assertSame(0, $xpath->query('.//fieldset[@disabled] | .//button[@disabled]', $form)->length);
        $this->assertSame(1, $xpath->query('.//button[@type="submit"]', $form)->length);
    }

    public function test_valid_rating_is_selected_after_comment_error(): void
    {
        $this->login();
        $this->review->shouldNotReceive('save');
        $this->post('/books/42/reviews', $this->input(['rating' => '3', 'comment' => '']))->assertSessionHasInput('rating', '3');
        $this->get('/books/42')->assertOk()->assertSee('value="3" selected', false);
    }

    public static function failures(): array
    {
        return [['false'], ['exception']];
    }

    #[DataProvider('failures')]
    public function test_save_failure_propagates_without_success(string $failure): void
    {
        $this->login();
        $exception = new QueryException('testing', 'insert into reviews', [], new \RuntimeException('Simulated failure'));
        $expectation = $this->review->shouldReceive('save')->once();
        if ($failure === 'false') {
            $expectation->andReturn(false);
        } else {
            $expectation->andThrow($exception);
        }
        $this->withoutExceptionHandling();
        try {
            $this->post('/books/42/reviews', $this->input());
            $this->fail('Save failure must propagate.');
        } catch (\RuntimeException $caught) {
            if ($failure === 'false') {
                $this->assertSame('Failed to create review.', $caught->getMessage());
            } else {
                $this->assertSame($exception, $caught);
            }
            $this->assertFalse(session()->has('success'));
        }
    }

    public function test_csrf_is_required_and_valid_token_allows_post(): void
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
        $this->withSession(['_token' => 'expected'])->post('/books/42/reviews', $this->input())->assertStatus(419)->assertSessionMissing('success');
        $this->post('/books/42/reviews', $this->input(['_token' => 'expected']))->assertRedirect('/books/42');
    }

    public function test_route_and_policy_configuration(): void
    {
        $route = Route::getRoutes()->match(Request::create('/books/42/reviews', 'POST'));
        $this->assertSame('reviews.store', $route->getName());
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(ReviewController::class.'@store', $route->getActionName());
        $this->assertInstanceOf(ReviewPolicy::class, Gate::getPolicyFor(Review::class));
        $this->assertFalse(Gate::forUser(null)->allows('create', [Review::class, $this->book]));
    }
}
