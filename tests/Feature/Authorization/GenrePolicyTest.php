<?php

namespace Tests\Feature\Authorization;

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use App\Policies\GenrePolicy;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GenrePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldNotReceive('connection');
        $this->app->instance('db', $database);
    }

    private function user(int $id): User
    {
        $user = new User;
        $user->setRawAttributes(['id' => $id]);

        return $user;
    }

    public function test_policy_is_registered_for_genre(): void
    {
        $this->assertInstanceOf(GenrePolicy::class, Gate::getPolicyFor(Genre::class));
    }

    public static function nonDestructiveAbilities(): array
    {
        return [['viewAny'], ['view'], ['create'], ['update']];
    }

    #[DataProvider('nonDestructiveAbilities')]
    public function test_every_logged_in_user_is_allowed_without_an_ownership_check(string $ability): void
    {
        $genre = Mockery::mock(Genre::class)->makePartial();
        // Viewing/editing must not depend on whether books are attached.
        $genre->shouldNotReceive('books');
        $argument = in_array($ability, ['viewAny', 'create'], true) ? Genre::class : $genre;

        foreach ([1, 2] as $id) {
            $this->assertTrue(Gate::forUser($this->user($id))->allows($ability, $argument));
        }
    }

    public static function allAbilities(): array
    {
        return [['viewAny'], ['view'], ['create'], ['update'], ['delete']];
    }

    #[DataProvider('allAbilities')]
    public function test_guests_are_denied_before_relationship_queries(string $ability): void
    {
        $genre = Mockery::mock(Genre::class)->makePartial();
        $genre->shouldNotReceive('books');
        $argument = in_array($ability, ['viewAny', 'create'], true) ? Genre::class : $genre;

        $this->assertFalse(Gate::forUser(null)->allows($ability, $argument));
    }

    public static function deleteCases(): array
    {
        return [
            'first user without books' => [1, false],
            'second user without books' => [2, false],
            'first user with books' => [1, true],
            'second user with books' => [2, true],
        ];
    }

    #[DataProvider('deleteCases')]
    public function test_delete_requires_no_attached_books(int $userId, bool $hasBooks): void
    {
        $relation = Mockery::mock(BelongsToMany::class);
        $relation->shouldReceive('exists')->once()->andReturn($hasBooks);
        $genre = Mockery::mock(Genre::class)->makePartial();
        $genre->shouldReceive('books')->once()->andReturn($relation);
        // A stale loaded collection must not decide deletion authorization.
        $genre->setRelation('books', collect($hasBooks ? [] : [new Book]));

        $this->assertSame(! $hasBooks, Gate::forUser($this->user($userId))->allows('delete', $genre));
    }
}
