<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('split_transaction', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('split_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('transaction_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['split_id', 'transaction_id']);
            $table->index('transaction_id');
        });

        Schema::table('splits', function (Blueprint $table) {
            $table->timestamp('dividends_adjusted_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('splits', function (Blueprint $table) {
            $table->dropColumn('dividends_adjusted_at');
        });

        Schema::dropIfExists('split_transaction');
    }
};
