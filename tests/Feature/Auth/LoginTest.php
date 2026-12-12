<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginTest extends TestCase
{
    private $resolver;

    private $provider;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $db = Mockery::mock(DatabaseManager::class);
        $db->shouldNotReceive('connection');
        $this->app->instance('db', $db);
        Model::setConnectionResolver($db);
        $this->user = new User;
        $this->user->setRawAttributes(['id' => 42, 'email' => 'reader@example.com', 'password' => Hash::make('abcdefgh')]);
        // Only user lookup is mocked; Fortify's pipeline and the real session guard run.
        $this->provider = Mockery::mock(UserProvider::class);
        $this->provider->shouldNotReceive('updateRememberToken');
        $this->app['auth']->guard('web')->setProvider($this->provider);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function credentials(): array
    {
        return ['email' => 'reader@example.com', 'password' => 'abcdefgh'];
    }

    private function expectAttempt(string $email, string $password, bool $exists): void
    {
        $credentials = ['email' => $email, 'password' => $password];
        $this->provider->shouldReceive('retrieveByCredentials')->once()->with($credentials)
            ->andReturn($exists ? $this->user : null);
        if ($exists) {
            $this->provider->shouldReceive('validateCredentials')->once()->with($this->user, $credentials)
                ->andReturnUsing(fn ($user, $input) => Hash::check($input['password'], $user->getAuthPassword()));
        } else {
            $this->provider->shouldNotReceive('validateCredentials');
        }
    }

    public static function intendedUrls(): array
    {
        return [[null], ['/books/123'], ['https://example.com/unwanted']];
    }

    #[DataProvider('intendedUrls')]
    public function test_success_always_redirects_to_root_and_regenerates_session(?string $intended): void
    {
        $this->expectAttempt('reader@example.com', 'abcdefgh', true);
        $this->withSession(['_token' => 'original-token', 'url.intended' => $intended]);
        $session = session();
        $oldId = $session->getId();
        $guard = $this->app['auth']->guard('web');
        $response = $this->post('/login?remember=1', $this->credentials() + ['remember' => true]);
        $response->assertRedirect('/')->assertCookieMissing($guard->getRecallerName());
        $this->assertAuthenticatedAs($this->user, 'web');
        $this->assertNotSame($oldId, $session->getId());
        $this->assertNotSame('original-token', $session->token());
        $this->assertSame(42, $session->get($guard->getName()));
    }

    public static function failedCredentials(): array
    {
        return [['missing@example.com', 'abcdefgh', false], ['reader@example.com', 'wrong-password', true]];
    }

    #[DataProvider('failedCredentials')]
    public function test_failed_credentials_preserve_guest_and_never_flash_password(string $email, string $password, bool $exists): void
    {
        $this->expectAttempt($email, $password, $exists);
        $message = 'メールアドレスまたはパスワードが正しくありません。';
        $response = $this->from('/login')->post('/login', compact('email', 'password'));
        $response->assertRedirect('/login')->assertSessionHasErrors(['email' => $message])
            ->assertSessionHas('_old_input.email', $email)->assertSessionMissing('_old_input.password');
        $this->withoutVite();
        $this->followRedirects($response)->assertOk()->assertViewIs('auth.login')
            ->assertSeeText($message)->assertSee('value="'.$email.'"', false);
        $this->assertGuest('web');
    }

    public function test_repeated_failures_temporarily_block_valid_credentials(): void
    {
        $invalid = ['email' => $this->user->email, 'password' => 'wrong-password'];
        $this->provider->shouldReceive('retrieveByCredentials')->with($invalid)->times(5)->andReturn($this->user);
        $this->provider->shouldReceive('validateCredentials')->with($this->user, $invalid)->times(5)->andReturn(false);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/login', $invalid)->assertUnprocessable()
                ->assertJsonPath('errors.email.0', 'メールアドレスまたはパスワードが正しくありません。');
        }

        $this->postJson('/login', $this->credentials())->assertTooManyRequests()->assertJsonValidationErrors('email');
        $this->assertGuest('web');
        $this->travel(61)->seconds();
        $this->expectAttempt($this->user->email, 'abcdefgh', true);
        $this->post('/login', $this->credentials())->assertRedirect('/');
        $this->assertAuthenticatedAs($this->user, 'web');
    }

    public function test_invalid_input_is_rejected_before_credentials_are_checked(): void
    {
        $this->provider->shouldNotReceive('retrieveByCredentials');
        $this->postJson('/login', ['email' => ['invalid'], 'password' => ['invalid']])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'メールアドレスは文字列で入力してください。')
            ->assertJsonPath('errors.password.0', 'パスワードは文字列で入力してください。');
        $this->assertGuest('web');
    }

    public function test_empty_login_form_displays_the_required_field_messages(): void
    {
        $this->provider->shouldNotReceive('retrieveByCredentials');
        $this->withoutVite();
        $response = $this->from('/login')->post('/login');
        $response->assertRedirect('/login');
        $this->followRedirects($response)->assertOk()
            ->assertSeeText('メールアドレスを入力してください。')
            ->assertSeeText('パスワードを入力してください。');
        $this->assertGuest('web');
    }

    public function test_authenticated_user_cannot_login_again(): void
    {
        $this->actingAs($this->user, 'web');
        $this->provider->shouldNotReceive('retrieveByCredentials');
        $this->post('/login', [])->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user, 'web');
    }

    private function enforceCsrf(): void
    {
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_missing_csrf_prevents_authentication(): void
    {
        $this->enforceCsrf();
        $this->provider->shouldNotReceive('retrieveByCredentials');
        $this->withSession(['_token' => 'expected-token']);
        $this->post('/login', $this->credentials())->assertStatus(419);
        $this->assertGuest('web');
    }

    public function test_valid_csrf_allows_authentication(): void
    {
        $this->enforceCsrf();
        $this->expectAttempt('reader@example.com', 'abcdefgh', true);
        $this->withSession(['_token' => 'expected-token']);
        $this->post('/login', $this->credentials() + ['_token' => 'expected-token'])->assertRedirect('/');
        $this->assertAuthenticatedAs($this->user, 'web');
    }
}
