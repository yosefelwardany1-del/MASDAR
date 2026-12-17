<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A PI has a type — EXW, FOB or CIF to start (S5 1.3, the 2026-11-23 meeting) — from the editable
 * list `pi_type`, and the place the price term names ("FOB Ningbo"). A PI is issued with a type, and
 * an issued PI's type never changes (a revision does that), as the rest of its header.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->string('pi_type', 20)->nullable();
            $table->string('pi_type_place', 120)->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION proforma_invoices_type_rules() RETURNS trigger AS $$
            BEGIN
                IF OLD.status <> 'draft' AND (NEW.pi_type, NEW.pi_type_place) IS DISTINCT FROM (OLD.pi_type, OLD.pi_type_place) THEN
                    RAISE EXCEPTION 'an issued PI never changes; make a new revision' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status = 'draft' AND NEW.status = 'issued'
                   AND (NEW.pi_type IS NULL OR NOT EXISTS (SELECT 1 FROM lookups WHERE list = 'pi_type' AND code = NEW.pi_type)) THEN
                    RAISE EXCEPTION 'a PI is issued with its type' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER proforma_invoices_type_rules BEFORE UPDATE ON proforma_invoices
                FOR EACH ROW EXECUTE FUNCTION proforma_invoices_type_rules();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS proforma_invoices_type_rules() CASCADE;');
        Schema::table('proforma_invoices', fn (Blueprint $table) => $table->dropColumn(['pi_type', 'pi_type_place']));
    }
};
