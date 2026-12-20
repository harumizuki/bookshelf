<?php

namespace Tests\Feature\Ranking;

use App\Http\Controllers\RankingController;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Route;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RankingIndexTest extends TestCase
{
    private ?ConnectionResolverInterface $resolver = null;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = Model::getConnectionResolver();
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required for the isolated in-memory ranking test.');
        }
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        // Explicit in-memory PDO only. Never resolve any configured MySQL connection.
        $pdo = new PDO('sqlite::memory:');
        $this->assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame('', $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
        $this->connection = new SQLiteConnection($pdo, ':memory:');
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('connection')->with(null)->andReturn($this->connection);
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        // Minimal fixture schema for aggregation, not production migration/FK validation.
        $this->connection->statement('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT, author TEXT, image_url TEXT)');
        $this->connection->statement('CREATE TABLE reviews (id INTEGER PRIMARY KEY, book_id INTEGER, user_id INTEGER, rating INTEGER)');
        $this->connection->enableQueryLog();
    }

    protected function tearDown(): void
    {
        if ($this->resolver !== null) {
            Model::setConnectionResolver($this->resolver);
        }
        parent::tearDown();
    }

    private function book(int $id, array $ratings): void
    {
        $this->connection->table('books')->insert(['id' => $id, 'title' => '書籍'.$id, 'author' => '著者'.$id, 'image_url' => null]);
        foreach ($ratings as $rating) {
            $this->connection->table('reviews')->insert(['book_id' => $id, 'user_id' => 7, 'rating' => $rating]);
        }
    }

    private function ranking(array $ids)
    {
        $this->connection->flushQueryLog();
        $response = $this->get('/ranking')->assertOk()->assertViewIs('ranking.index');
        $this->assertSame($ids, $response->viewData('rankedBooks')->pluck('id')->all());
        $queries = $this->connection->getQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('order by "reviews_avg_rating" desc, "books"."id" asc limit 10', $queries[0]['query']);

        return $response;
    }

    public static function boundaries(): array
    {
        return [[0, false], [1, false], [10, false], [11, false], [0, true], [1, true], [10, true], [11, true]];
    }

    #[DataProvider('boundaries')]
    public function test_public_top_ten_boundaries_and_ties(int $count, bool $authenticated): void
    {
        if ($authenticated) {
            $user = new User;
            $user->setRawAttributes(['id' => 7, 'name' => '閲覧者']);
            $this->actingAs($user, 'web');
        }
        $this->book(100, []);
        for ($id = $count; $id >= 1; $id--) {
            $this->book($id, [4]);
        }
        $ids = $count ? range(1, min(10, $count)) : [];
        $response = $this->ranking($ids)->assertDontSee('書籍100');
        if (! $count) {
            $response->assertSee('まだレビューが投稿された書籍がありません。');
        }
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $links = $xpath->query('//main//a');
        $this->assertSame(count($ids), $links->length);
        foreach ($ids as $index => $id) {
            $this->assertSame(route('books.show', $id), $links->item($index)->getAttribute('href'));
            $response->assertSee('著者'.$id)->assertSee('(1件のレビュー)')->assertSee('4.00');
            $rank = $xpath->query('.//div[contains(@class,"w-12")]', $links->item($index))->item(0);
            $this->assertSame((string) ($index + 1), trim($rank->textContent));
        }
        $this->assertSame(min(3, $count), $xpath->query('//main//div[contains(@class,"border-yellow-300")]')->length);
        $this->assertSame(2, $xpath->query('//nav//a[@href="'.route('ranking.index').'"]')->length);
    }

    public function test_all_posts_count_and_updates_and_deletions_recalculate(): void
    {
        $this->book(1, [1, 5, 5]); // Same user: all three posts, not latest or distinct.
        $this->book(2, [4]);
        $this->book(3, []);
        $response = $this->ranking([2, 1]);
        $book = $response->viewData('rankedBooks')->last();
        $this->assertEqualsWithDelta(11 / 3, $book->reviews_avg_rating, 0.000001);
        $this->assertSame(3, $book->reviews_count);
        $response->assertSee('3.67')->assertSee('(3件のレビュー)');
        $this->connection->table('reviews')->where('book_id', 1)->where('rating', 1)->update(['rating' => 5]);
        $this->ranking([1, 2]);
        $this->connection->table('reviews')->where('book_id', 1)->delete();
        $this->ranking([2]);
        $this->connection->table('reviews')->where('book_id', 2)->delete();
        $this->ranking([]);
    }

    public function test_sort_uses_unrounded_average_even_when_display_matches(): void
    {
        $this->book(1, array_merge(array_fill(0, 299, 4), [5]));
        $this->book(2, array_merge(array_fill(0, 249, 4), [5]));
        $response = $this->ranking([2, 1]);
        $books = $response->viewData('rankedBooks');
        $this->assertGreaterThan($books[1]->reviews_avg_rating, $books[0]->reviews_avg_rating);
        $this->assertSame('4.00', number_format($books[0]->reviews_avg_rating, 2));
        $this->assertSame('4.00', number_format($books[1]->reviews_avg_rating, 2));
    }

    public function test_policy_denial_prevents_query_and_route_is_public(): void
    {
        $route = Route::getRoutes()->getByName('ranking.index');
        $this->assertSame('ranking', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(['web'], $route->gatherMiddleware());
        $this->assertSame(RankingController::class.'@index', $route->getActionName());
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('viewAny')->once()->with(null)->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->connection->flushQueryLog();
        $this->get('/ranking')->assertForbidden();
        $this->assertSame([], $this->connection->getQueryLog());
    }
}
