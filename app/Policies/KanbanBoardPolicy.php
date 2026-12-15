<?php

namespace App\Policies;

use App\Models\KanbanBoard;
use App\Models\User;

class KanbanBoardPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('superadmin') || $user->can('ver-tableros');
    }

    public function view(User $user, KanbanBoard $board): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        return $board->esAccesiblePara($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('superadmin') || $user->can('crear-tableros');
    }

    public function update(User $user, KanbanBoard $board): bool
    {
        return $board->puedeAdministrar($user);
    }

    public function delete(User $user, KanbanBoard $board): bool
    {
        return $board->puedeAdministrar($user);
    }
}
