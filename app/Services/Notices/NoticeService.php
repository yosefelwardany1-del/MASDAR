<?php

namespace App\Services\Notices;

use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\User;
use App\Support\Audit\AuditTrail;
use App\Support\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of party notices (spec §5.10, S7 §5): what MASDAR tells a client, supplier,
 * shipping agent, certificate agent or designer. The system writes a notice at the event, in the
 * party's language; a person sends it on WhatsApp, email or WeChat and marks it sent, or cancels
 * it. A dedupe key keeps one notice per event; asking again returns the one already written.
 */
class NoticeService
{
    /** The language a party reads: its own when set; clients Arabic, suppliers and agents Chinese (S7 7). */
    public static function localeFor(Party $party): string
    {
        if (in_array($party->language, ['ar', 'en', 'zh_CN'], true)) {
            return $party->language;
        }
        if ($party->is_client) {
            return 'ar';
        }

        return ($party->is_supplier || $party->is_shipping) ? 'zh_CN' : 'en';
    }

    public function notify(Party $party, string $event, Text $body, ?Model $subject = null, ?string $dedupeKey = null, ?User $by = null): PartyNotice
    {
        return DB::transaction(function () use ($party, $event, $body, $subject, $dedupeKey, $by) {
            if ($dedupeKey !== null && ($existing = PartyNotice::query()->where('dedupe_key', $dedupeKey)->first())) {
                return $existing;
            }
            $notice = PartyNotice::create([
                'party_id' => $party->id,
                'event' => $event,
                'subject_type' => $subject ? $subject->getMorphClass() : null,
                'subject_id' => $subject?->getKey(),
                'body' => $body->jsonSerialize(),
                'locale' => self::localeFor($party),
                'dedupe_key' => $dedupeKey,
                'created_by' => $by?->id,
            ]);
            AuditTrail::record('created', $notice, [], $notice->only(['party_id', 'event', 'subject_type', 'subject_id', 'locale']));

            return $notice;
        });
    }

    public function markSent(PartyNotice $notice, string $channel, User $by): PartyNotice
    {
        return DB::transaction(function () use ($notice, $channel, $by) {
            $notice->update(['sent_at' => now(), 'sent_by' => $by->id, 'channel' => $channel]);
            AuditTrail::record('sent', $notice, [], ['channel' => $channel]);

            return $notice;
        });
    }

    public function cancel(PartyNotice $notice, User $by): PartyNotice
    {
        return DB::transaction(function () use ($notice, $by) {
            $notice->update(['cancelled_at' => now(), 'cancelled_by' => $by->id]);
            AuditTrail::record('cancelled', $notice);

            return $notice;
        });
    }
}
