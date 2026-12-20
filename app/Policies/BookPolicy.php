<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\User;

class BookPolicy
{
    public function viewFavorites(User $user): bool
    {
        return true;
    }

    public function favorite(User $user, Book $book): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Book $book): bool
    {
        $userId = $user->getAuthIdentifier();
        $ownerId = $book->user_id;

        return $userId !== null && $ownerId !== null
            && (string) $userId === (string) $ownerId;
    }

    public function delete(User $user, Book $book): bool
    {
        return $this->update($user, $book);
    }

    public function view(?User $user, Book $book): bool
    {
        return true;
    }

    public function viewAny(?User $user): bool
    {
        return true;
    }
}
