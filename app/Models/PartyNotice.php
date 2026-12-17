<?php

namespace App\Models;

use App\Support\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What MASDAR tells a client, supplier, shipping agent, certificate agent or designer (spec §5.10,
 * S7 §5): written by the system at the event, in the party's language, then sent by a person or
 * cancelled. Written only by App\Services\Notices\NoticeService.
 */
class PartyNotice extends Model
{
    public const UPDATED_AT = null;

    public const CHANNELS = ['whatsapp', 'email', 'wechat', 'other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['body' => 'array', 'sent_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** The words, in the party's language (the notice goes to them, not to the reader). */
    public function words(): string
    {
        return Text::fromArray($this->body)->render($this->locale);
    }

    /** What the notice is about, in the reader's words (each event its own literal key). */
    public static function eventLabel(string $event): string
    {
        return match ($event) {
            'pc_expiring' => __('Certificate expiring'),
            'certificate_request' => __('Certificate requested'),
            'design_request' => __('Design requested'),
            'sample_request' => __('Sample requested'),
            'sample_rejected' => __('Sample rejected'),
            'marks_request' => __('Packing photos and shipping marks requested'),
            'goods_received' => __('Goods received'),
            'goods_loaded' => __('Goods loaded'),
            'freight_request' => __('Freight prices requested'),
            'freight_offers' => __('Freight offers'),
            'sc_request' => __('SC requested'),
            'payment' => __('Payment'),
            default => $event,
        };
    }

    public function isOpen(): bool
    {
        return $this->sent_at === null && $this->cancelled_at === null;
    }
}
