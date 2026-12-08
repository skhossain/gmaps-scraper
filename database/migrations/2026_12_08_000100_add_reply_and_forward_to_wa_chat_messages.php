<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable(); // the message this one quotes
            $table->boolean('forwarded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->dropColumn(['reply_to_id', 'forwarded']);
        });
    }
};
