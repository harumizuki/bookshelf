<?php

namespace Tests\Unit\Models;

use App\Models\Book;
use App\Models\User;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;

class ModelAttributeTest extends TestCase
{
    public function test_publication_date_is_a_date_and_renders_without_time(): void
    {
        $book = new Book;
        $book->setRawAttributes(['published_date' => '2024-02-29']);

        $this->assertInstanceOf(DateTimeInterface::class, $book->published_date);
        $this->assertSame('2024-02-29', (string) $book->published_date);
        $this->assertSame('2024-02-29', $book->toArray()['published_date']);
    }

    public function test_user_hides_credentials_in_array_and_json_output(): void
    {
        $user = new User;
        $user->setRawAttributes([
            'name' => 'テスト利用者',
            'email' => 'reader@example.com',
            'password' => 'dummy-password-hash',
            'remember_token' => 'dummy-remember-token',
        ]);

        $json = json_decode($user->toJson(), true, flags: JSON_THROW_ON_ERROR);
        foreach ([$user->toArray(), $json] as $attributes) {
            $this->assertArrayNotHasKey('password', $attributes);
            $this->assertArrayNotHasKey('remember_token', $attributes);
            $this->assertSame('テスト利用者', $attributes['name']);
            $this->assertSame('reader@example.com', $attributes['email']);
        }
    }
}
