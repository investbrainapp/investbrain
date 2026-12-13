<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Alert;
use App\Models\User;

class AlertPolicy
{
    /**
     * Alerts are private to the user who made them.
     */
    public function manage(User $user, Alert $alert): bool
    {
        return $alert->user_id === $user->id;
    }
}
