<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The unanswered question an alert is about, so the inbox can offer to teach the agent's answer.
        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->foreignId('question_id')->nullable()->constrained('ai_questions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('question_id');
        });
    }
};
