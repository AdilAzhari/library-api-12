<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enum\UserRoles;
use App\Models\Book;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

final class BookPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->create($user);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [UserRoles::ADMIN, UserRoles::LIBRARIAN], true);
    }

    public function update(User $user, Book $book): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Book $book): bool
    {
        return $this->create($user);
    }
}
