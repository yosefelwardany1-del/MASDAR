<?php

namespace App\Services\Shipping;

use App\Models\Container;
use App\Models\ContainerFreightBill;
use App\Models\FreightRequest;
use App\Models\Lookup;
use App\Models\Party;
use App\Models\User;
use App\Services\Attachments\AttachmentService;
use App\Services\Notifications\NotificationService;
use App\Support\Audit\AuditTrail;
use App\Support\Database\Refusal;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of container_freight_bills (S7 2.12, spec
 * §5.10). The agent's freight bill is recorded with its document — inland and sea freight, each in
 * its own currency — and the people who invoice the client are told the container can be
 * invoiced. Accounting posts it to the agent's statement from the posting queue. Every method needs
 * containers.edit.
 */
class FreightBillService
{
    public function __construct(
        private AttachmentService $attachments,
        private NotificationService $notifications,
        private ShippingQueries $queries,
    ) {}

    /**
     * @param  array{agent_id: int, bill_no?: ?string, bill_date: string, inland_amount?: ?string, inland_currency?: ?string, sea_amount?: ?string, sea_currency?: ?string, note?: ?string}  $data
     */
    public function record(Container $container, array $data, User $by, ?UploadedFile $document = null): ContainerFreightBill
    {
        $this->authorize($by, $container);
        $agent = Party::query()->find($data['agent_id'] ?? 0);
        if (! $agent?->is_shipping) {
            throw ValidationException::withMessages(['agent_id' => __('Choose the shipping agent who sent the bill.')]);
        }
        if (CarbonImmutable::parse($data['bill_date'])->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['bill_date' => __('The bill date cannot be in the future.')]);
        }
        $values = ['container_id' => $container->id, 'agent_id' => $agent->id, 'bill_date' => $data['bill_date'],
            'bill_no' => filled($data['bill_no'] ?? null) ? trim($data['bill_no']) : null,
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null, 'created_by' => $by->id];
        $currencies = array_keys(Lookup::options('currency'));
        foreach (['inland', 'sea'] as $part) {
            $amount = $data[$part.'_amount'] ?? null;
            if (blank($amount)) {
                continue;
            }
            if (! preg_match('/^\d{1,14}(\.\d{1,2})?$/', (string) $amount) || bccomp((string) $amount, '0', 2) <= 0) {
                throw ValidationException::withMessages([$part.'_amount' => __('Enter an amount greater than zero, to the cent.')]);
            }
            $currency = (string) ($data[$part.'_currency'] ?? '');
            if (! in_array($currency, $currencies, true)) {
                throw ValidationException::withMessages([$part.'_currency' => __('Choose the currency of this amount.')]);
            }
            $values[$part.'_amount'] = (string) $amount;
            $values[$part.'_currency'] = $currency;
        }
        if (! isset($values['inland_amount']) && ! isset($values['sea_amount'])) {
            throw ValidationException::withMessages(['sea_amount' => __('Enter the inland freight, the sea freight or both.')]);
        }
        if (ContainerFreightBill::query()->where('container_id', $container->id)->whereNull('voided_at')->exists()) {
            throw ValidationException::withMessages(['agent_id' => __('This container already has its freight bill. Void it first to record another.')]);
        }
        if (! $document) {
            throw ValidationException::withMessages(['document' => __('Attach the agent\'s freight bill.')]);
        }

        try {
            $bill = DB::transaction(function () use ($values, $by, $document) {
                $bill = ContainerFreightBill::create($values);
                $this->attachments->store($bill, $document, $by->id, null, 'freight_bill');
                AuditTrail::record('created', $bill, [], $bill->only(['container_id', 'agent_id', 'bill_no', 'bill_date', 'inland_amount', 'inland_currency', 'sea_amount', 'sea_currency']));

                return $bill;
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['agent_id' => Refusal::message($e)]);
        }
        $this->tellInvoicing($container, $by);

        return $bill;
    }

    public function void(ContainerFreightBill $bill, string $reason, User $by): ContainerFreightBill
    {
        $this->authorize($by, $bill->container);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('Say why the freight bill is voided.')]);
        }
        if ($bill->isVoided()) {
            throw ValidationException::withMessages(['reason' => __('This freight bill is already voided.')]);
        }

        try {
            return DB::transaction(function () use ($bill, $reason, $by) {
                $bill->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr(trim($reason), 0, 500)]);
                AuditTrail::record('voided', $bill, ['voided_at' => null], ['voided_at' => (string) $bill->voided_at, 'void_reason' => $bill->void_reason]);

                return $bill;
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['reason' => Refusal::message($e)]);
        }
    }

    /**
     * What the agent's bill most likely says, from the freight request booked on the container's
     * shipment (S7: each record inherits from the one before): the agent, and the inland and sea
     * freight of the chosen quote.
     *
     * @return array<string, mixed>
     */
    public function prefill(Container $container): array
    {
        $request = FreightRequest::query()->where('shipment_id', $container->shipment_id)->where('status', 'confirmed')
            ->with('chosenOffer.quote')->latest('id')->first();
        $quote = $request?->chosenOffer?->quote;
        if (! $quote) {
            return ['agent_id' => $container->shipment?->shipping_company_id];
        }

        return [
            'agent_id' => $quote->agent_id,
            'inland_amount' => $quote->inland_amount !== null ? number_format((float) $quote->inland_amount, 2, '.', '') : null, 'inland_currency' => $quote->inland_currency,
            'sea_amount' => $quote->sea_amount !== null ? number_format((float) $quote->sea_amount, 2, '.', '') : null, 'sea_currency' => $quote->sea_currency,
        ];
    }

    /**
     * S7: "the account manager or accounts are told to issue the invoice". The account managers of the
     * container's clients, or, when none is set, the people who post to the books.
     */
    private function tellInvoicing(Container $container, User $by): void
    {
        $clientIds = DB::table('container_loads as cl')
            ->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->where('cl.container_id', $container->id)->distinct()->pluck('pi.client_id')
            ->push($container->client_id)->filter()->unique()->all();
        $managers = Party::query()->whereIn('id', $clientIds)->whereNotNull('account_manager_id')->pluck('account_manager_id')->unique();
        $recipients = $managers->isNotEmpty()
            ? User::query()->whereIn('id', $managers)->where('status', 'active')->get()
            : User::permission('accounting.edit')->where('status', 'active')->get();
        $recipients = $recipients->reject(fn (User $u) => $u->id === $by->id);
        if ($recipients->isEmpty()) {
            return;
        }
        $name = $container->container_no ?: '#'.$container->id;
        $this->notifications->send($recipients,
            Text::of('Container :container is ready to invoice', ['container' => $name]),
            Text::of('The freight bill of container :container is in: its costs are complete and its invoice can be issued.', ['container' => $name]),
            ['icon' => 'receipt', 'category' => 'containers', 'url' => route('containers.show', $container).'#invoice']);
    }

    private function authorize(User $by, Container $container): void
    {
        if (! $by->can('containers.edit') || ! $this->queries->canSeeContainer($by, $container)) {
            throw new AuthorizationException(__('You may not change this container.'));
        }
    }
}
