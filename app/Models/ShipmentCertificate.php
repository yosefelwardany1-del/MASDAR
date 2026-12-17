<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A container's SABER shipment certificate (SC, spec §5.10, S7 2.11): its number and date, its
 * scan attached. One live per container; never changed, voided once with a reason. Written only
 * by App\Services\Shipping\ShipmentCertificateService.
 */
class ShipmentCertificate extends Model
{
    use HasAttachments;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'voided_at' => 'datetime'];
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'agent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function attachmentModule(): string
    {
        return 'containers';
    }

    /** The scan follows its container: the containers screen and the containers the user may open. */
    public function attachmentAllows(User $user, string $level): bool
    {
        return $this->container->attachmentAllows($user, $level);
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
