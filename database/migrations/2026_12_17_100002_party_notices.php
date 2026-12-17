<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7's notices to people outside MASDAR (spec §5.10): the client told its goods arrived or were
 * loaded, a factory asked for a sample, an agent asked for a certificate. The system writes each
 * at the event, as text keys in the party's language; a person sends it (WhatsApp or email) and
 * marks it sent, or cancels it. A notice is never changed otherwise, nor deleted; the dedupe key
 * keeps one notice per event (one expiry notice per certificate and client).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('party_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained('parties');
            $table->string('event', 40);
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->jsonb('body');
            $table->string('locale', 10);
            $table->string('dedupe_key', 191)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users');
            $table->string('channel', 20)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->index(['sent_at', 'cancelled_at']);
            $table->index(['subject_type', 'subject_id']);
        });
        DB::statement("ALTER TABLE party_notices ADD CONSTRAINT party_notices_locale CHECK (locale IN ('ar', 'en', 'zh_CN'))");
        DB::statement("ALTER TABLE party_notices ADD CONSTRAINT party_notices_sent CHECK ((sent_at IS NULL) = (sent_by IS NULL) AND (sent_at IS NULL) = (channel IS NULL) AND (channel IS NULL OR channel IN ('whatsapp', 'email', 'wechat', 'other')))");
        DB::statement('ALTER TABLE party_notices ADD CONSTRAINT party_notices_cancelled CHECK ((cancelled_at IS NULL) = (cancelled_by IS NULL) AND (sent_at IS NULL OR cancelled_at IS NULL))');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION party_notices_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a notice is never deleted; cancel it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.sent_at IS NOT NULL OR OLD.cancelled_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a notice sent or cancelled never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.party_id, NEW.event, NEW.subject_type, NEW.subject_id, NEW.body, NEW.locale, NEW.dedupe_key, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM (OLD.party_id, OLD.event, OLD.subject_type, OLD.subject_id, OLD.body, OLD.locale, OLD.dedupe_key, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'a notice never changes; it is sent or cancelled' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER party_notices_guard BEFORE UPDATE OR DELETE ON party_notices
                FOR EACH ROW EXECUTE FUNCTION party_notices_guard();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('party_notices');
        DB::unprepared('DROP FUNCTION IF EXISTS party_notices_guard()');
    }
};
