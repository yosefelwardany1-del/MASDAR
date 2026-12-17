<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to a certificate agent for a SABER product certificate (PC), or to a designer for an
 * item's design (spec §5.10, S7 2.4). Addressed to a supplier marked as an agent or a designer, or
 * to a member of staff (Q-T1). Open until done or cancelled, then never changed. Written only by
 * App\Services\Compliance\ServiceRequestService.
 */
class ServiceRequest extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['certificate' => 'SABER product certificate (PC)', 'design' => 'Design'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    public function proformaInvoice(): BelongsTo
    {
        return $this->belongsTo(ProformaInvoice::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /** The kind's label, in English for __(). */
    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'certificate' => 'SABER product certificate (PC)',
            'design' => 'Design',
        };
    }
}
