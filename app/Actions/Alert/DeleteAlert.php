<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use Illuminate\Support\Facades\Gate;

class DeleteAlert
{
    /**
     * Authorize and delete an alert, along with its firing history.
     */
    public function handle(Alert $alert): void
    {
        Gate::authorize('manage', $alert);

        $alert->delete();
    }
}
