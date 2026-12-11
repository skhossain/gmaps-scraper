<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Indexes for the inbox: trigram for the search (ILIKE '%word%') on message text and chat names, and for the staff / date range filters. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE INDEX IF NOT EXISTS wa_chat_messages_body_trgm ON wa_chat_messages USING gin (body gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS wa_conversations_name_trgm ON wa_conversations USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS wa_chat_messages_user_created_index ON wa_chat_messages (user_id, created_at) WHERE user_id IS NOT NULL'); // the inbox "sent by" filter
        DB::statement('CREATE INDEX IF NOT EXISTS wa_chat_messages_created_at_index ON wa_chat_messages (created_at)'); // the inbox date range filter
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS wa_chat_messages_body_trgm');
        DB::statement('DROP INDEX IF EXISTS wa_conversations_name_trgm');
        DB::statement('DROP INDEX IF EXISTS wa_chat_messages_user_created_index');
        DB::statement('DROP INDEX IF EXISTS wa_chat_messages_created_at_index');
    }
};
