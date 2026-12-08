<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What Meta says it charges for the messages we send (the "pricing" object of the status webhook). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->string('pricing_type', 40)->nullable(); // regular | free_entry_point | free_customer_service
        });
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->string('meta_pricing', 40)->nullable();          // pricing type of our newest message Meta has priced
            $table->timestampTz('meta_pricing_at')->nullable();      // when that message was sent
            $table->timestampTz('entry_denied_at')->nullable();      // Meta charged a message sent after the ad click
        });
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', fn (Blueprint $table) => $table->dropColumn('pricing_type'));
        Schema::table('wa_conversations', fn (Blueprint $table) => $table->dropColumn(['meta_pricing', 'meta_pricing_at', 'entry_denied_at']));
    }
};
