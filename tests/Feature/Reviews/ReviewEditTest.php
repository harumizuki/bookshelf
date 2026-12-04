<?php

namespace Tests\Feature\Reviews;

use App\Http\Controllers\ReviewController;
use App\Models\Review;
use App\Models\User;
use App\Policies\ReviewPolicy;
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

class ReviewEditTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private $database;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        $this->resolver = Model::getConnectionResolver();
        $this->database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $this->database);
        Model::setConnectionResolver($this->database);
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

    private function row(): object
    {
        return (object) ['id' => 42, 'book_id' => 3, 'user_id' => 7, 'rating' => 4, 'comment' => '<script>感想</script>'];
    }

    private function selectUsing(callable $rows): void
    {
        // Real implicit binding and eager loading; SELECT results only are simulated.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $connection->shouldReceive('select')->andReturnUsing($rows);
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);
    }

    private function allowDisplay(): void
    {
        $this->selectUsing(function ($sql, $bindings) {
            if (str_contains($sql, 'from `reviews`')) {
                $this->assertEquals(['42'], $bindings);

                return [$this->row()];
            }
            $this->assertStringContainsString('from `books`', $sql);
            $this->assertStringContainsString('in (3)', $sql);

            return [(object) ['id' => 3, 'user_id' => 8, 'title' => '対象書籍']];
        });
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }

    public function test_owner_sees_values_and_enabled_update_with_cancel_link(): void
    {
        $this->login();
        $this->allowDisplay();
        $response = $this->get('/reviews/42/edit')->assertOk()->assertViewIs('reviews.edit')
            ->assertSee('対象書籍')->assertSee('<script>感想</script>')->assertDontSee('<script>感想</script>', false);
        $this->assertTrue($response->viewData('review')->relationLoaded('book'));
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//main//form[@method="POST"][@action="'.route('reviews.update', 42).'"]')->length);
        $this->assertSame('PUT', $xpath->query('//main//input[@name="_method"]')->item(0)->getAttribute('value'));
        $this->assertSame(session()->token(), $xpath->query('//main//input[@name="_token"]')->item(0)->getAttribute('value'));
        $this->assertSame(0, $xpath->query('//main//fieldset[@disabled]')->length);
        $this->assertSame(5, $xpath->query('//main//input[@name="rating"]')->length);
        $this->assertSame(1, $xpath->query('//main//input[@name="rating"][@checked]')->length);
        $this->assertSame('4', $xpath->query('//main//input[@name="rating"][@checked]')->item(0)->getAttribute('value'));
        $this->assertSame('<script>感想</script>', $xpath->query('//main//textarea[@name="comment"]')->item(0)->textContent);
        $this->assertSame(1, $xpath->query('//main//label[@for="comment"]//span')->length);
        $this->assertSame(0, $xpath->query('//main//button[@type="submit"][@disabled]')->length);
        $response->assertSee('href="'.route('books.show', 3).'"', false)->assertDontSee('href="#"', false);
        $this->assertTrue(Route::has('reviews.update'));
    }

    public static function starRatings(): array
    {
        return [[1], [3], [5]];
    }

    #[DataProvider('starRatings')]
    public function test_stars_are_cumulative_and_selection_binding_preserves_enabled_form(int $rating): void
    {
        $this->login();
        $this->selectUsing(function ($sql) use ($rating) {
            if (str_contains($sql, 'from `reviews`')) {
                $row = $this->row();
                $row->rating = $rating;

                return [$row];
            }

            return [(object) ['id' => 3, 'user_id' => 8, 'title' => '対象書籍']];
        });
        $response = $this->get('/reviews/42/edit')->assertOk();
        $xpath = $this->xpath($response->getContent());
        $stars = $xpath->query('//main//input[@name="rating"]/following-sibling::span');
        $yellow = 0;
        foreach ($stars as $index => $star) {
            $isYellow = str_contains($star->getAttribute('class'), 'text-yellow-400');
            $this->assertSame($index < $rating, $isYellow);
            $yellow += (int) $isYellow;
            $this->assertSame("{ 'text-yellow-400': rating >= ".($index + 1).", 'text-gray-300': rating < ".($index + 1).' }', $star->getAttribute(':class'));
        }
        $this->assertSame($rating, $yellow);
        foreach ($xpath->query('//main//input[@name="rating"]') as $input) {
            $this->assertSame('rating', $input->getAttribute('x-model.number'));
            $this->assertFalse($input->hasAttribute('disabled'));
        }
        $response->assertSee('x-data="{ rating: '.$rating.' }"', false);
        $button = $xpath->query('//main//button[@type="submit"]')->item(0);
        $this->assertFalse($button->hasAttribute('disabled'));
        $this->assertStringContainsString('bg-blue-500 hover:bg-blue-700', $button->getAttribute('class'));
        $this->assertSame(1, $xpath->query('//main//form[@method="POST"][@action="'.route('reviews.update', 42).'"]')->length);
        $this->assertSame('PUT', $xpath->query('//main//input[@name="_method"]')->item(0)->getAttribute('value'));
        $this->assertSame(session()->token(), $xpath->query('//main//input[@name="_token"]')->item(0)->getAttribute('value'));
    }

    public function test_guest_is_rejected_before_queries(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->get('/reviews/42/edit')->assertRedirect('/login');
        $this->getJson('/reviews/42/edit')->assertUnauthorized();
    }

    public static function nonOwners(): array
    {
        return [[8], [9]];
    }

    #[DataProvider('nonOwners')]
    public function test_other_users_including_book_owner_cannot_forge_review_ownership(int $id): void
    {
        $this->login($id);
        $count = 0;
        $this->selectUsing(function ($sql) use (&$count) {
            $count++;
            $this->assertStringContainsString('from `reviews`', $sql);

            return [$this->row()];
        });
        $this->call('GET', '/reviews/42/edit?user_id=7&book_id=3', ['id' => 42, 'user_id' => 7, 'book_id' => 3])->assertForbidden();
        $this->assertSame(1, $count);
    }

    public function test_policy_denial_prevents_book_loading(): void
    {
        $user = $this->login();
        $count = 0;
        $this->selectUsing(function ($sql) use (&$count) {
            $count++;
            $this->assertStringContainsString('from `reviews`', $sql);

            return [$this->row()];
        });
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('update')->once()->with($user, Mockery::on(fn ($review) => $review->id === 42))->andReturn(false);
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->get('/reviews/42/edit')->assertForbidden();
        $this->assertSame(1, $count);
    }

    public function test_authorization_precedes_book_loading(): void
    {
        $user = $this->login();
        $authorized = false;
        $policy = Mockery::mock(ReviewPolicy::class);
        $policy->shouldReceive('update')->once()->with($user, Mockery::on(fn ($review) => $review->id === 42))->andReturnUsing(function () use (&$authorized) {
            $authorized = true;

            return true;
        });
        $this->app->instance(ReviewPolicy::class, $policy);
        $this->selectUsing(function ($sql) use (&$authorized) {
            if (str_contains($sql, 'from `reviews`')) {
                $this->assertFalse($authorized);

                return [$this->row()];
            }
            $this->assertTrue($authorized);

            return [(object) ['id' => 3, 'user_id' => 8, 'title' => '対象書籍']];
        });
        $this->get('/reviews/42/edit')->assertOk();
    }

    public function test_missing_review_is_404(): void
    {
        $this->login();
        $count = 0;
        $this->selectUsing(function ($sql, $bindings) use (&$count) {
            $count++;
            $this->assertStringContainsString('from `reviews`', $sql);
            $this->assertEquals(['999'], $bindings);

            return [];
        });
        $this->get('/reviews/999/edit')->assertNotFound();
        $this->assertSame(1, $count);
    }

    public static function ownerIds(): array
    {
        return [[null, null, false], [null, 7, false], [7, null, false], [7, '7', true], [7, 7, true], [7, 8, false]];
    }

    #[DataProvider('ownerIds')]
    public function test_policy_requires_non_null_matching_ids(?int $userId, int|string|null $ownerId, bool $allowed): void
    {
        $this->database->shouldNotReceive('connection');
        $user = new User;
        $user->setRawAttributes(['id' => $userId]);
        $review = new Review;
        $review->setRawAttributes(['id' => 42, 'user_id' => $ownerId]);
        $this->assertSame($allowed, Gate::forUser($user)->allows('update', $review));
        $this->assertFalse(Gate::forUser(null)->allows('update', $review));
    }

    public static function oldInputs(): array
    {
        return [
            [['rating' => '3', 'comment' => '<b>旧入力</b>'], '3', '<b>旧入力</b>'],
            [['rating' => 3, 'comment' => '旧入力'], '3', '旧入力'],
            [['rating' => true, 'comment' => ['nested' => ['bad']]], null, ''],
            [['rating' => false, 'comment' => null], null, ''],
            [['rating' => ['nested' => [3]], 'comment' => true], null, ''],
            [['rating' => null, 'comment' => ''], null, ''],
            [['unrelated' => 'value'], null, ''],
        ];
    }

    #[DataProvider('oldInputs')]
    public function test_old_input_is_type_safe_escaped_and_does_not_restore_omitted_fields(array $old, ?string $rating, string $comment): void
    {
        $this->login();
        $this->allowDisplay();
        $response = $this->withSession(['_old_input' => $old])->get('/reviews/42/edit')->assertOk();
        $xpath = $this->xpath($response->getContent());
        $checked = $xpath->query('//main//input[@name="rating"][@checked]');
        $this->assertSame($rating === null ? 0 : 1, $checked->length);
        if ($rating !== null) {
            $this->assertSame($rating, $checked->item(0)->getAttribute('value'));
        }
        $this->assertSame($comment, $xpath->query('//main//textarea[@name="comment"]')->item(0)->textContent);
        $this->assertSame(0, $xpath->query('//main//textarea//b')->length);
        $response->assertDontSee('<b>旧入力</b>', false);
    }

    public function test_route_configuration(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->match(Request::create('/reviews/42/edit', 'GET'));
        $this->assertSame('reviews.edit', $route->getName());
        $this->assertSame('reviews/{review}/edit', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web', 'auth:web'], $route->gatherMiddleware());
        $this->assertSame(ReviewController::class.'@edit', $route->getActionName());
        $this->assertInstanceOf(ReviewPolicy::class, Gate::getPolicyFor(Review::class));
        $this->assertTrue(Route::has('reviews.update'));
        $this->assertFalse(Route::has('reviews.destroy'));
    }
}
