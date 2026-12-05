<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * These two columns were added by editing the 2026_12_04_000200 migration after it had already run on live,
 * so existing databases never got them. Adds them where missing (fresh installs already have them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_conversations', 'ad_entry_at')) {
                $table->timestampTz('ad_entry_at')->nullable();
            }
            if (! Schema::hasColumn('wa_conversations', 'entry_window_until')) {
                $table->timestampTz('entry_window_until')->nullable();
            }
        });
    }

    public function down(): void {}
};
