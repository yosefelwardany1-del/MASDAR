<?php

namespace App\Services\Notices;

use App\Models\PartyNotice;
use App\Models\User;
use App\Support\Access\Visibility;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which messages to parties a user sees (S7, spec §5.10): supplier notices only for those who see
 * suppliers; a salesperson limited to own clients sees their clients' and the agents'. Read-only.
 */
class NoticeQueries
{
    public function visibleTo(Builder $query, User $user): Builder
    {
        $seesSuppliers = Visibility::canSeeSupplierPrices($user);
        $ownOnly = Visibility::ownClientsOnly($user);

        return $query->whereHas('party', function (Builder $party) use ($seesSuppliers, $ownOnly, $user) {
            if (! $seesSuppliers) {
                $party->where('is_supplier', false);
            }
            if ($ownOnly) {
                $party->where(fn (Builder $q) => $q->where('is_client', false)->orWhere('account_manager_id', $user->id));
            }
        });
    }

    /** Messages written and not yet sent or cancelled, that $user sees. */
    public function openCount(User $user): int
    {
        return $this->visibleTo(PartyNotice::query(), $user)->whereNull('sent_at')->whereNull('cancelled_at')->count();
    }
}
