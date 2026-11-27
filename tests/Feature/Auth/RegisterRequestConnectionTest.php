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

    private array $registrationInput = [];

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
            // The future registration Controller must explicitly select persistence input.
            $this->registrationInput = $request->safe()->only(['name', 'email', 'password']);

            return response()->json(['request_class' => get_class($request)]);
        })->middleware('web');
    }

    private function validInput(): array
    {
        return ['name' => '名', 'email' => 'reader@example.com',
            'password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'];
    }

    public function test_validated_input_provides_explicit_registration_fields(): void
    {
        $input = $this->validInput();
        $this->postJson('/_test/register-request', $input + ['extra' => 'ignored'])
            ->assertOk()->assertExactJson(['request_class' => RegisterRequest::class]);
        $this->assertTrue($this->endpointReached);
        $this->assertSame($input, $this->validatedInput);
        $this->assertSame(['name' => '名', 'email' => 'reader@example.com', 'password' => 'abcdefgh'], $this->registrationInput);
        $this->assertSame([['users', 'email', 'reader@example.com']], $this->presenceChecks);
        $this->assertGuest('web');
    }

    public static function nameLengths(): array
    {
        return [[255, true], [256, false]];
    }

    #[DataProvider('nameLengths')]
    public function test_name_character_limit_over_http(int $length, bool $valid): void
    {
        // Japanese names distinguish character count from UTF-8 byte count.
        $name = str_repeat('名', $length);
        $response = $this->postJson('/_test/register-request', array_replace($this->validInput(), ['name' => $name]));
        if ($valid) {
            $response->assertOk();
            $this->assertSame($name, $this->validatedInput['name']);
        } else {
            $response->assertUnprocessable()->assertJsonPath('errors.name.0', 'お名前は255文字以内で入力してください。');
        }
        $this->assertSame($valid, $this->endpointReached);
    }

    public static function emailLengths(): array
    {
        return [[254, null], [255, null],
            [256, 'メールアドレスは255文字以内で入力してください。']];
    }

    #[DataProvider('emailLengths')]
    public function test_email_format_and_maximum_length_over_http(int $length, ?string $error): void
    {
        // Keep the local part and individual domain labels within their format limits.
        $email = str_repeat('a', 60).'@'.str_repeat(str_repeat('b', 50).'.', 3).str_repeat('c', $length - 214);
        $this->assertSame($length, strlen($email));
        $response = $this->postJson('/_test/register-request', array_replace($this->validInput(), ['email' => $email]));
        if ($error === null) {
            $response->assertOk();
            $this->assertSame($email, $this->validatedInput['email']);
            $this->assertSame([['users', 'email', $email]], $this->presenceChecks);
        } else {
            $response->assertUnprocessable()->assertJsonPath('errors.email.0', $error);
            $this->assertSame([], $this->presenceChecks);
        }
        $this->assertSame($error === null, $this->endpointReached);
    }

    #[DataProvider('nameLengths')]
    public function test_email_max_rule_in_isolation(int $length, bool $valid): void
    {
        // Isolate the actual Request's max rule: a 255-character value passes this rule,
        // while email syntax is tested separately through the complete HTTP validation.
        $request = new RegisterRequest;
        $rules = array_values(array_filter($request->rules()['email'], fn ($rule) => str_starts_with($rule, 'max:')));
        $this->assertCount(1, $rules);
        $validator = $this->app['validator']->make(['email' => str_repeat('a', $length)], ['email' => $rules], $request->messages());
        $this->assertSame($valid, $validator->passes());
        if (! $valid) {
            $this->assertSame('メールアドレスは255文字以内で入力してください。', $validator->errors()->first('email'));
        }
        $this->assertSame([], $this->presenceChecks);
    }

    public function test_email_domain_label_length_is_a_format_error_below_255_characters(): void
    {
        $email = 'reader@'.str_repeat('a', 64).'.com';
        $this->assertLessThan(255, strlen($email));
        $this->postJson('/_test/register-request', array_replace($this->validInput(), ['email' => $email]))
            ->assertUnprocessable()->assertJsonPath('errors.email.0', '有効なメールアドレスを入力してください。');
        $this->assertFalse($this->endpointReached);
        $this->assertSame([], $this->presenceChecks);
    }

    public static function passwords(): array
    {
        return [
            'seven characters' => ['abcdefg', false, 'パスワードは8文字以上で入力してください。'],
            'eight letters' => ['abcdefgh', true, null],
            'numbers only' => ['12345678', true, null],
            '72 bytes' => [str_repeat('a', 72), true, null],
            '73 bytes' => [str_repeat('a', 73), false, 'パスワードはUTF-8で72バイト以内で入力してください。'],
            'Japanese seven' => [str_repeat('あ', 7), false, 'パスワードは8文字以上で入力してください。'],
            'Japanese eight' => [str_repeat('あ', 8), true, null],
            'Japanese 72 bytes' => [str_repeat('あ', 24), true, null],
            'Japanese 73 bytes' => [str_repeat('あ', 24).'a', false, 'パスワードはUTF-8で72バイト以内で入力してください。'],
            'null' => [null, false, 'パスワードを入力してください。'],
            'empty' => ['', false, 'パスワードを入力してください。'],
            'array' => [['abcdefgh'], false, 'パスワードは文字列で入力してください。'],
            'number' => [12345678, false, 'パスワードは文字列で入力してください。'],
            'NUL' => ["abcd\0efgh", false, 'パスワードにNUL文字は使用できません。'],
        ];
    }

    #[DataProvider('passwords')]
    public function test_password_rules(mixed $password, bool $valid, ?string $message): void
    {
        $response = $this->postJson('/_test/register-request', array_replace($this->validInput(), [
            'password' => $password, 'password_confirmation' => $password,
        ]));
        if ($valid) {
            $response->assertOk();
            $this->assertSame($password, $this->validatedInput['password']);
        } else {
            $response->assertUnprocessable()->assertJsonPath('errors.password.0', $message);
        }
        $this->assertSame($valid, $this->endpointReached);
    }

    public static function confirmationInputs(): array
    {
        return [
            [[], '確認用パスワードを入力してください。'],
            [['password_confirmation' => ''], '確認用パスワードを入力してください。'],
            [['password_confirmation' => ['abcdefgh']], '確認用パスワードは文字列で入力してください。'],
            [['password_confirmation' => 'different'], '確認用パスワードが一致しません。'],
        ];
    }

    #[DataProvider('confirmationInputs')]
    public function test_confirmation_errors_do_not_flash_credentials(array $confirmation, string $message): void
    {
        $input = $this->validInput();
        unset($input['password_confirmation']);
        $this->from('/register')->post('/_test/register-request', $input + $confirmation)
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['password_confirmation' => $message])
            ->assertSessionHas('_old_input.name', '名')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->assertFalse($this->endpointReached);
    }

    public function test_missing_password_is_rejected(): void
    {
        $input = $this->validInput();
        unset($input['password']);
        $this->postJson('/_test/register-request', $input)->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'パスワードを入力してください。');
        $this->assertFalse($this->endpointReached);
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
        $this->postJson('/_test/register-request', $input + ['password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'])
            ->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', $message);
        $this->assertFalse($this->endpointReached);
        if ($field === 'email') {
            $this->assertSame([], $this->presenceChecks);
        }
    }

    public function test_duplicate_email_is_rejected_using_fake_presence_verifier(): void
    {
        $this->existingEmailCount = 1;
        $this->postJson('/_test/register-request', $this->validInput())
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

    public function test_production_registration_requires_valid_input(): void
    {
        $this->post('/register')->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertFalse(Fortify::$registersRoutes);
        $this->assertGuest('web');
    }
}
