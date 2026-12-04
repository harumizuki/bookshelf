<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\User;

class ReviewPolicy
{
    public function create(User $user, Book $book): bool
    {
        return true;
    }
}
