<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\User;

class BookPolicy
{
    public function view(?User $user, Book $book): bool
    {
        return true;
    }

    public function viewAny(?User $user): bool
    {
        return true;
    }
}
