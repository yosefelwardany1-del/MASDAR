<?php

namespace App\Services\Compliance;

use App\Models\Party;
use App\Models\PiLine;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\Notices\NoticeService;
use App\Services\Notifications\NotificationService;
use App\Support\Audit\AuditTrail;
use App\Support\Text;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of service_requests (spec §5.10, S7 2.4): a SABER product certificate (PC)
 * asked for from a certificate agent, or a design from a designer, for an item and the factory
 * that makes it, usually from a PI being confirmed. The agent or designer is a supplier marked as
 * one, told by a notice in their language, or a member of staff, told in the app (Q-T1). A
 * request is done (recording the PC closes it) or cancelled, then never changes.
 */
class ServiceRequestService
{
    public function __construct(private NoticeService $notices, private NotificationService $notifications) {}

    /**
     * @param  array{kind: string, product_id: int, supplier_id?: int|null, pi_line_id?: int|null, party_id?: int|null, assigned_to?: int|null, note?: string|null}  $data
     */
    public function open(array $data, User $by): ServiceRequest
    {
        $product = Product::query()->findOrFail($data['product_id']);
        $line = filled($data['pi_line_id'] ?? null) ? PiLine::query()->with('proformaInvoice')->findOrFail($data['pi_line_id']) : null;
        $supplierId = $data['supplier_id'] ?? $line?->supplier_id;
        $party = filled($data['party_id'] ?? null) ? Party::query()->findOrFail($data['party_id']) : null;
        $assignee = filled($data['assigned_to'] ?? null) ? User::query()->findOrFail($data['assigned_to']) : null;
        $kind = $data['kind'];

        if ($party === null && $assignee === null) {
            throw ValidationException::withMessages(['recipient' => __('Choose who the request goes to.')]);
        }
        if ($party && ! ($kind === 'certificate' ? $party->is_certificate_agent : $party->is_designer)) {
            throw ValidationException::withMessages(['recipient' => $kind === 'certificate'
                ? __(':name is not marked as a certificate agent.', ['name' => $party->name])
                : __(':name is not marked as a designer.', ['name' => $party->name])]);
        }

        try {
            return DB::transaction(function () use ($kind, $product, $line, $supplierId, $party, $assignee, $data, $by) {
                $request = ServiceRequest::create([
                    'kind' => $kind,
                    'product_id' => $product->id,
                    'supplier_id' => $supplierId,
                    'proforma_invoice_id' => $line?->proforma_invoice_id,
                    'pi_line_id' => $line?->id,
                    'party_id' => $party?->id,
                    'assigned_to' => $assignee?->id,
                    'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                    'created_by' => $by->id,
                ]);
                AuditTrail::record('created', $request, [], $request->only(['kind', 'product_id', 'supplier_id', 'proforma_invoice_id', 'party_id', 'assigned_to']));

                $factory = $supplierId ? Party::query()->find($supplierId) : null;
                if ($party) {
                    $locale = NoticeService::localeFor($party);
                    $this->notices->notify($party, $kind === 'certificate' ? 'certificate_request' : 'design_request',
                        $this->words($request, $product, $factory, $locale), $request, 'service_request:'.$request->id, $by);
                } else {
                    $this->notifications->send($assignee, $kind === 'certificate' ? Text::of('A certificate to get') : Text::of('A design to prepare'),
                        $this->words($request, $product, $factory, $assignee->locale ?? 'en'),
                        ['category' => 'compliance', 'icon' => $kind === 'certificate' ? 'patch-check' : 'palette', 'url' => route('products.show', $product).'#requests']);
                }

                return $request;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? '') === '23505') {
                throw ValidationException::withMessages(['recipient' => __('A request for this item and factory is already open. Close it before asking again.')]);
            }
            throw $e;
        }
    }

    /** Close an open request: done (with what came of it) or cancelled. */
    public function close(ServiceRequest $request, string $outcome, ?string $note, User $by): ServiceRequest
    {
        if (! in_array($outcome, ['done', 'cancelled'], true)) {
            throw ValidationException::withMessages(['outcome' => __('Choose done or cancelled.')]);
        }

        return DB::transaction(function () use ($request, $outcome, $note, $by) {
            $request = ServiceRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isOpen()) {
                throw ValidationException::withMessages(['outcome' => __('This request is already closed.')]);
            }
            $request->update(['outcome' => $outcome, 'outcome_note' => filled($note) ? trim($note) : null, 'closed_at' => now(), 'closed_by' => $by->id]);
            AuditTrail::record($outcome === 'done' ? 'done' : 'cancelled', $request, ['outcome' => null], ['outcome' => $outcome, 'outcome_note' => $request->outcome_note]);

            return $request;
        });
    }

    /**
     * A PC has been recorded for $product (and the factory, or any factory): the open certificate
     * requests it answers are done. Called by CertificateService inside its transaction.
     */
    public function certificateRecorded(Product $product, ?int $supplierId, string $number, User $by): void
    {
        $open = ServiceRequest::query()->where('kind', 'certificate')->where('product_id', $product->id)->whereNull('closed_at')
            ->when($supplierId !== null, fn ($q) => $q->where(fn ($w) => $w->where('supplier_id', $supplierId)->orWhereNull('supplier_id')))
            ->get();
        foreach ($open as $request) {
            // The certificate's number is the same in every language.
            $this->close($request, 'done', 'PC '.$number, $by);
        }
    }

    /** What the request says, in the reader's language (an agent's or designer's own, else staff's). */
    private function words(ServiceRequest $request, Product $product, ?Party $factory, string $locale): Text
    {
        $item = trim($product->code.' '.($locale === 'zh_CN' && filled($product->name_local) ? $product->name_local : $product->name));
        $pi = $request->proforma_invoice_id ? ProformaInvoice::query()->find($request->proforma_invoice_id)?->reference() : null;
        $parts = [match (true) {
            $request->kind === 'certificate' && $factory !== null => Text::of('Please issue a SABER product certificate (PC) for :item, made by :factory.', ['item' => $item, 'factory' => $factory->name_local ?: $factory->name]),
            $request->kind === 'certificate' => Text::of('Please issue a SABER product certificate (PC) for :item.', ['item' => $item]),
            default => Text::of('Please prepare the design for :item.', ['item' => $item]),
        }];
        if ($pi) {
            $parts[] = Text::of('Order: :reference.', ['reference' => $pi]);
        }
        if ($request->note) {
            $parts[] = Text::plain($request->note);
        }

        return Text::join($parts);
    }
}
