<?php

namespace Tests\Feature\Genre;

use App\Http\Controllers\GenreController;
use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\MySqlConnection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreControllerTest extends TestCase
{
    private ConnectionResolverInterface $originalResolver;

    private $database;

    protected function setUp(): void
    {
        parent::setUp();

        // Block database access after application bootstrap, including static Model queries.
        $this->originalResolver = Model::getConnectionResolver();
        $this->database = Mockery::mock(DatabaseManager::class);
        $this->app->instance('db', $this->database);
        Model::setConnectionResolver($this->database);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->originalResolver);
        parent::tearDown();
    }

    private function login(int $id = 1): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id]);
        $this->actingAs($user, 'web');
    }

    public static function indexCases(): array
    {
        return ['empty' => [[]], 'counts' => [[
            (object) ['id' => 1, 'name' => '小説', 'books_count' => 0],
            (object) ['id' => 2, 'name' => '技術', 'books_count' => 3],
        ]]];
    }

    #[DataProvider('indexCases')]
    public function test_index_passes_all_genres_and_book_counts_to_view(array $rows): void
    {
        $this->login();
        // Compile the real Eloquent query but replace SELECT results. PDO must never open.
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden in this test.');
        }, 'testing'])->makePartial();
        $connection->shouldReceive('select')->once()->withArgs(function ($sql, $bindings, $readPdo) {
            $this->assertStringContainsString('count(*)', $sql);
            $this->assertStringContainsString('as `books_count`', $sql);
            $this->assertStringContainsString('`book_genre`', $sql);
            $this->assertStringContainsString('order by `id` asc', $sql);

            return $bindings === [];
        })->andReturn($rows);
        $this->database->shouldReceive('connection')->with(null)->andReturn($connection);

        $view = (new GenreController)->index();

        $this->assertSame('genres.index', $view->name());
        $this->assertSame(array_map(fn ($row) => (array) $row, $rows), $view->getData()['genres']->toArray());
    }

    public static function bookCounts(): array
    {
        return [[0], [10], [11]];
    }

    #[DataProvider('bookCounts')]
    public function test_show_requests_genres_and_ten_item_pagination(int $total): void
    {
        $this->database->shouldNotReceive('connection');
        $this->login();
        $books = new LengthAwarePaginator(array_fill(0, min($total, 10), new Book), $total, 10);
        $relation = Mockery::mock(BelongsToMany::class);
        $relation->shouldReceive('with')->once()->with('genres')->andReturnSelf();
        $relation->shouldReceive('orderBy')->once()->with('books.id')->andReturnSelf();
        $relation->shouldReceive('paginate')->once()->with(10)->andReturn($books);
        $genre = Mockery::mock(Genre::class)->makePartial();
        $genre->shouldReceive('books')->once()->andReturn($relation);

        $view = (new GenreController)->show($genre);

        $this->assertSame('genres.show', $view->name());
        $this->assertSame($genre, $view->getData()['genre']);
        $this->assertSame($books, $view->getData()['books']);
        $this->assertSame($total > 10, $books->hasMorePages());
    }

    public function test_create_returns_existing_view_without_querying(): void
    {
        $this->database->shouldNotReceive('connection');
        $this->login();

        $this->assertSame('genres.create', (new GenreController)->create()->name());
    }

    public function test_edit_passes_genre_without_an_ownership_or_books_check(): void
    {
        $this->database->shouldNotReceive('connection');
        $genre = Mockery::mock(Genre::class)->makePartial();
        $genre->shouldNotReceive('books');
        foreach ([1, 2] as $id) {
            $this->login($id);
            $view = (new GenreController)->edit($genre);
            $this->assertSame('genres.edit', $view->name());
            $this->assertSame($genre, $view->getData()['genre']);
        }
    }

    public static function actions(): array
    {
        return [['index', 'viewAny'], ['show', 'view'], ['create', 'create'], ['edit', 'update']];
    }

    #[DataProvider('actions')]
    public function test_guest_is_denied_before_queries(string $action, string $ability): void
    {
        $this->database->shouldNotReceive('connection');
        $genre = Mockery::mock(Genre::class)->makePartial();
        $genre->shouldNotReceive('books');

        $this->expectException(AuthorizationException::class);
        (new GenreController)->{$action}(...(in_array($action, ['show', 'edit'], true) ? [$genre] : []));
    }

    #[DataProvider('actions')]
    public function test_controller_uses_correct_gate_ability_and_argument(string $action, string $ability): void
    {
        $this->database->shouldNotReceive('connection');
        $this->login();
        $genre = new Genre;
        $argument = in_array($action, ['show', 'edit'], true) ? $genre : Genre::class;
        // Deny at the real Gate boundary to prove authorization precedes data retrieval.
        Gate::before(function ($user, $actualAbility, $arguments) use ($ability, $argument) {
            $this->assertSame($ability, $actualAbility);
            $this->assertSame([$argument], $arguments);

            return false;
        });

        $this->expectException(AuthorizationException::class);
        (new GenreController)->{$action}(...(in_array($action, ['show', 'edit'], true) ? [$genre] : []));
    }
}
