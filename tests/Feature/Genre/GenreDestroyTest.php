<?php

namespace Tests\Feature\Genre;

use App\Http\Controllers\GenreController;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreDestroyTest extends TestCase
{
    private ConnectionResolverInterface $originalResolver;

    private Genre $genre;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'array', 'cache.default' => 'array']);
        // Block real connections after bootstrap, including Eloquent's static resolver.
        $this->originalResolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);

        $this->genre = Mockery::mock(Genre::class)->makePartial();
        $this->genre->setRawAttributes(['id' => 7, 'name' => '小説'], true);
        $this->genre->exists = true;

        // Test-only routes: no real route binding, auth middleware or Blade rendering.
        Route::middleware('web')->delete('/_test/genre', function () {
            return app(GenreController::class)->destroy($this->genre);
        });
        Route::middleware('web')->get('/_test/genres', fn () => 'test only')->name('genres.index');
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->originalResolver);
        parent::tearDown();
    }

    private function login(int $id): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id]);
        $this->actingAs($user, 'web');
    }

    private function expectBookCheck(bool $hasBooks): void
    {
        $relation = Mockery::mock(BelongsToMany::class);
        $relation->shouldReceive('exists')->once()->globally()->ordered()->andReturn($hasBooks);
        $this->genre->shouldReceive('books')->once()->andReturn($relation);
    }

    public static function users(): array
    {
        return [[1], [2]];
    }

    #[DataProvider('users')]
    public function test_any_logged_in_user_can_delete_an_unlinked_genre(int $id): void
    {
        $this->login($id);
        $this->expectBookCheck(false);
        // The relationship check must finish before deletion is attempted.
        $this->genre->shouldReceive('delete')->once()->globally()->ordered()->andReturn(true);

        $this->delete('/_test/genre')
            ->assertRedirect(route('genres.index'))
            ->assertSessionHas('success', 'ジャンルを削除しました。');
    }

    #[DataProvider('users')]
    public function test_linked_genre_is_forbidden_without_a_delete_or_attribute_change(int $id): void
    {
        $this->login($id);
        $before = $this->genre->getAttributes();
        $this->expectBookCheck(true);
        $this->genre->shouldNotReceive('delete');
        $this->genre->shouldNotReceive('save');

        $this->delete('/_test/genre')->assertForbidden()->assertSessionMissing('success');

        $this->assertSame($before, $this->genre->getAttributes());
        $this->assertTrue($this->genre->exists);
        $this->assertFalse($this->genre->isDirty());
    }

    public function test_guest_is_rejected_by_policy_before_queries_or_deletion(): void
    {
        $this->genre->shouldNotReceive('books');
        $this->genre->shouldNotReceive('delete');

        // This checks Controller/Policy denial, not the future auth middleware redirect.
        $this->delete('/_test/genre')->assertForbidden()->assertSessionMissing('success');
    }

    public function test_controller_authorizes_delete_for_the_exact_genre_before_deletion(): void
    {
        $this->login(1);
        $called = false;
        Gate::before(function ($user, $ability, $arguments) use (&$called) {
            $called = true;
            $this->assertSame('delete', $ability);
            $this->assertSame([$this->genre], $arguments);

            return false;
        });
        $this->genre->shouldNotReceive('books');
        $this->genre->shouldNotReceive('delete');

        $this->delete('/_test/genre')->assertForbidden()->assertSessionMissing('success');
        $this->assertTrue($called);
    }

    public function test_false_delete_result_throws_without_a_success_message(): void
    {
        $this->login(1);
        $this->expectBookCheck(false);
        $this->genre->shouldReceive('delete')->once()->globally()->ordered()->andReturn(false);
        $this->withoutExceptionHandling();

        try {
            $this->delete('/_test/genre');
            $this->fail('A false deletion result must raise an exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Failed to delete genre.', $exception->getMessage());
            $this->assertFalse(session()->has('success'));
        }
    }

    private function deleteFailure(int $code, string $constraint): QueryException
    {
        $previous = new PDOException;
        $previous->errorInfo = ['23000', $code, "Cannot delete or update a parent row: a foreign key constraint fails (`testing`.`book_genre`, CONSTRAINT `$constraint` FOREIGN KEY (`genre_id`) REFERENCES `genres` (`id`))"];

        return new QueryException('mysql', 'delete from `genres` where `id` = ?', [7], $previous);
    }

    public function test_book_linked_after_policy_check_prevents_genre_deletion(): void
    {
        $this->login(1);
        $this->expectBookCheck(false);
        $this->genre->shouldReceive('delete')->once()->globally()->ordered()
            ->andThrow($this->deleteFailure(1451, 'book_genre_genre_id_foreign'));

        $this->delete('/_test/genre')->assertForbidden()->assertSessionMissing('success');
        $this->assertTrue($this->genre->exists);
    }

    public static function unrelatedErrors(): array
    {
        return [[1451, 'another_genre_id_foreign'], [1452, 'book_genre_genre_id_foreign']];
    }

    #[DataProvider('unrelatedErrors')]
    public function test_other_database_errors_still_propagate(int $code, string $constraint): void
    {
        $this->login(1);
        $this->expectBookCheck(false);
        $error = $this->deleteFailure($code, $constraint);
        $this->genre->shouldReceive('delete')->once()->andThrow($error);
        $this->withoutExceptionHandling();

        try {
            $this->delete('/_test/genre');
            $this->fail('Expected the original database exception.');
        } catch (QueryException $caught) {
            $this->assertSame($error, $caught);
            $this->assertFalse(session()->has('success'));
        }
    }

    public function test_delete_exception_is_not_reported_as_success(): void
    {
        $this->login(1);
        $this->expectBookCheck(false);
        $this->genre->shouldReceive('delete')->once()->globally()->ordered()
            ->andThrow(new \RuntimeException('Simulated deletion failure'));
        $this->withoutExceptionHandling();

        try {
            $this->delete('/_test/genre');
            $this->fail('Deletion failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated deletion failure', $exception->getMessage());
            $this->assertFalse(session()->has('success'));
        }
    }
}
