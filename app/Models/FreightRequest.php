<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Freight prices asked of shipping agents for a client's goods (S7 2.8): open → offered (a round of
 * offers went to the client) → confirmed (the client chose one) or cancelled. Written only by
 * App\Services\Shipping\FreightService.
 */
class FreightRequest extends Model
{
    public const STATUSES = ['open', 'offered', 'confirmed', 'cancelled'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ready_on' => 'date', 'confirmed_on' => 'date', 'decided_at' => 'datetime', 'cbm' => 'decimal:4', 'kg' => 'decimal:4', 'containers' => 'integer'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'client_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(FreightQuote::class)->orderBy('id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(FreightOffer::class)->orderBy('round')->orderBy('label');
    }

    public function chosenOffer(): BelongsTo
    {
        return $this->belongsTo(FreightOffer::class, 'chosen_offer_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isDecided(): bool
    {
        return in_array($this->status, ['confirmed', 'cancelled'], true);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'open' => __('Asking agents'),
            'offered' => __('Offered to the client'),
            'confirmed' => __('Confirmed by the client'),
            'cancelled' => __('Cancelled'),
            default => $status,
        };
    }

    public static function statusTone(string $status): string
    {
        return match ($status) {
            'open' => 'info',
            'offered' => 'warning',
            'confirmed' => 'success',
            default => 'neutral',
        };
    }
}
