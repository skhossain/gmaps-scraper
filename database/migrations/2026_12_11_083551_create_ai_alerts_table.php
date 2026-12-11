<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The AI reply tells the team about a chat: a deal the customer confirmed, or a question it could not answer.
        Schema::create('ai_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 20)->index();
            $table->string('kind', 20); // deal | confused
            $table->text('note');
            $table->timestampTz('read_at')->nullable()->index();
            $table->foreignId('read_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_alerts');
    }
};
