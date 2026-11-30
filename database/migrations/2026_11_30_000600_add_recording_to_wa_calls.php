<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Call recordings: made on the agent's device, uploaded here in pieces during the call, then moved to R2.
        Schema::table('wa_calls', function (Blueprint $table) {
            $table->string('recording_status', 10)->nullable(); // recording | local | uploaded | failed
            $table->integer('recording_chunks')->default(0);   // pieces received so far (next expected = this number)
            $table->string('recording_mime', 60)->nullable();
            $table->bigInteger('recording_size')->nullable();
            $table->string('recording_path')->nullable();       // key in R2 once uploaded
            $table->timestampTz('recording_updated_at')->nullable();
            $table->index('recording_status');
        });
    }

    public function down(): void
    {
        Schema::table('wa_calls', function (Blueprint $table) {
            $table->dropIndex(['recording_status']);
            $table->dropColumn(['recording_status', 'recording_chunks', 'recording_mime', 'recording_size', 'recording_path', 'recording_updated_at']);
        });
    }
};
