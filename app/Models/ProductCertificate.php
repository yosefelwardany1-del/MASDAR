<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A SABER product certificate (PC) for an item made by a factory (spec §5.10, S7 2.2): its number,
 * issuer and dates, its scan attached. Never changed: a renewal is a new row and the newest
 * one not voided is current. Written only by App\Services\Compliance\CertificateService.
 */
class ProductCertificate extends Model
{
    use HasAttachments;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'expires_on' => 'date', 'voided_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachmentModule(): string
    {
        return 'products';
    }

    /** Valid on $date (today when null): not voided, not past its expiry. */
    public function isValidOn(?string $date = null): bool
    {
        return $this->voided_at === null && $this->expires_on->toDateString() >= ($date ?? today()->toDateString());
    }
}
