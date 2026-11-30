<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One Google Maps collector run: a business type searched in one or more districts/thanas, one after
        // another. Laravel creates it ("queued"); the Node worker (collector-worker/) picks it up and updates it.
        Schema::create('scrape_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('business_type');
            $table->integer('delay');        // seconds between two listings
            $table->integer('max_results');  // listings per location
            $table->jsonb('jobs');           // [{district, thana}], thana '' = whole district
            $table->string('status', 10)->default('queued'); // queued | running | done | stopped | failed
            $table->integer('current_job')->default(0);     // index into jobs
            $table->jsonb('progress')->default('{}');       // current location: {current, total, saved, skipped, duplicates}
            $table->jsonb('totals')->default('{}');         // whole run: {saved, skipped, duplicates}
            $table->boolean('stop_requested')->default(false);
            $table->text('error')->nullable();
            $table->timestampTz('heartbeat_at')->nullable(); // the worker touches this while it runs
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE scrape_runs ADD CONSTRAINT scrape_runs_status_check CHECK (status IN ('queued', 'running', 'done', 'stopped', 'failed'))");
        // Only one run may be queued or running at a time (one browser, gentle on Google and the server).
        DB::statement("CREATE UNIQUE INDEX scrape_runs_one_active ON scrape_runs ((true)) WHERE status IN ('queued', 'running')");

        Schema::create('scrape_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scrape_run_id')->constrained()->cascadeOnDelete();
            $table->string('level', 8)->default('info'); // info | success | warn | error
            $table->text('message');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['scrape_run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scrape_logs');
        Schema::dropIfExists('scrape_runs');
    }
};
