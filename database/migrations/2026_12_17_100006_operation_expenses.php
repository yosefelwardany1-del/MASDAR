<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.6 and 3.3 (spec §5.10): money spent at a receipt in the warehouse or at a loading —
 * delivery, packing, labels, labour — with who paid it. Paid by the supplier, it is owed to the
 * supplier (posted to their account from the accounting queue); paid by the office, it is a
 * payment out of a money account, with its proof. Append-only: a mistake is voided with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('stage', 10);
            $table->foreignId('supplier_order_id')->nullable()->constrained('supplier_orders');
            $table->foreignId('container_id')->nullable()->constrained('containers');
            $table->string('kind', 30);
            $table->string('description', 255)->nullable();
            $table->date('incurred_on');
            $table->decimal('amount', 18, 4);
            $table->string('currency', 3);
            $table->string('paid_by', 10);
            $table->foreignId('supplier_id')->nullable()->constrained('parties');
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->index(['supplier_order_id']);
            $table->index(['container_id']);
        });
        DB::statement("ALTER TABLE operation_expenses ADD CONSTRAINT operation_expenses_stage_check CHECK (
            (stage = 'receipt' AND supplier_order_id IS NOT NULL) OR (stage = 'loading' AND container_id IS NOT NULL))");
        DB::statement("ALTER TABLE operation_expenses ADD CONSTRAINT operation_expenses_paid_by_check CHECK (
            (paid_by = 'supplier' AND supplier_id IS NOT NULL AND payment_id IS NULL) OR (paid_by = 'office' AND payment_id IS NOT NULL))");
        DB::statement('ALTER TABLE operation_expenses ADD CONSTRAINT operation_expenses_amount_check CHECK (amount > 0 AND amount = ROUND(amount, 2))');
        DB::statement('ALTER TABLE operation_expenses ADD CONSTRAINT operation_expenses_void_check CHECK (
            (voided_at IS NULL AND voided_by IS NULL AND void_reason IS NULL) OR (voided_at IS NOT NULL AND voided_by IS NOT NULL AND void_reason IS NOT NULL))');

        // Never deleted; only voided, once, and nothing else changes. An office-paid expense is its
        // payment: same currency and amount, money out. A posted one is voided only once its entry is reversed.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION operation_expenses_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE p RECORD;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'an expense is never deleted; void it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.payment_id IS NOT NULL THEN
                        SELECT direction, currency, amount INTO p FROM payments WHERE id = NEW.payment_id;
                        IF p.direction <> 'out' OR p.currency <> NEW.currency OR p.amount <> NEW.amount THEN
                            RAISE EXCEPTION 'an expense paid by the office is its payment out, in its currency and amount' USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a voided expense never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.stage, NEW.supplier_order_id, NEW.container_id, NEW.kind, NEW.description, NEW.incurred_on, NEW.amount, NEW.currency,
                    NEW.paid_by, NEW.supplier_id, NEW.payment_id, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM (OLD.stage, OLD.supplier_order_id, OLD.container_id, OLD.kind, OLD.description, OLD.incurred_on, OLD.amount, OLD.currency,
                    OLD.paid_by, OLD.supplier_id, OLD.payment_id, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'an expense never changes; void it and record it again' USING ERRCODE = 'restrict_violation';
                END IF;
                IF EXISTS (SELECT 1 FROM journal_entries e WHERE e.source_type = 'operation_expense' AND e.source_id = OLD.id AND e.reverses_entry_id IS NULL
                           AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.reverses_entry_id = e.id)) THEN
                    RAISE EXCEPTION 'reverse the expense''s journal entry before voiding it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.payment_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payments r WHERE r.reverses_payment_id = OLD.payment_id) THEN
                    RAISE EXCEPTION 'reverse the expense''s payment before voiding it' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER operation_expenses_guard BEFORE INSERT OR UPDATE OR DELETE ON operation_expenses
                FOR EACH ROW EXECUTE FUNCTION operation_expenses_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_expenses');
        DB::unprepared('DROP FUNCTION IF EXISTS operation_expenses_guard()');
    }
};
