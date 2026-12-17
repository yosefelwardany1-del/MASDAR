<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One option sent to the client in a round of freight offers (A, B, C …), kept as it was sent. */
class FreightOffer extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price' => 'decimal:4', 'round' => 'integer'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(FreightRequest::class, 'freight_request_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(FreightQuote::class, 'freight_quote_id');
    }
}
