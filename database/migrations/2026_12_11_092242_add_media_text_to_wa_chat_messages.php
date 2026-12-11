<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->text('media_text')->nullable(); // the AI's transcript of a voice note, or what a photo / PDF shows
        });
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->dropColumn('media_text');
        });
    }
};
