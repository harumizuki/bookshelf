<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seeders\SeederTestCase;

class ForbiddenPageTest extends SeederTestCase
{
    private const GENERIC = 'この操作を行う権限がありません。';

    private const SELF_LIKE = '自分のレビューにはいいねできません。';

    private const LINKED = '書籍が登録されているジャンルは削除できません。';

    private User $owner;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->book = $this->owner->books()->create([
            'title' => '書籍', 'author' => '著者', 'isbn' => '1234567890123', 'published_date' => '2026-01-01',
        ]);
    }

    private function assertPage(TestResponse $response, string $message): void
    {
        $response->assertForbidden()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSeeText('403')->assertSeeText($message)
            ->assertDontSee('This action is unauthorized.')->assertDontSee('Forbidden')
            ->assertDontSee('SQLSTATE')->assertDontSee('book_genre_genre_id_foreign');

        foreach ([self::GENERIC, self::SELF_LIKE, self::LINKED] as $other) {
            if ($other !== $message) {
                $response->assertDontSeeText($other);
            }
        }
    }

    public static function debugModes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('debugModes')]
    public function test_only_the_owner_can_edit_update_or_delete_each_resource(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $reader = User::factory()->create();
        $review = $this->book->reviews()->create(['user_id' => $reader->id, 'rating' => 4, 'comment' => '感想']);

        foreach ([['books', $this->book, $reader], ['reviews', $review, $this->owner]] as [$prefix, $model, $user]) {
            $this->actingAs($user, 'web');
            $before = $model->fresh()->getAttributes();
            $url = "/{$prefix}/{$model->id}";
            $this->assertPage($this->get($url.'/edit'), self::GENERIC);
            $this->assertPage($this->put($url, []), self::GENERIC);
            $this->assertPage($this->delete($url), self::GENERIC);
            $this->assertSame($before, $model->fresh()->getAttributes());
        }
    }

    #[DataProvider('debugModes')]
    public function test_self_like_uses_the_bound_review_without_extra_queries(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $this->actingAs($this->owner, 'web');
        $review = $this->book->reviews()->create(['user_id' => $this->owner->id, 'rating' => 4, 'comment' => '感想']);
        DB::enableQueryLog();
        $this->assertPage($this->post("/reviews/{$review->id}/like", ['user_id' => 999]), self::SELF_LIKE);
        $this->assertCount(1, DB::getQueryLog()); // Route binding only.
        $this->assertDatabaseCount('review_likes', 0);
    }

    public function test_linked_genre_denial_does_not_repeat_the_policy_query(): void
    {
        $this->actingAs($this->owner, 'web');
        $genre = Genre::create(['name' => '小説']);
        $this->book->genres()->attach($genre);
        DB::enableQueryLog();
        $this->assertPage($this->delete("/genres/{$genre->id}"), self::LINKED);
        $this->assertCount(2, DB::getQueryLog()); // Route binding and GenrePolicy::delete.
        $this->assertDatabaseHas('book_genre', ['genre_id' => $genre->id, 'book_id' => $this->book->id]);
    }

    public function test_genre_linked_after_policy_check_shows_the_same_message(): void
    {
        $this->actingAs($this->owner, 'web');
        $genre = Genre::create(['name' => '小説']);
        // Simulate the MySQL RESTRICT error at DELETE after the real Policy has allowed it.
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
            if (str_starts_with($sql, 'delete from "genres"')) {
                $previous = new PDOException;
                $previous->errorInfo = ['23000', 1451, 'CONSTRAINT `book_genre_genre_id_foreign`'];
                throw new QueryException('mysql', $sql, $bindings, $previous);
            }
        });

        $this->assertPage($this->delete("/genres/{$genre->id}"), self::LINKED);
        $this->assertDatabaseHas('genres', ['id' => $genre->id]);
    }

    #[DataProvider('debugModes')]
    public function test_unrelated_denials_use_the_generic_message_and_hide_details(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $this->actingAs($this->owner, 'web');
        $genre = Genre::create(['name' => '小説']);
        $review = $this->book->reviews()->create([
            'user_id' => User::factory()->create()->id, 'rating' => 4, 'comment' => '感想',
        ]);
        Gate::before(fn () => Response::deny('private-detail'));
        Route::get('/_test/forbidden', fn () => abort(403, 'private-detail'));

        $responses = [
            $this->get('/_test/forbidden'),
            $this->post("/reviews/{$review->id}/like"),
            $this->delete("/genres/{$genre->id}"),
        ];
        foreach ($responses as $response) {
            $this->assertPage($response, self::GENERIC);
            $response->assertDontSee('private-detail');
        }
    }

    public function test_guests_not_found_and_json_responses_keep_their_existing_behavior(): void
    {
        config(['app.debug' => false]);
        $path = "/books/{$this->book->id}/edit";
        $this->get($path)->assertRedirect(route('login'));
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'web');
        $this->get('/books/999/edit')->assertNotFound()->assertDontSeeText(self::GENERIC);
        $this->getJson($path)->assertForbidden()->assertExactJson(['message' => 'This action is unauthorized.']);
    }
}
