<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One bulk WhatsApp send. The recipient list is fixed when it starts; `position` is how far it got,
        // so the queue job can stop and continue (worker restarts, long runs) without sending twice.
        Schema::create('bulk_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mode', 10);                 // text | template
            $table->text('text')->nullable();           // mode text: body with {placeholders}
            $table->jsonb('template')->nullable();      // mode template: {name, language, params: [field, ...]}
            $table->jsonb('filters');                   // what the user picked (for the record)
            $table->boolean('skip_sent')->default(true);
            $table->integer('delay_ms');
            $table->jsonb('settings');                  // {company, contact} at start time
            $table->jsonb('recipient_ids');
            $table->integer('position')->default(0);
            $table->integer('total');
            $table->integer('sent')->default(0);
            $table->integer('failed')->default(0);
            $table->integer('skipped')->default(0);
            $table->jsonb('errors')->default('[]');     // first 50 failures
            $table->string('status', 10)->default('queued'); // queued | running | done | stopped | failed
            $table->boolean('stop_requested')->default(false);
            $table->text('stop_reason')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE bulk_runs ADD CONSTRAINT bulk_runs_status_check CHECK (status IN ('queued', 'running', 'done', 'stopped', 'failed'))");
        DB::statement("CREATE UNIQUE INDEX bulk_runs_one_active ON bulk_runs ((true)) WHERE status IN ('queued', 'running')");
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_runs');
    }
};
