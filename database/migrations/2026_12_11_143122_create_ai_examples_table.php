<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Answers the team chose to teach the AI: shown to it as examples for customers of these business types.
        Schema::create('ai_examples', function (Blueprint $table) {
            $table->id();
            $table->string('types', 100)->nullable(); // business types, space separated; null: every customer
            $table->text('question');
            $table->text('answer');
            $table->string('wa_id', 20)->nullable(); // the chat it was taken from
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_examples');
    }
};
