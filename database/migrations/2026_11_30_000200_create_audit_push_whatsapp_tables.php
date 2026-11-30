<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /* ---------- activity log: who did what, when, from where ---------- */
        // user_id has no foreign key and the username is copied in, so history survives deleting a user.
        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('username', 64)->nullable();
            $table->string('action', 60);
            $table->string('target_type', 30)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->jsonb('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['user_id', 'id']);
            $table->index(['action', 'id']);
            $table->index(['target_type', 'target_id', 'id']);
            $table->index('created_at');
        });

        /* ---------- push notifications (browser/PWA web push, mobile app FCM) ---------- */
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 5); // web | fcm
            $table->text('endpoint')->unique(); // web: push URL, fcm: device token
            $table->jsonb('keys')->nullable(); // web: { p256dh, auth }
            $table->string('user_agent', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('user_id');
        });
        DB::statement("ALTER TABLE push_subscriptions ADD CONSTRAINT push_subscriptions_kind_check CHECK (kind IN ('web', 'fcm'))");

        /* ---------- WhatsApp inbox: one conversation per customer number ---------- */
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->string('wa_id', 20)->primary(); // international digits, e.g. 8801712345678
            $table->string('name')->nullable();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('last_message_at')->nullable();
            $table->string('last_preview', 200)->nullable();
            $table->timestampTz('last_inbound_at')->nullable(); // opens the 24-hour window for free-form messages
            $table->integer('unread')->default(0);
            $table->string('call_permission', 20)->nullable(); // no_permission | temporary | permanent
            $table->bigInteger('call_permission_expires')->nullable(); // unix seconds
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('CREATE INDEX wa_conversations_recent_index ON wa_conversations (last_message_at DESC) WHERE last_message_at IS NOT NULL');

        Schema::create('wa_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 20);
            $table->string('direction', 6); // in | out | system
            $table->string('type', 30);
            $table->text('body')->nullable();
            $table->string('media_id')->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->string('wa_message_id')->nullable();
            $table->string('status', 12)->nullable(); // out: sent|delivered|read|failed, in: received
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('crm_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['wa_id', 'id']);
        });
        DB::statement("ALTER TABLE wa_chat_messages ADD CONSTRAINT wa_chat_messages_direction_check CHECK (direction IN ('in', 'out', 'system'))");
        // Meta retries webhooks: the unique id makes a repeated delivery a no-op.
        DB::statement('CREATE UNIQUE INDEX wa_chat_messages_wa_message_id_unique ON wa_chat_messages (wa_message_id) WHERE wa_message_id IS NOT NULL');

        Schema::create('wa_calls', function (Blueprint $table) {
            $table->id();
            $table->string('wa_call_id')->unique();
            $table->string('direction', 3); // in | out
            $table->string('wa_id', 20);
            $table->string('status', 12); // ringing | accepted | completed | missed | rejected | failed | no_answer
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who answered (in) / called (out)
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->integer('duration')->nullable(); // seconds
            $table->text('end_reason')->nullable();
            $table->index(['wa_id', 'id']);
            $table->index('created_at');
        });
        DB::statement("ALTER TABLE wa_calls ADD CONSTRAINT wa_calls_direction_check CHECK (direction IN ('in', 'out'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_calls');
        Schema::dropIfExists('wa_chat_messages');
        Schema::dropIfExists('wa_conversations');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('audit_log');
    }
};
