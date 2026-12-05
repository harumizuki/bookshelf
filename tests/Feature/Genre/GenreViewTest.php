<?php

namespace Tests\Feature\Genre;

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenreViewTest extends TestCase
{
    private ConnectionResolverInterface $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $this->resolver = Model::getConnectionResolver();
        $db = Mockery::mock(DatabaseManager::class);
        $db->shouldNotReceive('connection');
        $this->app->instance('db', $db);
        Model::setConnectionResolver($db);
        $this->withoutVite();
        $this->withViewErrors([]);
        $user = new User;
        $user->setRawAttributes(['id' => 1, 'name' => '表示確認', 'email' => 'reader@example.com']);
        $this->actingAs($user, 'web');
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver($this->resolver);
        parent::tearDown();
    }

    public static function screens(): array
    {
        return [['index-empty'], ['index-filled'], ['create'], ['edit'], ['show-empty'], ['show-filled']];
    }

    #[DataProvider('screens')]
    public function test_genre_views_render_without_missing_route_links(string $screen): void
    {
        foreach (['ranking.index'] as $name) {
            $this->assertFalse(app('router')->has($name));
        }
        $genre = new Genre;
        $genre->setRawAttributes(['id' => 7, 'name' => '小説', 'books_count' => 1]);
        $data = [];
        if (str_starts_with($screen, 'index')) {
            $view = 'genres.index';
            $data = ['genres' => collect($screen === 'index-empty' ? [] : [$genre])];
        } elseif (str_starts_with($screen, 'show')) {
            $view = 'genres.show';
            $book = new Book;
            $book->setRawAttributes(['id' => 3, 'title' => '表示用の本', 'author' => '著者', 'image_url' => null]);
            $book->setRelation('genres', collect([$genre]));
            $items = $screen === 'show-empty' ? [] : [$book];
            $data = ['genre' => $genre, 'books' => new LengthAwarePaginator($items, count($items), 10)];
        } else {
            $view = 'genres.'.$screen;
            $data = ['genre' => $genre];
        }
        $rendered = $this->view($view, $data);
        $rendered->assertSee('ジャンル')->assertSee('ログアウト');
        $html = (string) $rendered;
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        foreach (['ランキング'] as $label) {
            $this->assertSame(0, $xpath->query('//nav//a[normalize-space(.)="'.$label.'"]')->length);
            $this->assertSame(2, $xpath->query('//nav//span[@aria-disabled="true"][normalize-space(.)="'.$label.'"]')->length);
        }
        $this->assertSame(2, $xpath->query('//nav//a[@href="'.route('favorites.index').'"]')->length);
        $this->assertSame(2, $xpath->query('//nav//a[@href="'.route('books.create').'"]')->length);
        $this->assertSame(1, $xpath->query('//nav//a[.//svg[contains(@class,"h-9")]]')->length);
        $this->assertSame(3, $xpath->query('//nav//a[@href="'.route('books.index').'"]')->length);
        $this->assertSame(2, $xpath->query('//nav//a[@href="'.route('genres.index').'"]')->length);
        $this->assertSame(2, $xpath->query('//nav//form[@action="'.route('logout').'"]')->length);
        $this->assertSame(0, $xpath->query('//a[@href="#"]')->length);
        if ($screen === 'create' || $screen === 'edit') {
            $action = $screen === 'create' ? route('genres.store') : route('genres.update', $genre);
            $rendered->assertSee('action="'.$action.'"', false)->assertSee('name="name"', false);
        }
        if ($screen === 'index-empty') {
            $rendered->assertSee('ジャンルが登録されていません。');
        }
        if ($screen === 'show-empty') {
            $rendered->assertSee('このジャンルの書籍はまだ登録されていません。');
        }
        if ($screen === 'show-filled') {
            $rendered->assertSee('表示用の本')->assertSee('著者')->assertSee('画像なし');
            $this->assertSame(2, $xpath->query('//main//a')->length);
            $rendered->assertSee('href="'.route('books.show', $book).'"', false);
            $this->assertSame(1, $xpath->query('//main//a[@href="'.route('books.index').'"]')->length);
        }
    }

    public function test_guest_navigation_keeps_login_and_registration_links(): void
    {
        $this->app['auth']->forgetGuards();
        $this->view('layouts.navigation')->assertSee('href="'.route('login').'"', false)
            ->assertSee('href="'.route('register').'"', false);
    }
}
