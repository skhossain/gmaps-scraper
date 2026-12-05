<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->string('media_path')->nullable();      // key of our copy in R2
            $table->unsignedBigInteger('media_size')->nullable();
            $table->string('media_status', 12)->nullable(); // stored | missing (gone from Meta) | purged (an admin deleted our copy)
            $table->index('media_status');
        });
    }

    public function down(): void
    {
        Schema::table('wa_chat_messages', function (Blueprint $table) {
            $table->dropIndex(['media_status']);
            $table->dropColumn(['media_path', 'media_size', 'media_status']);
        });
    }
};
