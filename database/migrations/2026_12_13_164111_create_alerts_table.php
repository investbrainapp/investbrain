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
        Schema::create('alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('symbol')->nullable();
            $table->foreignUuid('portfolio_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('metric');
            $table->string('direction')->nullable();
            $table->double('threshold')->nullable();
            $table->text('prompt')->nullable();
            $table->string('check_frequency')->nullable();
            $table->string('repeat')->default('every_crossing');
            $table->boolean('notify_email')->default(false);
            $table->string('webhook_url', 2048)->nullable();
            $table->boolean('ai_message')->default(false);
            $table->boolean('enabled')->default(true);
            $table->string('off_reason')->nullable();
            $table->boolean('armed')->default(true);
            $table->boolean('was_past')->nullable();
            $table->double('last_value')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_fired_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'enabled', 'symbol']);
        });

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
        Schema::dropIfExists('alerts');
    }
};
