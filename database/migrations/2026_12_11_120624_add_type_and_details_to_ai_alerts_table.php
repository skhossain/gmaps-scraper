<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->string('type', 30)->nullable()->index(); // a key of AiAlert::TYPES (DEAL_READY, SECURITY, ...)
            $table->json('details')->nullable();             // what the AI collected: name, business, package, offers...
        });
    }

    public function down(): void
    {
        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn(['type', 'details']);
        });
    }
};
