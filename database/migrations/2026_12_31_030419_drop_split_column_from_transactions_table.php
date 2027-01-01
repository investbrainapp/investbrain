<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Splits no longer add a transaction of their own, so nothing marks a transaction as a split.
     *
     * The column is kept when a split transaction from an older version couldn't be folded into
     * earlier transactions, as it is the only thing telling those rows apart from ordinary purchases.
     */
    public function up(): void
    {
        if (DB::table('transactions')->where('split', true)->exists()) {

            return;
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('split');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('transactions', 'split')) {

            return;
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('split')->default(false);
        });
    }
};
