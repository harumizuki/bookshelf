<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginRequestConnectionTest extends TestCase
{
    private bool $pipelineReached = false;

    private array $validatedInput = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        $this->withoutVite();

        // Test-only route: exercise Fortify's actual Controller argument resolution.
        Route::post('/_test/fortify-login-request', [AuthenticatedSessionController::class, 'store'])
            ->middleware('web');

        // Stop before credentials are checked, sessions are authenticated or success redirects run.
        Fortify::authenticateThrough(fn () => [function ($request, $next) {
            $this->assertInstanceOf(LoginRequest::class, $request);
            $this->pipelineReached = true;
            $this->validatedInput = $request->validated();

            return response()->json(['request_class' => get_class($request)]);
        }]);
    }

    protected function tearDown(): void
    {
        Fortify::$authenticateThroughCallback = null;

        parent::tearDown();
    }

    public static function validInputs(): array
    {
        return [
            'no additional format or minimum length' => ['not-an-email', 'x'],
            'no additional maximum length' => [str_repeat('a', 300), str_repeat('x', 300)],
        ];
    }

    #[DataProvider('validInputs')]
    public function test_http_resolves_custom_request_without_adding_rules(string $email, string $password): void
    {
        $input = ['email' => $email, 'password' => $password];
        $this->postJson('/_test/fortify-login-request', $input + ['extra' => 'ignored'])
            ->assertOk()
            ->assertExactJson(['request_class' => LoginRequest::class]);

        $this->assertTrue($this->pipelineReached);
        $this->assertSame($input, $this->validatedInput);
        $this->assertSame([
            'email' => 'required|string',
            'password' => 'required|string',
        ], (new LoginRequest)->rules());
    }

    public static function invalidInputs(): array
    {
        return [
            'missing email' => [['password' => 'x'], 'email', 'メールアドレスを入力してください。'],
            'null email' => [['email' => null, 'password' => 'x'], 'email', 'メールアドレスを入力してください。'],
            'empty email' => [['email' => '', 'password' => 'x'], 'email', 'メールアドレスを入力してください。'],
            'array email' => [['email' => ['x'], 'password' => 'x'], 'email', 'メールアドレスは文字列で入力してください。'],
            'numeric email' => [['email' => 123, 'password' => 'x'], 'email', 'メールアドレスは文字列で入力してください。'],
            'missing password' => [['email' => 'x'], 'password', 'パスワードを入力してください。'],
            'null password' => [['email' => 'x', 'password' => null], 'password', 'パスワードを入力してください。'],
            'empty password' => [['email' => 'x', 'password' => ''], 'password', 'パスワードを入力してください。'],
            'array password' => [['email' => 'x', 'password' => ['x']], 'password', 'パスワードは文字列で入力してください。'],
            'numeric password' => [['email' => 'x', 'password' => 123], 'password', 'パスワードは文字列で入力してください。'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_http_input_returns_japanese_errors_before_pipeline(array $input, string $field, string $message): void
    {
        $this->postJson('/_test/fortify-login-request', $input)
            ->assertUnprocessable()
            ->assertJsonPath('errors.'.$field.'.0', $message);

        $this->assertFalse($this->pipelineReached);
    }

    public function test_html_validation_redirects_with_errors_and_does_not_flash_password(): void
    {
        $this->from('/login')->post('/_test/fortify-login-request', ['password' => 'private-test-value'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'メールアドレスを入力してください。'])
            ->assertSessionMissing('_old_input.password');

        $this->assertFalse($this->pipelineReached);
    }

    public static function pages(): array
    {
        return [['/login', 'auth.login'], ['/register', 'auth.register']];
    }

    #[DataProvider('pages')]
    public function test_guest_can_view_existing_authentication_pages(string $url, string $view): void
    {
        $this->get($url)->assertOk()->assertViewIs($view)->assertSee('name="password"', false);
    }

    #[DataProvider('pages')]
    public function test_authenticated_user_is_redirected_to_root(string $url, string $view): void
    {
        $user = new User;
        $user->setRawAttributes(['id' => 1, 'name' => 'In-memory user']);
        $this->actingAs($user, 'web')->get($url)->assertRedirect('/');
    }

    public function test_explicit_authentication_routes_require_valid_input(): void
    {
        $this->assertFalse(Fortify::$registersRoutes);
        $this->post('/login')->assertSessionHasErrors(['email', 'password']);
        $this->post('/register')->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertTrue(Route::has('logout'));
    }
}
