<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Substring search on name/phone/address/type (ILIKE '%x%') uses trigram GIN indexes.
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        /* ---------- businesses (filled by the Google Maps collector or added by hand) ---------- */
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->string('business_type')->default('');
            $table->string('district')->default('');
            $table->string('thana')->default('');
            $table->string('name');
            $table->string('phone', 40);
            $table->text('address')->default('');
            $table->text('map_url')->unique(); // "manual:<uuid>" for businesses added without a map link
            $table->boolean('active')->default(true); // never deleted, only deactivated
            $table->boolean('no_whatsapp')->default(false);
            $table->timestampTz('last_activity')->nullable(); // newest message/note, kept by triggers below
            $table->timestampsTz();
        });
        // Digits only, and the last 10 digits: "01712-345678" and "8801712345678" share phone_tail.
        // Generated columns, so the Node collector worker does not need to fill them.
        DB::statement("ALTER TABLE businesses ADD COLUMN phone_digits text GENERATED ALWAYS AS (regexp_replace(phone, '[^0-9]', '', 'g')) STORED");
        DB::statement("ALTER TABLE businesses ADD COLUMN phone_tail text GENERATED ALWAYS AS (right(regexp_replace(phone, '[^0-9]', '', 'g'), 10)) STORED");
        DB::statement('CREATE INDEX businesses_phone_tail_index ON businesses (phone_tail)');
        DB::statement('CREATE INDEX businesses_active_id_index ON businesses (active, id)');
        DB::statement('CREATE INDEX businesses_active_district_thana_index ON businesses (active, district, thana, id)');
        DB::statement('CREATE INDEX businesses_active_type_index ON businesses (active, business_type, id)');
        DB::statement('CREATE INDEX businesses_type_index ON businesses (business_type)');
        DB::statement('CREATE INDEX businesses_recent_index ON businesses (last_activity DESC, id DESC) WHERE last_activity IS NOT NULL');
        foreach (['name', 'phone', 'address', 'business_type'] as $col) {
            DB::statement("CREATE INDEX businesses_{$col}_trgm ON businesses USING gin ({$col} gin_trgm_ops)");
        }

        /* ---------- message templates + key/value settings ---------- */
        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->string('title', 100);
            $table->text('body');
            $table->timestampsTz();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value');
        });

        /* ---------- CRM: message log + contact notes ---------- */
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 10);
            $table->text('body');
            $table->string('status', 10)->default('draft');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_message_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
            $table->index(['business_id', 'status']);
        });
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_check CHECK (channel IN ('whatsapp', 'sms'))");
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_status_check CHECK (status IN ('draft', 'sent'))");
        DB::statement('CREATE INDEX messages_wa_message_id_index ON messages (wa_message_id) WHERE wa_message_id IS NOT NULL');

        Schema::create('contact_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20)->default('note');
            $table->text('note');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('business_id');
        });

        // businesses.last_activity = newest message/note time, so the CRM list reads it from an index.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION refresh_business_activity(bid bigint) RETURNS void LANGUAGE sql AS $$
              UPDATE businesses SET last_activity = (
                SELECT max(ts) FROM (
                  SELECT max(coalesce(sent_at, created_at)) AS ts FROM messages WHERE business_id = bid
                  UNION ALL SELECT max(created_at) FROM contact_notes WHERE business_id = bid
                ) t
              ) WHERE id = bid;
            $$;

            CREATE OR REPLACE FUNCTION business_activity_trigger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              -- AFTER trigger: the row change is already visible, so recomputing from the tables is correct.
              IF TG_OP <> 'INSERT' THEN PERFORM refresh_business_activity(OLD.business_id); END IF;
              IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND NEW.business_id <> OLD.business_id) THEN
                PERFORM refresh_business_activity(NEW.business_id);
              END IF;
              RETURN NULL;
            END $$;

            CREATE TRIGGER messages_activity AFTER INSERT OR UPDATE OR DELETE ON messages
              FOR EACH ROW EXECUTE FUNCTION business_activity_trigger();
            CREATE TRIGGER contact_notes_activity AFTER INSERT OR UPDATE OR DELETE ON contact_notes
              FOR EACH ROW EXECUTE FUNCTION business_activity_trigger();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
        Schema::dropIfExists('messages');
        DB::unprepared('DROP FUNCTION IF EXISTS business_activity_trigger(); DROP FUNCTION IF EXISTS refresh_business_activity(bigint);');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('templates');
        Schema::dropIfExists('businesses');
    }
};
