<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shipping agent's price for a freight request: inland transport and sea freight apart. Never changed; withdrawn with a reason. */
class FreightQuote extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'inland_amount' => 'decimal:4', 'sea_amount' => 'decimal:4', 'received_on' => 'date', 'valid_until' => 'date',
            'sailing_on' => 'date', 'withdrawn_at' => 'datetime', 'transit_days' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(FreightRequest::class, 'freight_request_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'agent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isWithdrawn(): bool
    {
        return $this->withdrawn_at !== null;
    }
}
