<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->boolean('ai')->default(false); // written and sent by the AI reply, not by an agent
        });
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->timestamp('ai_paused_until')->nullable(); // the AI handed the chat to an agent: it stays quiet until then
        });
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->dropColumn('ai');
        });
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropColumn('ai_paused_until');
        });
    }
};
