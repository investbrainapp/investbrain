<?php

declare(strict_types=1);

use App\Models\Split;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stores a split as the two numbers of its ratio (4 new shares for 1 old share) instead of one
     * decimal, which can't hold a ratio like 1-for-3 exactly.
     */
    public function up(): void
    {
        Schema::table('splits', function (Blueprint $table) {
            $table->double('new_shares')->default(1);
            $table->double('old_shares')->default(1);
        });

        DB::table('splits')
            ->select(['id', 'split_amount'])
            ->orderBy('id')
            ->each(function (object $split) {

                [$new_shares, $old_shares] = Split::toRatio((float) $split->split_amount);

                DB::table('splits')
                    ->where('id', $split->id)
                    ->update(['new_shares' => $new_shares, 'old_shares' => $old_shares]);
            });

        Schema::table('splits', function (Blueprint $table) {
            $table->dropColumn('split_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('splits', function (Blueprint $table) {
            $table->double('split_amount')->default(1);
        });

        DB::table('splits')->update(['split_amount' => DB::raw('new_shares / old_shares')]);

        Schema::table('splits', function (Blueprint $table) {
            $table->dropColumn(['new_shares', 'old_shares']);
        });
    }
};
