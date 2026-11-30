<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // WebRTC signalling kept with the call (PHP keeps nothing in memory between requests).
        Schema::table('wa_calls', function (Blueprint $table) {
            $table->text('offer_sdp')->nullable(); // incoming: the customer's offer, read by the agent who answers
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('wa_calls', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('offer_sdp');
        });
    }
};
