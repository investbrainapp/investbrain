<?php

declare(strict_types=1);

use App\Models\Split;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Folds the zero cost "split" transactions created by older versions into the transactions
     * that came before them, which is how splits are handled from now on.
     */
    public function up(): void
    {
        Split::convertLegacySplitTransactions();
    }

    /**
     * The conversion can't be undone, as the original split transactions are gone.
     */
    public function down(): void
    {
        //
    }
};
