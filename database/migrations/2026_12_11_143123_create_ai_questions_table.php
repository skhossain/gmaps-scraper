<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Questions the AI could not answer from the knowledge, counted, until the team answers them.
        Schema::create('ai_questions', function (Blueprint $table) {
            $table->id();
            $table->string('topic', 300);
            $table->string('types', 100)->nullable();
            $table->unsignedInteger('asked')->default(1);
            $table->string('last_wa_id', 20)->nullable();
            $table->timestampTz('last_asked_at')->useCurrent();
            $table->timestampTz('resolved_at')->nullable()->index();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution', 20)->nullable(); // answered | knowledge | ignored
            $table->foreignId('example_id')->nullable()->constrained('ai_examples')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_questions');
    }
};
