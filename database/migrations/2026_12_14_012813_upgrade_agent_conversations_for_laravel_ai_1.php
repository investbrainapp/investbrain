<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * laravel/ai 1.x records who a conversation belongs to as a morph (participant_type and participant_id)
 * instead of user_id, keeps a message's tool calls and results in a single steps column, and gives each
 * message a status. This moves the tables made for 0.x over without losing existing chats. The SDK's own
 * migration makes participant_id a big integer, but users here have UUID keys, so it's a UUID.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $userMorphClass = (new User)->getMorphClass();

        // the app still finds and deletes a user's chats by user_id, so conversations keep it
        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->string('participant_type')->nullable()->after('id');
            $table->uuid('participant_id')->nullable()->after('participant_type');
        });

        DB::table('agent_conversations')->update([
            'participant_type' => $userMorphClass,
            'participant_id' => DB::raw('user_id'),
        ]);

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->index(['participant_type', 'participant_id', 'updated_at'], 'participant_updated_at_index');
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->string('participant_type')->nullable()->after('conversation_id');
            $table->uuid('participant_id')->nullable()->after('participant_type');
            $table->longText('steps')->nullable()->after('attachments');
            $table->string('status', 25)->default('completed')->after('meta');
        });

        // earlier tool calls aren't carried over: replaying them in the 1.x step format could confuse the provider,
        // and the chat only ever shows a message's text
        DB::table('agent_conversation_messages')->update([
            'participant_type' => $userMorphClass,
            'participant_id' => DB::raw('user_id'),
            'steps' => '[]',
        ]);

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex('conversation_index');
            $table->dropIndex(['user_id']);
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropColumn(['user_id', 'tool_calls', 'tool_results']);
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'participant_type', 'participant_id', 'updated_at'], 'conversation_index');
            $table->index(['participant_type', 'participant_id', 'agent'], 'participant_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $userMorphClass = (new User)->getMorphClass();

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropIndex('conversation_index');
            $table->dropIndex('participant_index');
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->after('conversation_id');
            $table->text('tool_calls')->nullable()->after('attachments');
            $table->text('tool_results')->nullable()->after('tool_calls');
        });

        DB::table('agent_conversation_messages')
            ->where('participant_type', $userMorphClass)
            ->update(['user_id' => DB::raw('participant_id'), 'tool_calls' => '[]', 'tool_results' => '[]']);

        // messages written by 1.x for anything other than a user can't be kept under user_id
        DB::table('agent_conversation_messages')->whereNull('user_id')->delete();

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropColumn(['participant_type', 'participant_id', 'steps', 'status']);
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->index(['conversation_id', 'user_id', 'updated_at'], 'conversation_index');
            $table->index(['user_id']);
        });

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->dropIndex('participant_updated_at_index');
        });

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->dropColumn(['participant_type', 'participant_id']);
        });
    }
};
