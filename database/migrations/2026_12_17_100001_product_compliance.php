<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 (spec §5.10) item data: whether an item needs a SABER product certificate (PC), a sample
 * before or after production, a design, and the supplier's packing photos and shipping marks;
 * the PC itself (number, issuer, dates, the factory it was issued for), kept append-only; and a
 * kind on attachments, so a gate can ask for a particular document (shipping marks, a proof of
 * payment, the freight document). Notices to parties (clients, suppliers, agents) are kept in
 * the party's language: the client's, supplier's or agent's language is on the party.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('needs_pc')->default(false);
            $table->boolean('sample_before')->default(false);
            $table->boolean('sample_after')->default(false);
            $table->boolean('needs_design')->default(false);
            $table->boolean('needs_marks')->default(false);
        });

        Schema::create('product_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('supplier_id')->nullable()->constrained('parties');
            $table->string('number', 100);
            $table->string('issuer', 255)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->string('void_reason', 500)->nullable();
            $table->index(['product_id', 'supplier_id']);
        });
        DB::statement('ALTER TABLE product_certificates ADD CONSTRAINT product_certificates_dates CHECK (issued_on IS NULL OR issued_on <= expires_on)');
        DB::statement("ALTER TABLE product_certificates ADD CONSTRAINT product_certificates_number CHECK (btrim(number) <> '')");
        DB::statement('ALTER TABLE product_certificates ADD CONSTRAINT product_certificates_void CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL OR void_reason IS NOT NULL))');

        // A certificate is never changed or deleted: a renewal or a correction is a new row, and
        // a certificate entered by mistake is voided once, with a reason.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION product_certificates_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a product certificate is never deleted; void it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a voided certificate never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.voided_at IS NULL
                   OR (NEW.product_id, NEW.supplier_id, NEW.number, NEW.issuer, NEW.issued_on, NEW.expires_on, NEW.note, NEW.created_by, NEW.created_at)
                      IS DISTINCT FROM (OLD.product_id, OLD.supplier_id, OLD.number, OLD.issuer, OLD.issued_on, OLD.expires_on, OLD.note, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'a product certificate never changes; enter the new one, or void this one' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER product_certificates_guard BEFORE UPDATE OR DELETE ON product_certificates
                FOR EACH ROW EXECUTE FUNCTION product_certificates_guard();
        SQL);

        Schema::table('attachments', function (Blueprint $table) {
            $table->string('kind', 40)->nullable();
            $table->index(['attachable_type', 'attachable_id', 'kind']);
        });

        Schema::table('parties', function (Blueprint $table) {
            $table->string('language', 10)->nullable();
        });
        DB::statement("ALTER TABLE parties ADD CONSTRAINT parties_language CHECK (language IS NULL OR language IN ('ar', 'en', 'zh_CN'))");

        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('pc_warning_days')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('pc_warning_days'));
        DB::statement('ALTER TABLE parties DROP CONSTRAINT parties_language');
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn('language'));
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex(['attachable_type', 'attachable_id', 'kind']);
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('product_certificates');
        DB::unprepared('DROP FUNCTION IF EXISTS product_certificates_guard()');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['needs_pc', 'sample_before', 'sample_after', 'needs_design', 'needs_marks']);
        });
    }
};
