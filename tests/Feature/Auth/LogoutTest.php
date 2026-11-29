<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
        $this->withoutVite();
    }

    private function authenticateInMemory(): void
    {
        // No saved user and no remember token: this does not test real DB authentication.
        $user = new User;
        $user->setRawAttributes(['id' => 1, 'name' => 'Logout test user']);
        $this->actingAs($user, 'web');
    }

    private function enforceCsrf(): void
    {
        // Laravel normally bypasses CSRF in tests; enable it for these HTTP cases only.
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_logout_clears_authentication_session_and_regenerates_csrf_token(): void
    {
        $this->authenticateInMemory();
        $this->enforceCsrf();
        $this->withSession(['logout_marker' => 'must disappear', '_token' => 'original-token']);
        $session = $this->app['session.store'];
        $oldId = $session->getId();
        $oldToken = $session->token();

        $this->post(route('logout'), ['_token' => $oldToken])
            ->assertRedirect('/login')
            ->assertSessionMissing('logout_marker');

        $this->assertGuest('web');
        $this->assertNotSame($oldId, $session->getId());
        $this->assertNotSame($oldToken, $session->token());
        $this->assertNotEmpty($session->token());
        $this->assertFalse($session->has($this->app['auth']->guard('web')->getName()));
        $this->get('/login')->assertOk()->assertViewIs('auth.login');
        $this->get('/register')->assertOk()->assertViewIs('auth.register');
    }

    public static function invalidTokens(): array
    {
        return [['missing'], ['incorrect']];
    }

    #[DataProvider('invalidTokens')]
    public function test_invalid_csrf_does_not_log_the_user_out(string $kind): void
    {
        $this->authenticateInMemory();
        $this->enforceCsrf();
        $this->withSession(['logout_marker' => 'keep', '_token' => 'original-token']);
        $payload = $kind === 'missing' ? [] : ['_token' => 'incorrect-token'];

        $this->post('/logout', $payload)->assertStatus(419);

        $this->assertAuthenticated('web');
        $this->assertSame('keep', session('logout_marker'));
        $this->assertSame('original-token', session()->token());
    }

    public function test_guest_is_redirected_to_login_without_entering_logout_action(): void
    {
        $this->enforceCsrf();
        $this->withSession(['logout_marker' => 'keep', '_token' => 'guest-token']);
        $this->post('/logout', ['_token' => 'guest-token'])->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertSame('keep', session('logout_marker'));
    }

    public function test_get_logout_is_not_available(): void
    {
        $this->get('/logout')->assertStatus(405);
    }

    public function test_only_explicit_login_and_logout_routes_use_fortify_controller(): void
    {
        $this->assertFalse(Fortify::$registersRoutes);
        $logout = Route::getRoutes()->getByName('logout');
        $this->assertSame(['POST'], $logout->methods());
        $this->assertContains('web', $logout->gatherMiddleware());
        $this->assertContains('auth:web', $logout->gatherMiddleware());
        $this->assertSame(AuthenticatedSessionController::class.'@destroy', $logout->getActionName());

        $fortifyRoutes = collect(Route::getRoutes()->getRoutes())->filter(
            fn ($route) => str_starts_with($route->getActionName(), 'Laravel\\Fortify\\')
        );
        $this->assertSame(['login', 'logout'], $fortifyRoutes->pluck('uri')->values()->all());
        $this->post('/login')->assertSessionHasErrors(['email', 'password']);
        $this->post('/register')->assertSessionHasErrors(['name', 'email', 'password']);
    }
}
