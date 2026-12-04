<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });

        Schema::create('ad_sources', function (Blueprint $table) {
            $table->id();
            $table->string('source_id')->unique();          // Meta's ad id (referral.source_id)
            $table->string('source_type', 20)->nullable();  // ad | post
            $table->string('headline', 200)->nullable();
            $table->text('source_url')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 30)->nullable();
            $table->timestampsTz();
        });

        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 30)->nullable();
            $table->string('source', 20)->nullable();            // where the customer came from: ad | website | facebook_page | ...
            $table->boolean('tag_manual')->default(false);        // set by hand: ads must not override it
            $table->timestampTz('ad_entry_at')->nullable();       // when the customer last messaged us from a Click-to-WhatsApp ad
            $table->timestampTz('entry_window_until')->nullable(); // Meta's free entry point window (templates free) after we replied in time
            $table->foreignId('ad_source_id')->nullable()->constrained()->nullOnDelete();
            $table->index('project_id');
        });

        Schema::table('templates', function (Blueprint $table) {
            $table->string('category', 30)->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('category');
        });
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ad_source_id');
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn(['category', 'source', 'tag_manual', 'ad_entry_at', 'entry_window_until']);
        });
        Schema::dropIfExists('ad_sources');
        Schema::dropIfExists('projects');
    }
};
