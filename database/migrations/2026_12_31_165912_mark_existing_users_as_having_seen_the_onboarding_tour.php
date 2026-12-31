<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\OnboardingTour;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The tour is for new users, so everyone who already has an account is recorded as having seen it.
     */
    public function up(): void
    {
        User::query()->eachById(function (User $user) {
            $user->setOption(OnboardingTour::SEEN_OPTION, now()->toIso8601String())->saveQuietly();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
