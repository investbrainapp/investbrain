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
        Schema::create('alert_firings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('alert_id')->constrained()->cascadeOnDelete();
            $table->double('value')->nullable();
            $table->string('title');
            $table->text('message');
            $table->boolean('written_by_ai')->default(false);
            $table->timestamp('fired_at');

            $table->index(['alert_id', 'fired_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alert_firings');
    }
};
