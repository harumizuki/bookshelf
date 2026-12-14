<?php

namespace Tests\Feature\Books;

use App\Models\Book;
use App\Models\User;
use App\Policies\BookPolicy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\MySqlConnection;
use Illuminate\Validation\PresenceVerifierInterface;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookStoreTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    private Book $book;

    private MySqlConnection $connection;

    private array $presenceQueries = [];

    private bool $duplicateIsbn = false;

    private bool $allowGenreRead = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->withoutVite();
        $this->resolver = Model::getConnectionResolver();
        // No live connection: only the explicitly mocked SELECT and PDO transaction
        // methods below are allowed. INSERT and pivot writes are mocked separately.
        $this->connection = Mockery::mock(MySqlConnection::class.'[select]', [function () {
            throw new \LogicException('Real database access is forbidden.');
        }, 'testing'])->makePartial();
        $this->connection->shouldReceive('select')->andReturnUsing(function ($sql, $bindings, $useReadPdo) {
            if (str_starts_with($sql, 'select `id` from `genres`')) {
                $this->assertSame(1, $this->connection->transactionLevel());
                $this->assertFalse($useReadPdo);
                $this->assertStringEndsWith('order by `id` asc lock in share mode', $sql);
                $this->assertContains($bindings, [[3], [9], [3, 9]]);

                return array_map(fn ($id) => (object) ['id' => $id], $bindings);
            }

            $this->assertTrue($this->allowGenreRead, 'Unexpected SELECT');
            $this->assertSame('select * from `genres` order by `id` asc', $sql);

            return [(object) ['id' => 3, 'name' => '小説'], (object) ['id' => 9, 'name' => '技術書']];
        });
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('connection')->with(null)->andReturn($this->connection);
        $this->app->instance('db', $database);
        Model::setConnectionResolver($database);
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturnUsing(function ($table, $column, $value, ...$rest) {
            $this->presenceQueries[] = [$table, $column, $value];
            if ($table === 'books') {
                $this->assertSame('isbn', $column);

                return (int) $this->duplicateIsbn;
            }
            $this->assertSame('genres', $table);
            $this->assertSame('id', $column);

            return in_array((string) $value, ['3', '9'], true) ? 1 : 0;
        });
        $this->app['validator']->setPresenceVerifier($presence);
        $this->book = Mockery::mock(Book::class)->makePartial();
        $this->app->bind(Book::class, fn () => $this->book);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function login(int $id = 7): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id, 'name' => '登録者', 'email' => 'reader@example.com']);
        $this->actingAs($user, 'web');
    }

    private function input(): array
    {
        return ['title' => '書籍', 'author' => '著者', 'isbn' => '0000000000001', 'published_date' => '2026-11-01', 'genres' => ['3', '9']];
    }

    private function expectTransaction(bool $commit): void
    {
        // Execute Laravel's real transaction wrapper against a PDO mock, not a database.
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
        if ($commit) {
            $pdo->shouldReceive('commit')->once()->andReturn(true);
            $pdo->shouldNotReceive('rollBack');
        } else {
            $pdo->shouldReceive('inTransaction')->once()->andReturn(true);
            $pdo->shouldReceive('rollBack')->once()->andReturn(true);
            $pdo->shouldNotReceive('commit');
        }
        $this->connection->setPdo($pdo);
    }

    public static function acceptedInput(): array
    {
        return [
            'optional omitted' => [[]],
            'optional null' => [['description' => null, 'image_url' => null]],
            'optional empty' => [['description' => '', 'image_url' => '']],
            'maximum lengths' => [['title' => str_repeat('本', 255), 'author' => str_repeat('著', 255), 'description' => str_repeat('説', 10000), 'image_url' => 'https://example.com/'.str_repeat('a', 2048 - strlen('https://example.com/'))]],
            'one integer genre' => [['genres' => [3]]],
            'reverse genre order' => [['genres' => ['9', '3']]],
            'future date' => [['published_date' => '2099-12-31']],
            'minimum date' => [['published_date' => '1000-01-01']],
            'maximum date' => [['published_date' => '9999-12-31']],
            'leap day and http' => [['published_date' => '2024-02-29', 'image_url' => 'http://example.com/cover?size=1']],
            'no prefix or checksum restriction' => [['isbn' => '1234567890123']],
        ];
    }

    #[DataProvider('acceptedInput')]
    public function test_valid_input_saves_only_allowed_fields_and_genres_in_one_transaction(array $overrides): void
    {
        $this->login();
        $input = array_replace($this->input(), $overrides);
        $this->expectTransaction(true);
        $saved = false;
        $this->book->shouldReceive('save')->once()->andReturnUsing(function () use ($input, &$saved) {
            $this->assertSame(1, $this->connection->transactionLevel());
            $expected = array_intersect_key($input, array_flip(['title', 'author', 'isbn', 'description', 'image_url']));
            foreach ($expected as &$value) {
                if ($value === '') {
                    $value = null;
                }
            }
            unset($value);
            $actual = $this->book->getAttributes();
            $this->assertSame($input['published_date'], $this->book->published_date->format('Y-m-d'));
            unset($actual['published_date']);
            $expected['user_id'] = 7;
            $this->assertEquals($expected, $actual);
            $this->book->id = 42;
            $this->book->exists = true;
            $saved = true;

            return true;
        });
        $relation = Mockery::mock(BelongsToMany::class);
        $relation->shouldReceive('attach')->once()->with($input['genres'])->andReturnUsing(function () use (&$saved) {
            $this->assertTrue($saved);
            $this->assertSame(1, $this->connection->transactionLevel());
        });
        $this->book->shouldReceive('genres')->once()->andReturn($relation);
        $input += ['id' => 999, 'user_id' => 888, 'created_at' => '2000-01-01', 'unknown' => 'discard'];
        $this->post('/books', $input)->assertSessionHasNoErrors()->assertStatus(302)->assertRedirect('/books/42')
            ->assertSessionHas('success', '書籍を登録しました。');
        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public static function invalidInput(): array
    {
        $cases = [];
        foreach (['title', 'author', 'isbn', 'published_date', 'genres'] as $field) {
            foreach ([null, '', []] as $index => $value) {
                $cases[$field.' required '.$index] = [[$field => $value], $field];
            }
        }
        foreach (['title', 'author', 'isbn', 'published_date', 'description', 'image_url'] as $field) {
            foreach ([[['nested']], true, 123] as $index => $value) {
                $cases[$field.' type '.$index] = [[$field => $value], $field];
            }
        }
        foreach (['title' => 256, 'author' => 256, 'description' => 10001] as $field => $length) {
            $cases[$field.' max'] = [[$field => str_repeat('本', $length)], $field];
        }
        foreach (['123456789012', '12345678901234', '１２３４５６７８９０１２３', '978-123456789', '123456789012x', '123456 8901234'] as $index => $isbn) {
            $cases['isbn '.$index] = [['isbn' => $isbn], 'isbn'];
        }
        foreach (['2026-02-29', '2026-04-31', '2026/11/01', '2026-1-1', '2026-11-01 12:00:00', '0999-12-31', '10000-01-01'] as $date) {
            $cases['date '.$date] = [['published_date' => $date], 'published_date'];
        }
        foreach (['not a url', 'ftp://example.com/a', 'javascript:alert(1)', 'https://example.com/'.str_repeat('a', 2049 - strlen('https://example.com/'))] as $index => $url) {
            $cases['url '.$index] = [['image_url' => $url], 'image_url'];
        }
        $cases['genres string'] = [['genres' => '3'], 'genres'];
        foreach ([null, true, false, 0, -1, 1.5, 3.0, 'x', ['3'], 999] as $index => $id) {
            $cases['genre id '.$index] = [['genres' => [$id]], 'genres.0'];
        }
        $cases['duplicate genres'] = [['genres' => ['3', 3]], 'genres.0'];

        return $cases;
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_returns_japanese_errors_without_saving(array $overrides, string $field): void
    {
        $this->login();
        $this->book->shouldNotReceive('save');
        $this->book->shouldNotReceive('genres');
        $response = $this->postJson('/books', array_replace($this->input(), $overrides), [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertMatchesRegularExpression('/[ぁ-んァ-ヶ一-龠]/u', $response->json('errors')[$field][0]);
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertFalse(session()->has('success'));
    }

    public function test_missing_fields_and_invalid_isbn_skip_unique_lookup(): void
    {
        $this->login();
        $this->book->shouldNotReceive('save');
        $this->postJson('/books', [])->assertUnprocessable()->assertJsonValidationErrors(['title', 'author', 'isbn', 'published_date', 'genres']);
        $this->assertSame([], $this->presenceQueries);
        $this->postJson('/books', array_replace($this->input(), ['isbn' => ['nested']]))->assertUnprocessable();
        $this->assertFalse(collect($this->presenceQueries)->contains(fn ($query) => $query[0] === 'books'));
    }

    public function test_duplicate_isbn_preserves_input_and_renders_japanese_error(): void
    {
        $this->login();
        $this->duplicateIsbn = true;
        $this->book->shouldNotReceive('save');
        $this->book->shouldNotReceive('genres');
        $this->from('/books/create')->post('/books', $this->input())
            ->assertRedirect('/books/create')->assertSessionHasErrors(['isbn' => 'このISBNは既に登録されています。'])
            ->assertSessionHas('_old_input.title', '書籍')->assertSessionHas('_old_input.genres', ['3', '9'])
            ->assertSessionMissing('success');
        $this->allowGenreRead = true;
        $response = $this->get('/books/create')->assertOk()->assertSee('このISBNは既に登録されています。')
            ->assertSee('value="書籍"', false)->assertSee('value="0000000000001"', false);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $this->assertSame(2, (new \DOMXPath($dom))->query('//input[@name="genres[]"][@checked]')->length);
    }

    public function test_nested_values_return_to_form_without_rendering_error(): void
    {
        $this->login();
        $this->book->shouldNotReceive('save');
        $input = array_fill_keys(['title', 'author', 'isbn', 'published_date', 'description', 'image_url'], ['nested']);
        $input['genres'] = [[3]];
        $this->post('/books', $input)->assertRedirect('/books/create')->assertSessionHasErrors('genres.0');
        $this->allowGenreRead = true;
        $this->get('/books/create')->assertOk()->assertSee('タイトルは文字列で入力してください。')
            ->assertSee('ジャンルIDは整数で指定してください。');
    }

    public function test_guest_and_policy_rejection_do_not_save(): void
    {
        $this->book->shouldNotReceive('save');
        $this->book->shouldNotReceive('fill');
        $this->book->shouldNotReceive('genres');
        $this->post('/books', $this->input())->assertRedirect('/login');
        $this->postJson('/books', $this->input())->assertUnauthorized();
        $this->assertSame([], $this->presenceQueries);
        $this->login();
        $policy = Mockery::mock(BookPolicy::class);
        $policy->shouldReceive('create')->once()->with(Mockery::type(User::class))->andReturn(false);
        $this->app->instance(BookPolicy::class, $policy);
        $this->post('/books', $this->input())->assertForbidden()->assertSessionMissing('success');
        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public static function failures(): array
    {
        return [['false'], ['save'], ['attach']];
    }

    #[DataProvider('failures')]
    public function test_save_and_attach_failures_roll_back_and_preserve_exception(string $failure): void
    {
        $this->login();
        $this->expectTransaction(false);
        $exception = new \RuntimeException('Simulated storage failure');
        $save = $this->book->shouldReceive('save')->once();
        if ($failure === 'save') {
            $save->andThrow($exception);
        } elseif ($failure === 'false') {
            $save->andReturn(false);
        } else {
            $save->andReturn(true);
        }
        if ($failure === 'attach') {
            $relation = Mockery::mock(BelongsToMany::class);
            $relation->shouldReceive('attach')->once()->with(['3', '9'])->andThrow($exception);
            $this->book->shouldReceive('genres')->once()->andReturn($relation);
        } else {
            $this->book->shouldNotReceive('genres');
        }
        $this->withoutExceptionHandling();
        try {
            $this->post('/books', $this->input());
            $this->fail('Storage failure must not return success.');
        } catch (\RuntimeException $caught) {
            if ($failure === 'false') {
                $this->assertSame('Failed to create book.', $caught->getMessage());
            } else {
                $this->assertSame($exception, $caught);
            }
            $this->assertFalse(session()->has('success'));
            $this->assertSame(0, $this->connection->transactionLevel());
        }
    }
}
