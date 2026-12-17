<?php

namespace App\Http\Controllers\Notices;

use App\Http\Controllers\Controller;
use App\Models\PartyNotice;
use App\Models\User;
use App\Services\Notices\NoticeService;
use App\Services\WhatsApp\PhoneNumber;
use App\Support\Access\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Notices to send (spec §5.10, S7 §5): what the system wrote to tell a client, supplier or agent,
 * in their language, with a link that opens WhatsApp or email with the words filled in. The person
 * sends it and marks it sent, or cancels it. A notice to a supplier names a supplier: only those
 * who may see suppliers see it; sales limited to their own clients see their clients' only.
 */
class NoticeController extends Controller
{
    public function __construct(private NoticeService $notices) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $show = in_array($request->query('show'), ['sent', 'cancelled'], true) ? $request->query('show') : 'open';
        $query = $this->visibleTo(PartyNotice::query(), $user)->with(['party.contacts', 'sender']);
        $query = match ($show) {
            'sent' => $query->whereNotNull('sent_at')->orderByDesc('sent_at'),
            'cancelled' => $query->whereNotNull('cancelled_at')->orderByDesc('cancelled_at'),
            default => $query->whereNull('sent_at')->whereNull('cancelled_at')->orderBy('id'),
        };

        return view('notices.index', [
            'notices' => $query->paginate(30)->withQueryString(),
            'show' => $show,
            'openCount' => $this->visibleTo(PartyNotice::query(), $user)->whereNull('sent_at')->whereNull('cancelled_at')->count(),
            'links' => fn (PartyNotice $notice) => $this->links($notice),
        ]);
    }

    public function markSent(Request $request, PartyNotice $notice): RedirectResponse
    {
        $this->authorizeNotice($request->user(), $notice);
        $data = $request->validate(['channel' => ['required', Rule::in(PartyNotice::CHANNELS)]]);
        $this->notices->markSent($notice, $data['channel'], $request->user());

        return back()->with('success', __('Marked as sent.'));
    }

    public function cancel(Request $request, PartyNotice $notice): RedirectResponse
    {
        $this->authorizeNotice($request->user(), $notice);
        $this->notices->cancel($notice, $request->user());

        return back()->with('success', __('Notice cancelled.'));
    }

    private function authorizeNotice(User $user, PartyNotice $notice): void
    {
        abort_unless($this->visibleTo(PartyNotice::query()->whereKey($notice->id), $user)->exists(), 404);
        abort_unless($notice->isOpen(), 404);
    }

    private function visibleTo(Builder $query, User $user): Builder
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

    /** @return array{whatsapp: ?string, email: ?string} links that open the party's app with the words filled in */
    private function links(PartyNotice $notice): array
    {
        $contact = $notice->party->contacts->sortByDesc('is_primary')
            ->first(fn ($c) => filled($c->whatsapp) || filled($c->phone) || filled($c->email));
        $words = $notice->words();
        $phone = $contact ? PhoneNumber::normalise($contact->whatsapp ?: $contact->phone) : null;
        $email = $notice->party->contacts->sortByDesc('is_primary')->first(fn ($c) => filled($c->email))?->email;

        return [
            'whatsapp' => $phone ? 'https://wa.me/'.ltrim($phone, '+').'?text='.rawurlencode($words) : null,
            'email' => $email ? 'mailto:'.$email.'?body='.rawurlencode($words) : null,
        ];
    }
}
