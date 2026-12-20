<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\BookSeeder;
use Database\Seeders\GenreSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seeders\SeederTestCase;

class HomePageTest extends SeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public static function indexPaths(): array
    {
        return [['/'], ['/books']];
    }

    #[DataProvider('indexPaths')]
    public function test_guest_can_page_through_books_at_either_url(string $path): void
    {
        $this->seed([UserSeeder::class, GenreSeeder::class, BookSeeder::class]);

        $first = $this->get($path)->assertOk()->assertViewIs('books.index');
        $books = $first->viewData('books');
        $this->assertSame(10, $books->count());
        $this->assertSame(11, $books->total());
        $next = $books->nextPageUrl();
        $this->assertSame(url($path).'?page=2', $next);
        $first->assertSee('href="'.$next.'"', false);

        $second = $this->get($next)->assertOk()->assertViewIs('books.index');
        $remaining = $second->viewData('books');
        $this->assertSame(2, $remaining->currentPage());
        $this->assertCount(1, $remaining);
        $this->assertNotContains($remaining->first()->id, $books->pluck('id')->all());
        $second->assertSeeText($remaining->first()->title);
    }

    public function test_login_after_visiting_a_protected_url_lands_on_the_book_index(): void
    {
        $user = User::factory()->create(['password' => Hash::make('reader-password')]);
        $this->get('/favorites')->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', url('/favorites'));

        $login = $this->post('/login', ['email' => $user->email, 'password' => 'reader-password']);
        $login->assertRedirect('/');
        $this->assertAuthenticatedAs($user, 'web');
        $this->followRedirects($login)->assertOk()->assertViewIs('books.index');
    }

    public function test_registration_lands_on_the_book_index(): void
    {
        $registration = $this->post('/register', [
            'name' => '読者', 'email' => 'reader@example.com',
            'password' => 'reader-password', 'password_confirmation' => 'reader-password',
        ]);
        $registration->assertRedirect('/');
        $this->assertAuthenticated('web');
        $this->followRedirects($registration)->assertOk()->assertViewIs('books.index');
    }

    public static function authenticationPaths(): array
    {
        return [['/login'], ['/register']];
    }

    #[DataProvider('authenticationPaths')]
    public function test_signed_in_user_on_an_authentication_page_lands_on_the_book_index(string $path): void
    {
        $redirect = $this->actingAs(User::factory()->create(), 'web')->get($path);
        $redirect->assertRedirect('/');
        $this->followRedirects($redirect)->assertOk()->assertViewIs('books.index');
    }
}
