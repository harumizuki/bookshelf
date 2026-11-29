<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\PresenceVerifierInterface;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Mockery;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    private $resolver;

    private $creator;

    private int $duplicates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $db = Mockery::mock(DatabaseManager::class);
        $db->shouldNotReceive('connection');
        $this->app->instance('db', $db);
        Model::setConnectionResolver($db);
        $presence = Mockery::mock(PresenceVerifierInterface::class);
        $presence->shouldReceive('getCount')->andReturnUsing(fn () => $this->duplicates);
        $this->app['validator']->setPresenceVerifier($presence);
        $this->assertInstanceOf(CreateNewUser::class, $this->app->make(CreatesNewUsers::class));
        $this->creator = Mockery::mock(CreatesNewUsers::class);
        $this->app->instance(CreatesNewUsers::class, $this->creator);
        Event::fake([Registered::class]);
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    private function input(): array
    {
        return ['name' => '登録者', 'email' => 'reader@example.com', 'password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'];
    }

    private function user(): User
    {
        $user = new User;
        $user->setRawAttributes(['id' => 42, 'name' => '登録者', 'email' => 'reader@example.com']);

        return $user;
    }

    public function test_registration_uses_only_validated_fields_logs_in_and_rotates_session(): void
    {
        $user = $this->user();
        $this->creator->shouldReceive('create')->once()->with([
            'name' => '登録者', 'email' => 'reader@example.com', 'password' => 'abcdefgh',
        ])->andReturn($user);
        $this->withSession(['url.intended' => '/unwanted', '_token' => 'old-token']);
        $session = session();
        $id = $session->getId();
        $this->post('/register', $this->input() + ['id' => 999, 'remember' => true, 'email_verified_at' => '2026-01-01'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotSame($id, $session->getId());
        $this->assertNotSame('old-token', $session->token());
        Event::assertDispatched(Registered::class, fn ($event) => $event->user === $user);
    }

    public function test_missing_csrf_token_prevents_registration(): void
    {
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->creator->shouldNotReceive('create');
        $this->withSession(['_token' => 'required-token']);
        $this->post('/register', $this->input())->assertStatus(419);
        $this->assertGuest('web');
        Event::assertNotDispatched(Registered::class);
    }

    public function test_invalid_input_does_not_create_or_login(): void
    {
        $this->creator->shouldNotReceive('create');
        $this->from('/register')->post('/register', array_replace($this->input(), ['password' => 'short']))
            ->assertRedirect('/register')->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->assertGuest('web');
        Event::assertNotDispatched(Registered::class);
    }

    public function test_duplicate_email_does_not_create_or_login(): void
    {
        $this->duplicates = 1;
        $this->creator->shouldNotReceive('create');
        $this->post('/register', $this->input())->assertSessionHasErrors('email');
        $this->assertGuest('web');
        Event::assertNotDispatched(Registered::class);
    }

    public function test_authenticated_user_cannot_register_again(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'web');
        $this->creator->shouldNotReceive('create');
        $this->post('/register', [])->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'web');
        Event::assertNotDispatched(Registered::class);
    }

    public function test_creation_failure_does_not_login_or_dispatch_registered(): void
    {
        $this->creator->shouldReceive('create')->once()->andThrow(new \RuntimeException('Storage failure'));
        $this->withoutExceptionHandling();
        try {
            $this->post('/register', $this->input());
            $this->fail('Expected storage failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Storage failure', $exception->getMessage());
            $this->assertGuest('web');
            Event::assertNotDispatched(Registered::class);
        }
    }

    public function test_action_passes_only_allowed_fields_and_a_real_hash_to_eloquent(): void
    {
        $user = $this->user();
        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('create')->once()->withArgs(function ($attributes) {
            $this->assertSame(['name', 'email', 'password'], array_keys($attributes));
            $this->assertSame('登録者', $attributes['name']);
            $this->assertSame('reader@example.com', $attributes['email']);
            $this->assertNotSame('abcdefgh', $attributes['password']);
            $this->assertTrue(Hash::check('abcdefgh', $attributes['password']));

            return true;
        })->andReturn($user);
        $users = Mockery::mock(User::class)->makePartial();
        $users->shouldReceive('newQuery')->once()->andReturn($builder);
        $this->assertSame($user, (new CreateNewUser($users))->create($this->input() + ['id' => 999]));
    }
}
