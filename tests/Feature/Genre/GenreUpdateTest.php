<?php

namespace Tests\Feature\Genre;

use App\Http\Controllers\GenreController;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\PresenceVerifierInterface;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreUpdateTest extends TestCase
{
    private ConnectionResolverInterface $originalResolver;

    private Genre $genre;

    private int $duplicates = 0;

    private array $presenceChecks = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        // Block connections after bootstrap, including Eloquent model access.
        $this->originalResolver = Model::getConnectionResolver();
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturnUsing(function ($table, $column, $value, $excluded, $idColumn, $extra) {
            $this->presenceChecks[] = [$table, $column, $value, $excluded, $idColumn, $extra];

            return $this->duplicates;
        });
        $this->app['validator']->setPresenceVerifier($presence);

        $this->genre = Mockery::mock(Genre::class)->makePartial();
        $this->genre->setRawAttributes(['id' => 7, 'name' => '小説'], true);
        $this->genre->exists = true;
        // Substitute only DB lookup; exercise HTTP binding, Request and Controller resolution.
        Route::bind('genre', function ($id) {
            abort_unless($id === '7', 404);

            return $this->genre;
        });
        Route::middleware('web')->put('/_test/genres/{genre}', [GenreController::class, 'update']);
        Route::middleware('web')->get('/_test/genres', fn () => 'test only')->name('genres.index');
        Route::getRoutes()->refreshNameLookups();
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

    public static function users(): array
    {
        return [[1], [2]];
    }

    #[DataProvider('users')]
    public function test_logged_in_users_update_route_model_with_only_validated_data(int $id): void
    {
        $this->login($id);
        $this->genre->shouldReceive('save')->once()->andReturnUsing(function () {
            $this->assertSame(['id' => 7, 'name' => '技術'], $this->genre->getAttributes());
            $this->assertTrue($this->genre->exists);

            return true;
        });
        $this->put('/_test/genres/7', ['name' => '技術', 'id' => 999, 'genre_id' => 888, 'user_id' => 888, 'created_at' => '2000-01-01'])
            ->assertRedirect(route('genres.index'))->assertSessionHas('success', 'ジャンルを更新しました。');
    }

    public function test_unchanged_name_is_allowed_and_unique_check_excludes_route_id_not_body_id(): void
    {
        $this->login();
        $this->genre->shouldReceive('save')->once()->andReturn(true);
        $this->put('/_test/genres/7', ['name' => '小説', 'id' => 999])
            ->assertRedirect(route('genres.index'))->assertSessionHas('success', 'ジャンルを更新しました。');
        $this->assertSame([['genres', 'name', '小説', '7', 'id', []]], $this->presenceChecks);
        $this->assertSame(['id' => 7, 'name' => '小説'], $this->genre->getAttributes());
        $this->assertFalse($this->genre->isDirty());
    }

    public function test_missing_route_model_cannot_fall_back_to_body_id(): void
    {
        $this->login();
        $this->genre->shouldNotReceive('save');
        $this->put('/_test/genres/999', ['name' => '変更', 'id' => 7])->assertNotFound();
        $this->assertSame([], $this->presenceChecks);
        $this->assertSame(['id' => 7, 'name' => '小説'], $this->genre->getAttributes());
    }

    public static function invalidNames(): array
    {
        return [
            [[], 'ジャンル名を入力してください。'],
            [['name' => ''], 'ジャンル名を入力してください。'],
            [['name' => null], 'ジャンル名を入力してください。'],
            [['name' => ['小説']], 'ジャンル名は文字列で入力してください。'],
            [['name' => 123], 'ジャンル名は文字列で入力してください。'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_input_never_reaches_save(array $input, string $message): void
    {
        $this->login();
        $this->genre->shouldNotReceive('save');
        $this->putJson('/_test/genres/7', $input)->assertUnprocessable()->assertJsonPath('errors.name.0', $message);
        $this->assertSame(['id' => 7, 'name' => '小説'], $this->genre->getAttributes());
        $this->assertFalse(session()->has('success'));
    }

    public function test_duplicate_name_preserves_input_without_saving(): void
    {
        $this->login();
        $this->duplicates = 1;
        $this->genre->shouldNotReceive('save');
        $this->from('/_test/form')->put('/_test/genres/7', ['name' => '小説'])
            ->assertRedirect('/_test/form')->assertSessionHasErrors(['name' => 'このジャンル名は既に登録されています。'])
            ->assertSessionHas('_old_input.name', '小説')->assertSessionMissing('success');
        $this->assertSame([['genres', 'name', '小説', '7', 'id', []]], $this->presenceChecks);
        $this->assertFalse($this->genre->isDirty());
    }

    public function test_guest_is_denied_by_policy_before_fill_or_save(): void
    {
        $this->genre->shouldNotReceive('fill');
        $this->genre->shouldNotReceive('save');
        $this->put('/_test/genres/7', ['name' => '小説'])->assertForbidden()->assertSessionMissing('success');
    }

    public function test_update_authorization_uses_route_model_before_fill_and_save(): void
    {
        $this->login();
        $called = false;
        Gate::before(function ($user, $ability, $arguments) use (&$called) {
            $called = true;
            $this->assertSame('update', $ability);
            $this->assertSame([$this->genre], $arguments);

            return false;
        });
        $this->genre->shouldNotReceive('fill');
        $this->genre->shouldNotReceive('save');
        $this->put('/_test/genres/7', ['name' => '小説'])->assertForbidden()->assertSessionMissing('success');
        $this->assertTrue($called);
    }

    public static function failures(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('failures')]
    public function test_save_failure_never_returns_success(bool $throws): void
    {
        $this->login();
        $expectation = $this->genre->shouldReceive('save')->once();
        if ($throws) {
            $expectation->andThrow(new \RuntimeException('Storage failure'));
        } else {
            $expectation->andReturn(false);
        }
        $this->withoutExceptionHandling();
        try {
            $this->put('/_test/genres/7', ['name' => '小説']);
            $this->fail('Saving must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($throws ? 'Storage failure' : 'Failed to update genre.', $exception->getMessage());
            $this->assertFalse(session()->has('success'));
        }
    }
}
