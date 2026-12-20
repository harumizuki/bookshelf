<?php

namespace Tests\Feature\Genre;

use App\Http\Requests\Genre\StoreGenreRequest;
use App\Http\Requests\Genre\UpdateGenreRequest;
use App\Models\Genre;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\PresenceVerifierInterface;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreRequestTest extends TestCase
{
    private array $queries = [];

    private array $validated = [];

    private int $duplicates = 0;

    private bool $reached = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $db = Mockery::mock(DatabaseManager::class);
        $db->shouldNotReceive('connection');
        $this->app->instance('db', $db);
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturnUsing(function ($table, $column, $value, $excluded, $idColumn, $extra) {
            $this->queries[] = [$table, $column, $value, $excluded, $idColumn, $extra];

            return $this->duplicates;
        });
        $this->app['validator']->setPresenceVerifier($presence);

        // Test-only binding substitutes a Genre without querying a real database.
        Route::bind('genre', function ($id) {
            $genre = new Genre;
            $genre->setRawAttributes(['id' => (int) $id, 'name' => '小説']);
            $genre->exists = true;

            return $genre;
        });
        Route::post('/_test/genres', function (StoreGenreRequest $request) {
            return $this->capture($request);
        })->middleware('web');
        Route::put('/_test/genres/{genre}', function (UpdateGenreRequest $request) {
            return $this->capture($request);
        })->middleware('web');
        Route::put('/_test/unbound-genre', function (UpdateGenreRequest $request) {
            return $this->capture($request);
        })->middleware('web');
    }

    private function capture(StoreGenreRequest $request)
    {
        $this->reached = true;
        $this->validated = $request->validated();

        return response()->json(['request_class' => get_class($request)]);
    }

    public static function operations(): array
    {
        return [['POST', '/_test/genres', StoreGenreRequest::class], ['PUT', '/_test/genres/7', UpdateGenreRequest::class]];
    }

    #[DataProvider('operations')]
    public function test_valid_name_is_resolved_and_unique_check_uses_the_correct_target(string $method, string $url, string $class): void
    {
        $this->json($method, $url, ['name' => '小説', 'id' => 999, 'genre_id' => 888, 'genre' => 777])
            ->assertOk()->assertExactJson(['request_class' => $class]);
        $this->assertSame(['name' => '小説'], $this->validated);
        $this->assertCount(1, $this->queries);
        [$table, $column, $value, $excluded, $idColumn, $extra] = $this->queries[0];
        $this->assertSame(['genres', 'name', '小説'], [$table, $column, $value]);
        $this->assertSame($method === 'PUT' ? '7' : null, $excluded);
        $this->assertSame('id', $idColumn);
        $this->assertSame([], $extra);
    }

    #[DataProvider('operations')]
    public function test_duplicate_name_is_rejected(string $method, string $url, string $class): void
    {
        // For PUT this is a different row, after excluding the route-bound genre.
        $this->duplicates = 1;
        $this->json($method, $url, ['name' => '重複'])
            ->assertUnprocessable()->assertJsonPath('errors.name.0', 'このジャンル名は既に登録されています。');
        $this->assertFalse($this->reached);
        $this->assertCount(1, $this->queries);
    }

    public static function invalidNames(): array
    {
        $cases = [];
        foreach (['POST' => '/_test/genres', 'PUT' => '/_test/genres/7'] as $method => $url) {
            foreach ([
                'missing' => [[], 'ジャンル名を入力してください。'],
                'null' => [['name' => null], 'ジャンル名を入力してください。'],
                'empty' => [['name' => ''], 'ジャンル名を入力してください。'],
                'array' => [['name' => ['小説']], 'ジャンル名は文字列で入力してください。'],
                'number' => [['name' => 123], 'ジャンル名は文字列で入力してください。'],
            ] as $label => [$input, $message]) {
                $cases[$method.' '.$label] = [$method, $url, $input, $message];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_name_stops_before_unique_lookup(string $method, string $url, array $input, string $message): void
    {
        $this->json($method, $url, $input)->assertUnprocessable()->assertJsonPath('errors.name.0', $message);
        $this->assertFalse($this->reached);
        $this->assertSame([], $this->queries);
    }

    #[DataProvider('operations')]
    public function test_single_character_name_is_accepted(string $method, string $url, string $class): void
    {
        $this->json($method, $url, ['name' => '本'])->assertOk();
        $this->assertSame(['name' => '本'], $this->validated);
    }

    #[DataProvider('operations')]
    public function test_html_errors_are_japanese_and_preserve_input(string $method, string $url, string $class): void
    {
        $this->duplicates = 1;
        $this->from('/_test/form')->call($method, $url, ['name' => '重複'])
            ->assertRedirect('/_test/form')
            ->assertSessionHasErrors(['name' => 'このジャンル名は既に登録されています。'])
            ->assertSessionHas('_old_input.name', '重複');
    }

    public static function nameLengthBoundaries(): array
    {
        $cases = [];
        foreach (['POST' => '/_test/genres', 'PUT' => '/_test/genres/7'] as $method => $url) {
            foreach (['ASCII' => 'a', 'Japanese' => '名'] as $label => $character) {
                foreach ([255, 256] as $length) {
                    $cases[$method.' '.$label.' '.$length] = [$method, $url, str_repeat($character, $length), $length === 255];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('nameLengthBoundaries')]
    public function test_name_length_boundary_and_unique_lookup_order(string $method, string $url, string $name, bool $valid): void
    {
        $response = $this->json($method, $url, ['name' => $name, 'id' => 999]);
        if ($valid) {
            $response->assertOk();
            $this->assertSame(['name' => $name], $this->validated);
            $this->assertSame([
                ['genres', 'name', $name, $method === 'PUT' ? '7' : null, 'id', []],
            ], $this->queries);
        } else {
            $response->assertUnprocessable()
                ->assertJsonPath('errors.name.0', 'ジャンル名は255文字以内で入力してください。');
            $this->assertSame([], $this->queries);
            $this->assertSame([], $this->validated);
        }
        $this->assertSame($valid, $this->reached);
    }

    public function test_missing_route_model_cannot_fall_back_to_body_id(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires a route-bound Genre');
        $this->putJson('/_test/unbound-genre', ['id' => 7, 'name' => '小説']);
    }
}
