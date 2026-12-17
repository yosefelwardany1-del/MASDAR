<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money spent at a receipt in the warehouse or at a loading (spec §5.10, S7 2.6 and 3.3), with
 * who paid it: the supplier (owed to them, posted to their account) or the office (a payment out,
 * with its proof). Written only by App\Services\Operations\OperationExpenseService; append-only,
 * a mistake is voided with a reason.
 */
class OperationExpense extends Model
{
    public const UPDATED_AT = null;

    public const STAGES = ['receipt' => 'At receipt', 'loading' => 'At loading'];

    public const PAID_BY = ['supplier' => 'The supplier', 'office' => 'The office'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['incurred_on' => 'date', 'amount' => 'decimal:4', 'created_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    public function supplierOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierOrder::class);
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isVoid(): bool
    {
        return $this->voided_at !== null;
    }

    public function kindLabel(): string
    {
        return Lookup::label('operation_expense', $this->kind);
    }

    public function paidByLabel(): string
    {
        return __(self::PAID_BY[$this->paid_by] ?? $this->paid_by);
    }
}
