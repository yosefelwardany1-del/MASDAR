<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shipping agent's freight bill for one container (spec §5.10, S7 2.12): inland and sea freight,
 * each in its own currency, the document attached. One live bill per container; never changed,
 * voided once with a reason after its entry is reversed. Written only by
 * App\Services\Shipping\FreightBillService; posted by PostingService::postFreightBill.
 */
class ContainerFreightBill extends Model
{
    use HasAttachments;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['bill_date' => 'date', 'voided_at' => 'datetime'];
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

    /** The document follows its container: the containers screen and the containers the user may open. */
    public function attachmentAllows(User $user, string $level): bool
    {
        return $this->container->attachmentAllows($user, $level);
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** @return list<array{part: string, amount: string, currency: string}> the parts billed, inland first */
    public function parts(): array
    {
        $parts = [];
        foreach (['inland', 'sea'] as $part) {
            if ($this->{$part.'_amount'} !== null) {
                $parts[] = ['part' => $part, 'amount' => (string) $this->{$part.'_amount'}, 'currency' => (string) $this->{$part.'_currency'}];
            }
        }

        return $parts;
    }
}
