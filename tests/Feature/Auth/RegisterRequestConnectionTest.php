<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\RegisterRequest;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\PresenceVerifierInterface;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Fortify;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegisterRequestConnectionTest extends TestCase
{
    private bool $endpointReached = false;

    private array $validatedInput = [];

    private int $existingEmailCount = 0;

    private array $presenceChecks = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        $creator = Mockery::mock(CreatesNewUsers::class);
        $creator->shouldNotReceive('create');
        $this->app->instance(CreatesNewUsers::class, $creator);

        // Exercise Laravel's unique rule without connecting to a database.
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturnUsing(function ($table, $column, $value, $excludeId, $idColumn, $extra) {
            $this->presenceChecks[] = [$table, $column, $value];

            return $this->existingEmailCount;
        });
        $this->app['validator']->setPresenceVerifier($presence);

        // Only the test owns this endpoint. No registration, login or redirect is delegated.
        Route::post('/_test/register-request', function (RegisterRequest $request) {
            $this->endpointReached = true;
            $this->validatedInput = $request->validated();

            return response()->json(['request_class' => get_class($request)]);
        })->middleware('web');
    }

    public function test_http_resolves_partial_request_and_excludes_unvalidated_credentials(): void
    {
        $this->postJson('/_test/register-request', [
            'name' => '登録準備',
            'email' => 'reader@example.com',
            'password' => 'x',
            'password_confirmation' => 'different',
            'extra' => 'ignored',
        ])->assertOk()->assertExactJson(['request_class' => RegisterRequest::class]);

        $this->assertTrue($this->endpointReached);
        $this->assertSame(['name' => '登録準備', 'email' => 'reader@example.com'], $this->validatedInput);
        $this->assertSame([['users', 'email', 'reader@example.com']], $this->presenceChecks);
        $this->assertGuest('web');
    }

    public function test_partial_request_does_not_define_pending_password_or_length_rules(): void
    {
        $this->assertSame([
            'name' => ['bail', 'required', 'string'],
            'email' => ['bail', 'required', 'string', 'email', 'unique:users,email'],
        ], (new RegisterRequest)->rules());

        // Passing partial validation is not permission to create a user.
        $this->postJson('/_test/register-request', ['name' => str_repeat('名', 256), 'email' => 'reader@example.com'])
            ->assertOk();
        $this->assertGuest('web');
    }

    public static function invalidInputs(): array
    {
        return [
            'missing name' => [['email' => 'reader@example.com'], 'name', 'お名前を入力してください。'],
            'empty name' => [['name' => '', 'email' => 'reader@example.com'], 'name', 'お名前を入力してください。'],
            'array name' => [['name' => ['名'], 'email' => 'reader@example.com'], 'name', 'お名前は文字列で入力してください。'],
            'missing email' => [['name' => '名'], 'email', 'メールアドレスを入力してください。'],
            'null email' => [['name' => '名', 'email' => null], 'email', 'メールアドレスを入力してください。'],
            'array email' => [['name' => '名', 'email' => ['a']], 'email', 'メールアドレスは文字列で入力してください。'],
            'invalid email' => [['name' => '名', 'email' => 'not-an-email'], 'email', '有効なメールアドレスを入力してください。'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected_before_endpoint(array $input, string $field, string $message): void
    {
        $this->postJson('/_test/register-request', $input)
            ->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', $message);
        $this->assertFalse($this->endpointReached);
        if ($field === 'email') {
            $this->assertSame([], $this->presenceChecks);
        }
    }

    public function test_duplicate_email_is_rejected_using_fake_presence_verifier(): void
    {
        $this->existingEmailCount = 1;
        $this->postJson('/_test/register-request', ['name' => '名', 'email' => 'reader@example.com'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'このメールアドレスは既に登録されています。');
        $this->assertFalse($this->endpointReached);
        $this->assertSame([['users', 'email', 'reader@example.com']], $this->presenceChecks);
    }

    public function test_html_errors_preserve_name_but_neither_password_field(): void
    {
        $this->from('/register')->post('/_test/register-request', [
            'name' => '入力保持', 'email' => 'invalid',
            'password' => 'test-secret', 'password_confirmation' => 'test-secret',
        ])->assertRedirect('/register')
            ->assertSessionHasErrors(['email' => '有効なメールアドレスを入力してください。'])
            ->assertSessionHas('_old_input.name', '入力保持')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->assertFalse($this->endpointReached);
    }

    public function test_production_registration_remains_unavailable(): void
    {
        $this->post('/register')->assertStatus(405);
        $this->assertFalse(Fortify::$registersRoutes);
        $this->assertGuest('web');
    }
}
