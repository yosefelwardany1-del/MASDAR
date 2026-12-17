<?php

namespace App\Http\Controllers\Products;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ProformaInvoices\ScopesToVisibleClients;
use App\Models\Party;
use App\Models\PiLine;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\Compliance\ServiceRequestService;
use App\Support\Access\Visibility;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Requests to a certificate agent or a designer (spec §5.10, S7 2.4), from an item's page or a
 * PI's lines. Whoever edits items or PIs may ask and close; the agents and designers are
 * suppliers, so only someone who sees suppliers may pick one, and anyone may pick staff.
 */
class ServiceRequestController extends Controller
{
    use ScopesToVisibleClients;

    public function __construct(private ServiceRequestService $service) {}

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(self::mayRequest($user), 403);
        $data = $request->validateWithBag('request', [
            'kind' => ['required', Rule::in(array_keys(ServiceRequest::KINDS))],
            'product_id' => ['required_without:pi_line_id', 'nullable', 'integer', Rule::exists('products', 'id')],
            'pi_line_id' => ['nullable', 'integer', Rule::exists('pi_lines', 'id')],
            'recipient' => ['required', 'string', 'regex:/^(party|user):\d+$/'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['recipient.required' => __('Choose who the request goes to.')]);

        $line = filled($data['pi_line_id'] ?? null) ? PiLine::query()->with('proformaInvoice.client')->findOrFail($data['pi_line_id']) : null;
        if ($line) {
            $this->abortUnlessVisible($user, $line->proformaInvoice);
        }
        [$type, $id] = explode(':', $data['recipient']);
        $allowed = self::recipients($user, $data['kind'])->pluck('value')->all();
        if (! in_array($data['recipient'], $allowed, true)) {
            return back()->withInput()->withErrors(['recipient' => __('Choose who the request goes to.')], 'request');
        }

        try {
            $this->service->open([
                'kind' => $data['kind'],
                'product_id' => $line?->product_id ?? (int) $data['product_id'],
                'pi_line_id' => $line?->id,
                'party_id' => $type === 'party' ? (int) $id : null,
                'assigned_to' => $type === 'user' ? (int) $id : null,
                'note' => $data['note'] ?? null,
            ], $user);
        } catch (ValidationException $e) {
            // Said next to the request form's fields, which read the "request" bag.
            throw $e->errorBag('request');
        }

        $back = $line ? route('proforma-invoices.show', $line->proforma_invoice_id) : route('products.show', (int) $data['product_id']);

        return redirect($back.'#requests')->with('success', $type === 'party'
            ? __('Request made. Its message is waiting on Notices to send.')
            : __('Request made and sent to :name.', ['name' => User::query()->find($id)?->name]));
    }

    public function close(Request $request, ServiceRequest $serviceRequest)
    {
        $user = $request->user();
        abort_unless(self::mayRequest($user), 403);
        $data = $request->validateWithBag('close_'.$serviceRequest->id, [
            'outcome' => ['required', Rule::in(['done', 'cancelled'])],
            'outcome_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->service->close($serviceRequest, $data['outcome'], $data['outcome_note'] ?? null, $user);

        return back()->withFragment('requests')->with('success', $data['outcome'] === 'done' ? __('Request marked done.') : __('Request cancelled.'));
    }

    public static function mayRequest(User $user): bool
    {
        return $user->can('products.edit') || $user->can('proforma_invoices.edit');
    }

    /**
     * Who a request of $kind may go to, as select options: the suppliers marked as agents or
     * designers (for someone who sees suppliers), then active staff.
     *
     * @return Collection<int, array{value: string, label: string, group: string, agent: bool, designer: bool}>
     */
    public static function recipients(User $user, ?string $kind = null): Collection
    {
        $parties = Visibility::canSeeSupplierPrices($user)
            ? Party::query()->where('active', true)
                ->where(fn ($q) => $q->when($kind !== 'design', fn ($w) => $w->orWhere('is_certificate_agent', true))
                    ->when($kind !== 'certificate', fn ($w) => $w->orWhere('is_designer', true)))
                ->orderBy('name')->get(['id', 'name', 'is_certificate_agent', 'is_designer'])
                ->map(fn (Party $p) => ['value' => 'party:'.$p->id, 'label' => $p->name, 'group' => 'outside',
                    'agent' => $p->is_certificate_agent, 'designer' => $p->is_designer])
            : collect();
        $staff = User::query()->where('status', 'active')->whereNull('party_id')->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['value' => 'user:'.$u->id, 'label' => $u->name, 'group' => 'staff', 'agent' => true, 'designer' => true]);

        return $parties->concat($staff)->values();
    }
}
