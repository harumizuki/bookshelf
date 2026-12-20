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

class GenreStoreTest extends TestCase
{
    private ConnectionResolverInterface $originalResolver;

    private Genre $genre;

    private int $duplicates = 0;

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
        $presence->shouldReceive('getCount')->andReturnUsing(fn () => $this->duplicates);
        $this->app['validator']->setPresenceVerifier($presence);

        $this->genre = Mockery::mock(Genre::class)->makePartial();
        $this->app->bind(Genre::class, fn () => $this->genre);
        // Only test routes: the future production POST must also have auth:web.
        Route::middleware('web')->post('/_test/genres', [GenreController::class, 'store']);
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
    public function test_logged_in_users_can_store_only_validated_data(int $id): void
    {
        $this->login($id);
        $this->genre->shouldReceive('save')->once()->andReturnUsing(function () {
            $this->assertSame(['name' => '小説'], $this->genre->getAttributes());
            $this->assertFalse($this->genre->exists);

            return true;
        });
        $this->post('/_test/genres', ['name' => '小説', 'id' => 999, 'user_id' => 888, 'created_at' => '2000-01-01'])
            ->assertRedirect(route('genres.index'))->assertSessionHas('success', 'ジャンルを登録しました。');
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
        $this->postJson('/_test/genres', $input)->assertUnprocessable()->assertJsonPath('errors.name.0', $message);
        $this->assertSame([], $this->genre->getAttributes());
        $this->assertFalse(session()->has('success'));
    }

    public function test_duplicate_name_preserves_input_without_saving(): void
    {
        $this->login();
        $this->duplicates = 1;
        $this->genre->shouldNotReceive('save');
        $this->from('/_test/form')->post('/_test/genres', ['name' => '小説'])
            ->assertRedirect('/_test/form')->assertSessionHasErrors(['name' => 'このジャンル名は既に登録されています。'])
            ->assertSessionHas('_old_input.name', '小説')->assertSessionMissing('success');
    }

    public function test_guest_is_denied_by_policy_before_fill_or_save(): void
    {
        $this->genre->shouldNotReceive('fill');
        $this->genre->shouldNotReceive('save');
        $this->post('/_test/genres', ['name' => '小説'])->assertForbidden()->assertSessionMissing('success');
    }

    public function test_create_authorization_precedes_fill_and_save(): void
    {
        $this->login();
        $called = false;
        Gate::before(function ($user, $ability, $arguments) use (&$called) {
            $called = true;
            $this->assertSame('create', $ability);
            $this->assertSame([Genre::class], $arguments);

            return false;
        });
        $this->genre->shouldNotReceive('fill');
        $this->genre->shouldNotReceive('save');
        $this->post('/_test/genres', ['name' => '小説'])->assertForbidden()->assertSessionMissing('success');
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
            $this->post('/_test/genres', ['name' => '小説']);
            $this->fail('Saving must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($throws ? 'Storage failure' : 'Failed to create genre.', $exception->getMessage());
            $this->assertFalse(session()->has('success'));
        }
    }
}
