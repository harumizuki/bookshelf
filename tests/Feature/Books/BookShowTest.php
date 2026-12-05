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

class BookShowTest extends TestCase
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

    // Real query construction and implicit binding; only SELECT results are simulated.
    // Every other query attempts PDO access and fails before accessing a real database.
    private function selectUsing(callable $rows): void
    {
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $connection->shouldReceive('select')->andReturnUsing($rows);
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);
    }

    public static function visitors(): array
    {
        return [[false, 0, 1], [true, 0, 1], [false, 2, 1], [true, 2, 1], [true, 0, 2], [true, 2, 2], [true, 0, 1, true], [true, 2, 2, false, true]];
    }

    #[DataProvider('visitors')]
    public function test_detail_binding_eager_loading_and_rendering(bool $authenticated, int $reviewCount, int $visitorId, bool $favorited = false, bool $liked = false): void
    {
        if ($authenticated) {
            $user = new User;
            $user->setRawAttributes(['id' => $visitorId, 'name' => '閲覧者', 'email' => 'reader@example.com']);
            $this->actingAs($user, 'web');
        }
        $queries = [];
        $this->selectUsing(function ($sql, $bindings) use (&$queries, $reviewCount, $favorited, $visitorId, $liked) {
            $queries[] = $sql;
            if (str_contains($sql, 'inner join `favorites`') || str_contains($sql, 'inner join `review_likes`')) {
                if (str_contains($sql, 'from `users`')) {
                    return array_map(fn ($id) => (object) ['id' => 2, 'name' => 'いいね利用者', 'pivot_review_id' => $id, 'pivot_user_id' => 2], [10, 11]);
                }

                if ($liked && str_contains($sql, 'inner join `review_likes`')) {
                    return array_map(fn ($id) => (object) ['id' => $id, 'pivot_user_id' => $visitorId, 'pivot_review_id' => $id], [10, 11]);
                }

                return $favorited && str_contains($sql, 'inner join `favorites`')
                    ? [(object) ['id' => 3, 'pivot_user_id' => $visitorId, 'pivot_book_id' => 3]]
                    : [];
            }
            if (str_contains($sql, 'from `books`')) {
                $this->assertStringContainsString('`id` = ?', $sql);
                $this->assertEquals(['3'], $bindings);

                return [(object) ['id' => 3, 'user_id' => 1, 'title' => '詳細の本', 'author' => '著者名', 'isbn' => '9781234567890', 'published_date' => '2026-11-01', 'description' => '本の説明', 'image_url' => null]];
            }
            if (str_contains($sql, 'from `genres`')) {
                $this->assertStringContainsString('`book_genre`.`book_id` in (3)', $sql);

                return [(object) ['id' => 5, 'name' => '小説', 'pivot_book_id' => 3, 'pivot_genre_id' => 5]];
            }
            if (str_contains($sql, 'from `reviews`')) {
                $this->assertStringContainsString('`reviews`.`book_id` in (3)', $sql);

                return $reviewCount ? array_map(fn ($id) => (object) ['id' => $id, 'book_id' => 3, 'user_id' => 1, 'rating' => 5, 'comment' => '感想'.$id, 'created_at' => '2026-11-20 12:00:00'], [10, 11]) : [];
            }
            $this->assertStringContainsString('from `users`', $sql);
            $this->assertStringContainsString('`users`.`id` in (1)', $sql);

            return [(object) ['id' => 1, 'name' => '投稿者']];
        });

        $response = $this->get('/books/3')->assertOk()->assertViewIs('books.show')
            ->assertSee('詳細の本')->assertSee('著者名')->assertSee('9781234567890')
            ->assertSee('2026-11-01')->assertSee('本の説明')->assertSee('小説')->assertSee('画像なし');
        $book = $response->viewData('book');
        $this->assertSame(3, $book->id);
        $this->assertTrue($book->relationLoaded('genres'));
        $this->assertTrue($book->relationLoaded('reviews'));
        $this->assertCount($reviewCount, $book->reviews);
        foreach ($book->reviews as $review) {
            $this->assertTrue($review->relationLoaded('user'));
            $this->assertTrue($review->relationLoaded('likedByUsers'));
            $response->assertSee($review->comment)->assertSee('投稿者')->assertSee('★★★★★')->assertSee('2026/11/20')->assertSee($liked ? 'いいね済み (1)' : 'いいね (1)');
        }
        if (! $reviewCount) {
            $response->assertSee('まだレビューはありません。');
        }
        $this->assertCount(($reviewCount ? 5 : 3) + ($authenticated ? 2 : 0), $queries);
        $response->assertSee('href="'.route('books.index').'"', false)->assertDontSee('href="#"', false);
        if ($authenticated) {
            $response->assertSee('レビューを投稿');
        } else {
            $response->assertSee('href="'.route('login').'"', false);
        }
        // No unavailable action is submitted to the current URL or a fake endpoint.
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame($authenticated ? ($visitorId === 1 ? 3 + $reviewCount : 2 + $reviewCount) : 0, $xpath->query('//main//form')->length);
        if ($authenticated && $visitorId === 1) {
            $response->assertSee('href="'.route('books.edit', $book).'"', false);
            $form = $xpath->query('//main//form[@action="'.route('books.destroy', $book).'"]')->item(0);
            $this->assertSame(route('books.destroy', $book), $form->getAttribute('action'));
            $this->assertSame('POST', $form->getAttribute('method'));
            $this->assertSame("return confirm('本当に削除しますか？')", $form->getAttribute('onsubmit'));
            $this->assertSame('DELETE', $xpath->query('.//input[@name="_method"]', $form)->item(0)->getAttribute('value'));
            $this->assertSame(session()->token(), $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'));
            $this->assertSame(1, $xpath->query('.//button[@type="submit"]', $form)->length);
        } else {
            $response->assertDontSee('href="'.route('books.edit', $book).'"', false);
        }
        $this->assertTrue(Route::has('books.edit'));
        $this->assertTrue(Route::has('books.destroy'));
        $this->assertTrue(Route::has('reviews.store'));
        $this->assertTrue(Route::has('reviews.edit'));
        foreach ($book->reviews as $review) {
            $likeForms = $xpath->query('//main//form[@action="'.route('reviews.like', $review).'"]');
            $this->assertSame($authenticated && $visitorId !== 1 ? 1 : 0, $likeForms->length);
            if ($likeForms->length) {
                $this->assertSame('POST', $likeForms->item(0)->getAttribute('method'));
                $this->assertSame(session()->token(), $xpath->query('.//input[@name="_token"]', $likeForms->item(0))->item(0)->getAttribute('value'));
            }
            if ($authenticated && $visitorId === 1) {
                $response->assertSee('href="'.route('reviews.edit', $review).'"', false);
                $forms = $xpath->query('//main//form[@action="'.route('reviews.destroy', $review).'"]');
                $this->assertSame(1, $forms->length);
                $form = $forms->item(0);
                $this->assertSame('POST', $form->getAttribute('method'));
                $this->assertSame("return confirm('本当に削除しますか？')", $form->getAttribute('onsubmit'));
                $this->assertSame('DELETE', $xpath->query('.//input[@name="_method"]', $form)->item(0)->getAttribute('value'));
                $this->assertSame(session()->token(), $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'));
                $this->assertSame(1, $xpath->query('.//button[@type="submit"]', $form)->length);
            } else {
                $response->assertDontSee('href="'.route('reviews.edit', $review).'"', false);
                $response->assertDontSee('action="'.route('reviews.destroy', $review).'"', false);
            }
        }
        if ($authenticated) {
            $response->assertSee('action="'.route('reviews.store', $book).'"', false);
            $forms = $xpath->query('//main//form[@action="'.route('favorites.toggle', $book).'"]');
            $this->assertSame(1, $forms->length);
            $form = $forms->item(0);
            $this->assertSame('POST', $form->getAttribute('method'));
            $this->assertSame(session()->token(), $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'));
            $this->assertSame($favorited ? 'お気に入りから削除' : 'お気に入りに追加', $xpath->query('.//button', $form)->item(0)->getAttribute('title'));
            $this->assertSame($favorited ? 'currentColor' : 'none', $xpath->query('.//svg', $form)->item(0)->getAttribute('fill'));
        }
        $this->assertTrue(Route::has('reviews.like'));
    }

    public function test_missing_book_returns_404_through_implicit_binding(): void
    {
        $queries = 0;
        $this->selectUsing(function ($sql, $bindings) use (&$queries) {
            $queries++;
            $this->assertStringContainsString('from `books`', $sql);
            $this->assertEquals(['999'], $bindings);

            return [];
        });
        $this->get('/books/999')->assertNotFound();
        $this->assertSame(1, $queries);
    }

    public function test_route_and_policy_are_public(): void
    {
        $this->database->shouldNotReceive('connection');
        $route = Route::getRoutes()->getByName('books.show');
        $this->assertSame('books/{book}', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web'], $route->gatherMiddleware());
        $this->assertSame(BookController::class.'@show', $route->getActionName());
        $this->assertInstanceOf(BookPolicy::class, Gate::getPolicyFor(Book::class));
        $this->assertTrue(Gate::forUser(null)->allows('view', new Book));
        $this->assertTrue(Gate::forUser(new User)->allows('view', new Book));
    }

    public function test_policy_denial_prevents_loading_related_data(): void
    {
        $queries = 0;
        $this->selectUsing(function () use (&$queries) {
            $queries++;

            return [(object) ['id' => 3]];
        });
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('view')->once()->with(null, Mockery::on(fn ($book) => $book->id === 3))->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->get('/books/3')->assertForbidden();
        $this->assertSame(1, $queries);
    }
}
