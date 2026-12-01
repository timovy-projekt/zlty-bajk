<?php

namespace App\Policies;

use App\Models\Rental;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RentalPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->hasVerifiedEmail()
            && ($user->isCustomer() || $user->isAdmin());
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Rental $rental): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        return $user->isAdmin() || $rental->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
