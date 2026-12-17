<?php

namespace App\Services\Shipping;

use App\Models\Container;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\ShipmentCertificate;
use App\Models\User;
use App\Services\Attachments\AttachmentService;
use App\Services\Notices\NoticeService;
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
 * The only writer of shipment_certificates (S7 2.11, spec §5.10). Asks a certificate agent for a
 * container's SC once the goods are matched (ShippedGates::scRequest), records the SC with its scan
 * and voids it once with a reason. Every method needs containers.edit.
 */
class ShipmentCertificateService
{
    public function __construct(
        private ShippedGates $gates,
        private NoticeService $notices,
        private AttachmentService $attachments,
        private ShippingQueries $queries,
    ) {}

    /** Asks $agent for the container's SC: a notice in the agent's language, once per agent. */
    public function request(Container $container, Party $agent, User $by, bool $warningsSeen = false): PartyNotice
    {
        $this->authorize($by, $container);
        if (! $agent->is_certificate_agent) {
            throw ValidationException::withMessages(['agent_id' => __(':name is not a certificate agent.', ['name' => $agent->name])]);
        }
        if ($this->gates->currentSc($container)) {
            throw ValidationException::withMessages(['agent_id' => __('This container already has its SC.')]);
        }
        $this->gates->scRequest($container)->assert($warningsSeen);

        $shipment = $container->shipment;
        $body = Text::join([
            Text::of('Please issue the SABER shipment certificate (SC) for container :container (shipment :shipment), covering all its goods.', [
                'container' => $container->container_no ?: '#'.$container->id, 'shipment' => $shipment->number,
            ]),
            Text::of('The commercial invoice and the packing list follow; they match item by item.'),
        ], "\n");

        return DB::transaction(function () use ($container, $agent, $body, $by) {
            $notice = $this->notices->notify($agent, 'sc_request', $body, $container, 'sc_request:'.$container->id.':'.$agent->id, $by);
            AuditTrail::record('sc_requested', $container, [], ['agent' => $agent->name, 'notice_id' => $notice->id]);

            return $notice;
        });
    }

    /**
     * Records the container's SC: its number and date (not ahead of today), the agent who got it
     * and its scan. The SC requests still waiting to be sent are cancelled.
     *
     * @param  array{number: string, issued_on: string, agent_id?: ?int, note?: ?string}  $data
     */
    public function record(Container $container, array $data, User $by, ?UploadedFile $scan = null): ShipmentCertificate
    {
        $this->authorize($by, $container);
        if (CarbonImmutable::parse($data['issued_on'])->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['issued_on' => __('The SC date cannot be in the future.')]);
        }
        if ($this->gates->currentSc($container)) {
            throw ValidationException::withMessages(['number' => __('This container already has its SC. Void it first to enter another.')]);
        }
        if (! $scan) {
            throw ValidationException::withMessages(['scan' => __('Attach the SC.')]);
        }

        try {
            return DB::transaction(function () use ($container, $data, $by, $scan) {
                $sc = ShipmentCertificate::create([
                    'container_id' => $container->id,
                    'number' => trim($data['number']),
                    'issued_on' => $data['issued_on'],
                    'agent_id' => $data['agent_id'] ?? null,
                    'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                    'created_by' => $by->id,
                ]);
                $this->attachments->store($sc, $scan, $by->id, null, 'sc');
                AuditTrail::record('created', $sc, [], $sc->only(['container_id', 'number', 'issued_on', 'agent_id']));
                PartyNotice::query()->where('event', 'sc_request')->where('dedupe_key', 'like', 'sc_request:'.$container->id.':%')->get()
                    ->filter(fn (PartyNotice $n) => $n->isOpen())->each(fn (PartyNotice $n) => $this->notices->cancel($n, $by));

                return $sc;
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['number' => Refusal::message($e)]);
        }
    }

    public function void(ShipmentCertificate $sc, string $reason, User $by): ShipmentCertificate
    {
        $this->authorize($by, $sc->container);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('Say why the SC is voided.')]);
        }
        if ($sc->isVoided()) {
            throw ValidationException::withMessages(['reason' => __('This SC is already voided.')]);
        }

        return DB::transaction(function () use ($sc, $reason, $by) {
            $sc->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr(trim($reason), 0, 500)]);
            AuditTrail::record('voided', $sc, ['voided_at' => null], ['voided_at' => (string) $sc->voided_at, 'void_reason' => $sc->void_reason]);

            return $sc;
        });
    }

    private function authorize(User $by, Container $container): void
    {
        if (! $by->can('containers.edit') || ! $this->queries->canSeeContainer($by, $container)) {
            throw new AuthorizationException(__('You may not change this container.'));
        }
    }
}
