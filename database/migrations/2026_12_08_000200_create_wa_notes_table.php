<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Internal notes of the team about one WhatsApp number (never sent to the customer).
        Schema::create('wa_notes', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 20)->index();
            $table->text('note');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->softDeletesTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_notes');
    }
};
