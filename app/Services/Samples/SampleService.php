<?php

namespace App\Services\Samples;

use App\Models\Party;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\Sample;
use App\Models\SampleEvent;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Services\Hr\Money;
use App\Services\Notices\NoticeService;
use App\Services\Numbering\NumberingService;
use App\Services\SupplierOrders\OrderGates;
use App\Services\SupplierOrders\OrderStepService;
use App\Support\Access\Visibility;
use App\Support\Audit\AuditTrail;
use App\Support\Text;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of samples and sample_events (spec §5.8). S7 2.5: an order contract's samples
 * before and after production, the factory told when one is asked for or rejected, and the
 * order's sample step done when they are all approved.
 */
class SampleService
{
    public function __construct(private NumberingService $numbers) {}

    public function create(array $data, User $by): Sample
    {
        $this->authorize($by);
        $values = $this->values($data, $by);

        return DB::transaction(function () use ($values, $by) {
            $sample = Sample::create($values + ['number' => $this->numbers->next('sample'), 'created_by' => $by->id]);
            SampleEvent::create(['sample_id' => $sample->id, 'status' => 'requested', 'happened_on' => $values['requested_on'], 'user_id' => $by->id]);
            AuditTrail::record('created', $sample, [], $values);

            return $sample;
        });
    }

    /** A new step: at the factory, received, sent (with courier and tracking), approved or rejected by the client, cancelled. */
    public function record(Sample $sample, array $data, User $by): SampleEvent
    {
        $this->authorize($by);
        $status = (string) ($data['status'] ?? '');
        if (! in_array($status, Sample::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => __('Choose what happened.')]);
        }

        $on = filled($data['happened_on'] ?? null) ? (string) $data['happened_on'] : now()->toDateString();
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) {
            throw ValidationException::withMessages(['happened_on' => __('Enter a valid date.')]);
        }
        if ($status === 'sent' && blank($data['courier'] ?? null)) {
            throw ValidationException::withMessages(['courier' => __('Name the courier the sample went with.')]);
        }

        return DB::transaction(function () use ($sample, $status, $on, $data, $by) {
            // B26: in order, read fresh with the sample locked; a closed sample (approved, rejected,
            // cancelled) only reopens.
            $from = Sample::query()->lockForUpdate()->findOrFail($sample->id)->status();
            if (! in_array($status, Sample::NEXT[$from] ?? [], true)) {
                throw ValidationException::withMessages(['status' => in_array($from, Sample::FINAL, true)
                    ? __('This sample is :status and closed. Reopen it first.', ['status' => Sample::statusLabel($from)])
                    : __('A sample that is :from cannot become :to.', ['from' => Sample::statusLabel($from), 'to' => Sample::statusLabel($status)])]);
            }
            $sample->unsetRelation('latestEvent');
            $event = SampleEvent::create([
                'sample_id' => $sample->id, 'status' => $status, 'happened_on' => $on,
                'courier' => filled($data['courier'] ?? null) ? mb_substr(trim((string) $data['courier']), 0, 80) : null,
                'tracking_no' => filled($data['tracking_no'] ?? null) ? mb_substr(trim((string) $data['tracking_no']), 0, 80) : null,
                'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 2000) : null,
                'user_id' => $by->id,
            ]);
            AuditTrail::record('status_changed', $sample, [], ['status' => $status, 'on' => $on, 'tracking_no' => $event->tracking_no]);
            $this->afterOrderSample($sample->fresh(), $from, $event, $by);

            return $event;
        });
    }

    /**
     * S7 2.5: ask the factory of $order for the samples it owes at $stage (before or after
     * production): one sample for each item needing one that has none open or approved, and one
     * notice to the factory, in its language, listing them.
     *
     * @return Collection<int, Sample> the samples asked for
     */
    public function requestForOrder(SupplierOrder $order, string $stage, User $by): Collection
    {
        $this->authorize($by);
        if (! Visibility::canSeeSupplierPrices($by)) {
            throw new AuthorizationException(__('You may not do this.'));
        }
        if (! array_key_exists($stage, OrderGates::STAGE_FLAGS)) {
            throw ValidationException::withMessages(['stage' => __('Choose before or after production.')]);
        }
        $rows = app(OrderGates::class)->samplesNeeded($order, $stage)
            ->filter(fn (array $r) => $r['approved'] === null && ($r['latest'] === null || in_array($r['latest']->status(), ['rejected', 'cancelled'], true)));
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['stage' => __('Every item that needs a sample already has one asked for or approved.')]);
        }

        return DB::transaction(function () use ($order, $stage, $rows, $by) {
            $samples = collect();
            foreach ($rows as $row) {
                $line = SupplierOrderLine::query()->where('supplier_order_id', $order->id)->whereNull('released_at')
                    ->whereHas('piLine', fn ($q) => $q->where('product_id', $row['product_id']))->with('piLine.proformaInvoice')->first();
                $values = [
                    'description' => mb_substr($row['item'], 0, 2000), 'client_id' => $line?->piLine?->proformaInvoice?->client_id,
                    'supplier_id' => $order->supplier_id, 'proforma_invoice_id' => $line?->piLine?->proforma_invoice_id,
                    'product_id' => $row['product_id'], 'supplier_order_id' => $order->id, 'stage' => $stage,
                    'quantity' => null, 'requested_on' => now()->toDateString(), 'needed_by' => null,
                ];
                $sample = Sample::create($values + ['number' => $this->numbers->next('sample'), 'created_by' => $by->id]);
                SampleEvent::create(['sample_id' => $sample->id, 'status' => 'requested', 'happened_on' => $values['requested_on'], 'user_id' => $by->id]);
                AuditTrail::record('created', $sample, [], $values);
                $samples->push($sample);
            }

            $factory = $order->supplier;
            $locale = NoticeService::localeFor($factory);
            $items = $samples->map(fn (Sample $s) => $s->number.' '.$this->itemName($s, $locale))->implode('; ');
            app(NoticeService::class)->notify($factory, 'sample_request', $stage === 'before'
                ? Text::of('Please send a sample before production of: :items. Order contract :number.', ['items' => $items, 'number' => $order->number])
                : Text::of('Please send a sample after production of: :items. Order contract :number.', ['items' => $items, 'number' => $order->number]),
                $order, 'sample_request:'.$samples->pluck('id')->implode(','), $by);

            return $samples;
        });
    }

    /**
     * What a sample of an order contract sets off (S7 2.5): rejected, the factory is told why and
     * asked for another; approved, the order's sample step is done once every item at that stage
     * has its sample approved; an approval reopened, the step reopens.
     */
    private function afterOrderSample(Sample $sample, string $from, SampleEvent $event, User $by): void
    {
        if ($event->status === 'rejected' && $sample->supplier_id) {
            if (blank($event->note)) {
                throw ValidationException::withMessages(['note' => __('Say why the sample was rejected: the factory is told.')]);
            }
            $factory = Party::query()->findOrFail($sample->supplier_id);
            app(NoticeService::class)->notify($factory, 'sample_rejected',
                Text::join([
                    Text::of('The sample :number (:item) was rejected. Please send another sample.', ['number' => $sample->number, 'item' => $this->itemName($sample, NoticeService::localeFor($factory))]),
                    Text::plain($event->note),
                ]), $sample, 'sample_rejected:'.$event->id, $by);
        }

        $code = array_search($sample->stage, OrderGates::SAMPLE_STEPS, true);
        if (! $sample->supplier_order_id || $code === false) {
            return;
        }
        $order = SupplierOrder::query()->findOrFail($sample->supplier_order_id);
        $steps = app(OrderStepService::class);
        if ($event->status === 'approved') {
            $rows = app(OrderGates::class)->samplesNeeded($order, $sample->stage);
            if ($rows->isNotEmpty() && $rows->every(fn (array $r) => $r['approved'] !== null)) {
                $steps->recordAutomatic($order, $code, $by, 'All samples approved', null, $event->happened_on->toDateString());
            }
        } elseif ($from === 'approved') {
            $steps->reopenAutomatic($order, $code, $by, 'A sample was reopened');
        }
    }

    /** The item a sample is of, in the reader's language when the item has a Chinese name. */
    private function itemName(Sample $sample, string $locale): string
    {
        $product = $sample->product_id ? Product::query()->find($sample->product_id) : null;

        return $product ? trim($product->code.' '.($locale === 'zh_CN' && filled($product->name_local) ? $product->name_local : $product->name)) : $sample->description;
    }

    private function values(array $data, User $by): array
    {
        $description = trim((string) ($data['description'] ?? ''));
        if ($description === '') {
            throw ValidationException::withMessages(['description' => __('Describe the sample.')]);
        }
        $pi = filled($data['proforma_invoice_id'] ?? null) ? ProformaInvoice::query()->find((int) $data['proforma_invoice_id']) : null;
        $clientId = $pi?->client_id ?? (filled($data['client_id'] ?? null) ? (int) $data['client_id'] : null);
        if ($clientId !== null) {
            $client = Party::query()->clients()->find($clientId);
            if (! $client || (Visibility::ownClientsOnly($by) && (int) $client->account_manager_id !== (int) $by->id)) {
                throw ValidationException::withMessages(['client_id' => __('Choose a client.')]);
            }
        }
        // B26: said, not refused silently: needed by a day on or after it was asked for.
        $requested = filled($data['requested_on'] ?? null) ? (string) $data['requested_on'] : now()->toDateString();
        $needed = filled($data['needed_by'] ?? null) ? (string) $data['needed_by'] : null;
        if ($needed !== null && $needed < $requested) {
            throw ValidationException::withMessages(['needed_by' => __('The date needed by can\'t be before the date it was requested.')]);
        }
        $supplierId = filled($data['supplier_id'] ?? null) && Visibility::canSeeSupplierPrices($by) ? (int) $data['supplier_id'] : null;
        if ($supplierId !== null && ! Party::query()->suppliers()->whereKey($supplierId)->exists()) {
            throw ValidationException::withMessages(['supplier_id' => __('Choose a supplier.')]);
        }

        return [
            'description' => mb_substr($description, 0, 2000),
            'client_id' => $clientId, 'supplier_id' => $supplierId, 'proforma_invoice_id' => $pi?->id,
            'product_id' => filled($data['product_id'] ?? null) ? (int) $data['product_id'] : null,
            'supplier_order_id' => filled($data['supplier_order_id'] ?? null) && Visibility::canSeeSupplierPrices($by) ? (int) $data['supplier_order_id'] : null,
            'quantity' => filled($data['quantity'] ?? null) ? Money::amount($data['quantity'], 'quantity', true) : null,
            'requested_on' => $requested,
            'needed_by' => $needed,
        ];
    }

    private function authorize(User $by): void
    {
        if (! $by->can('samples.edit')) {
            throw new AuthorizationException(__('You may not do this.'));
        }
    }
}
