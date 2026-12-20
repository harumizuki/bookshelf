<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\Review;
use App\Models\User;

class ReviewPolicy
{
    public function like(User $user, Review $review): bool
    {
        $userId = $user->getAuthIdentifier();
        $ownerId = $review->user_id;

        return $userId !== null && $ownerId !== null
            && (string) $userId !== (string) $ownerId;
    }

    public function update(User $user, Review $review): bool
    {
        $userId = $user->getAuthIdentifier();
        $ownerId = $review->user_id;

        return $userId !== null && $ownerId !== null
            && (string) $userId === (string) $ownerId;
    }

    public function delete(User $user, Review $review): bool
    {
        return $this->update($user, $review);
    }

    public function create(User $user, Book $book): bool
    {
        return true;
    }
}
