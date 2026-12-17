<?php

namespace App\Services\Timeline;

use App\Models\Attachment;
use App\Models\Container;
use App\Models\ContainerEvent;
use App\Models\ContainerFreightBill;
use App\Models\ContainerPermission;
use App\Models\Lookup;
use App\Models\OperationExpense;
use App\Models\OrderStepDefinition;
use App\Models\PartyNotice;
use App\Models\Payment;
use App\Models\ProductCertificate;
use App\Models\ProformaInvoice;
use App\Models\Sample;
use App\Models\ShipmentCertificate;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderStepEvent;
use App\Models\User;
use App\Services\Shipping\ShippingQueries;
use App\Support\Access\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S7 section 4: one file per order and per container — its stages, documents, certificates,
 * expenses and messages in time order, read from the tables that hold them (nothing is stored
 * twice). Each entry: at, dated (true when only the day is known), icon, title, detail, url, by.
 * Only what the viewer may see: factories, costs and expenses for those who see suppliers; a
 * salesperson limited to own clients sees only their clients' goods. Read-only.
 */
class Timeline
{
    public function __construct(private ShippingQueries $shipping) {}

    /** Everything about a client order: every revision of the PI and what came from it. */
    public function forPi(ProformaInvoice $pi, User $viewer): Collection
    {
        $suppliers = Visibility::canSeeSupplierPrices($viewer);
        $revisions = ProformaInvoice::query()->where('pi_number', $pi->pi_number)->orderBy('revision')->get();
        $revisionIds = $revisions->pluck('id')->all();
        $entries = collect();

        foreach ($revisions as $rev) {
            $ref = $rev->reference();
            $url = route('proforma-invoices.show', $rev);
            $entries->push($this->entry($rev->created_at, 'file-earmark-plus', __('PI :ref drafted', ['ref' => $ref]), null, $url, $rev->created_by));
            if ($rev->issued_at) {
                $entries->push($this->entry($rev->issued_at, 'send', __('PI :ref issued to the client', ['ref' => $ref]), null, $url, $rev->issued_by));
            }
            if ($rev->accepted_at) {
                $entries->push($this->entry($rev->accepted_at, 'hand-thumbs-up', __('PI :ref accepted by the client', ['ref' => $ref]), null, $url));
            }
            if ($rev->confirmed_at) {
                $entries->push($this->entry($rev->confirmed_at, 'check2-circle', __('PI :ref confirmed', ['ref' => $ref]), null, $url));
            }
            if ($rev->cancelled_at) {
                $entries->push($this->entry($rev->cancelled_at, 'x-circle', __('PI :ref cancelled', ['ref' => $ref]), $rev->cancel_reason, $url));
            }
        }

        $payments = Payment::query()->whereIn('proforma_invoice_id', $revisionIds)->orderBy('id')->get();
        foreach ($payments as $payment) {
            $entries->push($this->entry($this->onDay($payment->paid_on, $payment->created_at), 'cash-coin',
                $payment->reverses_payment_id
                    ? __('Payment :number reversed', ['number' => $payment->number])
                    : __(':kind :number: :amount :currency', ['kind' => Payment::kindLabel($payment->kind), 'number' => $payment->number,
                        'amount' => number_format((float) $payment->amount, 2), 'currency' => $payment->currency]),
                $payment->note, $viewer->can('payments.view') ? route('payments.show', $payment) : null, $payment->user_id, dated: true));
        }

        $this->attachments($entries, (new ProformaInvoice)->getMorphClass(), $revisionIds);

        // The order contracts made from its lines, their steps, samples, receipts and expenses.
        $lineIds = DB::table('pi_lines')->whereIn('proforma_invoice_id', $revisionIds)->pluck('id')->all();
        $orderIds = DB::table('supplier_order_lines')->whereIn('pi_line_id', $lineIds)->distinct()->pluck('supplier_order_id')->all();
        $orders = SupplierOrder::query()->with('supplier:id,name')->whereIn('id', $orderIds)->get()->keyBy('id');
        $this->orders($entries, $orders, $viewer, $suppliers);
        $this->receipts($entries, $lineIds, $orders, $viewer);

        $samples = Sample::query()->where(fn ($q) => $q->whereIn('proforma_invoice_id', $revisionIds)->orWhereIn('supplier_order_id', $orderIds))->with('events')->get();
        foreach ($samples as $sample) {
            foreach ($sample->events as $event) {
                $entries->push($this->entry($this->onDay($event->happened_on, $event->created_at), 'box2-heart',
                    __('Sample :number: :status', ['number' => $sample->number, 'status' => Sample::statusLabel($event->status)]),
                    $event->note, $viewer->can('samples.view') ? route('samples.show', $sample) : null, $event->user_id, dated: true));
            }
        }

        // The SABER certificates of its items, from the factories that make them.
        $products = DB::table('pi_lines')->whereIn('id', $lineIds)->whereNotNull('product_id')->distinct()->pluck('product_id')->all();
        $factories = $orders->pluck('supplier_id')->unique()->all();
        $this->certificates($entries, $products, $factories, $viewer, $suppliers);

        // Its goods in containers: loads, and each container's statuses.
        $loads = DB::table('container_loads as cl')->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('containers as c', 'c.id', '=', 'cl.container_id')
            ->whereIn('sol.pi_line_id', $lineIds)
            ->groupBy('cl.container_id', 'c.container_no', 'cl.loaded_on')
            ->orderBy('cl.loaded_on')
            ->get(['cl.container_id', 'c.container_no', 'cl.loaded_on', DB::raw('SUM(cl.cartons) AS cartons'), DB::raw('MAX(cl.created_at) AS at'), DB::raw('MAX(cl.user_id) AS user_id')]);
        foreach ($loads as $load) {
            $entries->push($this->entry($this->onDay($load->loaded_on, $load->at), (int) $load->cartons < 0 ? 'box-arrow-up' : 'box-arrow-in-down',
                (int) $load->cartons < 0
                    ? __(':cartons cartons unloaded from :container', ['cartons' => abs((int) $load->cartons), 'container' => $load->container_no ?: '#'.$load->container_id])
                    : __(':cartons cartons loaded in :container', ['cartons' => (int) $load->cartons, 'container' => $load->container_no ?: '#'.$load->container_id]),
                null, route('containers.show', $load->container_id), $load->user_id, dated: true));
        }
        $containerIds = $loads->pluck('container_id')->unique()->all();
        $this->containerEvents($entries, $containerIds);

        // Messages: to the client about this order, to its factories (for those who see them).
        $this->notices($entries, $viewer, [
            [(new ProformaInvoice)->getMorphClass(), $revisionIds, [$pi->client_id]],
            [(new Container)->getMorphClass(), $containerIds, [$pi->client_id]],
            ...($suppliers ? [[(new SupplierOrder)->getMorphClass(), $orderIds, null]] : []),
        ]);

        return $this->finish($entries);
    }

    /** Everything about a container: booking, loading, permissions, certificates, bills, messages. */
    public function forContainer(Container $container, User $viewer): Collection
    {
        $suppliers = Visibility::canSeeSupplierPrices($viewer);
        $clientIds = $this->shipping->visibleClientIds($viewer);
        $container->loadMissing('shipment');
        $entries = collect();
        $entries->push($this->entry($container->created_at, 'box-seam', __('Container added to shipment :shipment', ['shipment' => $container->shipment?->number]),
            null, route('shipments.show', $container->shipment_id)));
        $this->containerEvents($entries, [$container->id], withName: false);

        $loads = DB::table('container_loads as cl')
            ->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->join('parties as p', 'p.id', '=', 'pi.client_id')
            ->where('cl.container_id', $container->id)
            ->when($clientIds !== null, fn ($q) => $q->whereIn('pi.client_id', $clientIds))
            ->groupBy('cl.loaded_on', 'pi.pi_number', 'p.name')
            ->get(['cl.loaded_on', 'pi.pi_number', 'p.name as client', DB::raw('SUM(cl.cartons) AS cartons'), DB::raw('MAX(cl.created_at) AS at'), DB::raw('MAX(cl.user_id) AS user_id')]);
        foreach ($loads as $load) {
            if ((int) $load->cartons === 0) {
                continue;
            }
            $entries->push($this->entry($this->onDay($load->loaded_on, $load->at), (int) $load->cartons < 0 ? 'box-arrow-up' : 'box-arrow-in-down',
                (int) $load->cartons < 0
                    ? __(':cartons cartons of :pi unloaded', ['cartons' => abs((int) $load->cartons), 'pi' => $load->pi_number])
                    : __(':cartons cartons of :pi loaded', ['cartons' => (int) $load->cartons, 'pi' => $load->pi_number]),
                $load->client, null, $load->user_id, dated: true));
        }

        foreach (ContainerPermission::query()->with('client:id,name')->where('container_id', $container->id)
            ->when($clientIds !== null, fn ($q) => $q->whereIn('client_id', $clientIds))->get() as $permission) {
            $entries->push($this->entry($permission->created_at, 'shield-check',
                $permission->kind === 'management'
                    ? __('Management allowed :client\'s goods in', ['client' => $permission->client?->name])
                    : __(':client agreed to share the container', ['client' => $permission->client?->name]),
                $permission->note, null, $permission->given_by));
        }

        foreach (ShipmentCertificate::query()->where('container_id', $container->id)->get() as $sc) {
            $entries->push($this->entry($sc->created_at, 'patch-check', __('SC :number recorded', ['number' => $sc->number]), null, route('containers.show', $container).'#sc', $sc->created_by));
            if ($sc->voided_at) {
                $entries->push($this->entry($sc->voided_at, 'x-circle', __('SC :number voided', ['number' => $sc->number]), $sc->void_reason, null, $sc->voided_by));
            }
        }
        foreach (ContainerFreightBill::query()->with('agent:id,name')->where('container_id', $container->id)->get() as $bill) {
            $entries->push($this->entry($bill->created_at, 'water', __('Freight bill from :agent recorded', ['agent' => $bill->agent?->name]),
                collect($bill->parts())->map(fn ($p) => number_format((float) $p['amount'], 2).' '.$p['currency'])->implode(' + ') ?: null,
                route('containers.show', $container).'#freight', $bill->created_by));
            if ($bill->voided_at) {
                $entries->push($this->entry($bill->voided_at, 'x-circle', __('Freight bill voided'), $bill->void_reason, null, $bill->voided_by));
            }
        }
        if ($suppliers) {
            $this->expenses($entries, OperationExpense::query()->where('container_id', $container->id)->get());
        }
        $this->attachments($entries, $container->getMorphClass(), [$container->id]);

        $visibleParties = $clientIds === null ? null : array_merge($clientIds,
            DB::table('parties')->where(fn ($q) => $q->where('is_shipping', true)->orWhere('is_certificate_agent', true))->pluck('id')->all());
        $this->notices($entries, $viewer, [[$container->getMorphClass(), [$container->id], $visibleParties]]);

        return $this->finish($entries);
    }

    private function orders(Collection $entries, Collection $orders, User $viewer, bool $suppliers): void
    {
        $canOpen = $viewer->can('supplier_orders.view');
        $steps = OrderStepDefinition::query()->get()->keyBy('id');
        foreach ($orders as $order) {
            $url = $canOpen ? route('supplier-orders.show', $order) : null;
            $entries->push($this->entry($order->created_at, 'kanban', __('Order contract :number made', ['number' => $order->number]),
                $suppliers ? $order->supplier?->name : null, $url, $order->created_by));
            if ($order->status === 'cancelled') {
                $entries->push($this->entry($order->updated_at, 'x-circle', __('Order contract :number cancelled', ['number' => $order->number]), null, $url));
            }
        }
        $events = SupplierOrderStepEvent::query()->whereIn('supplier_order_id', $orders->keys()->all())->orderBy('id')->get();
        foreach ($events as $event) {
            $step = $steps->get($event->step_definition_id);
            $word = match ($event->status) {
                'done' => __('done'), 'skipped' => __('not applicable'), 'reopened' => __('reopened'), default => $event->status,
            };
            $entries->push($this->entry($this->onDay($event->happened_on, $event->created_at), $event->status === 'reopened' ? 'arrow-counterclockwise' : 'check2-square',
                __(':step :state (:order)', ['step' => $step?->displayName() ?? '#'.$event->step_definition_id, 'state' => $word, 'order' => $orders->get($event->supplier_order_id)?->number]),
                $event->displayNote(), $canOpen ? route('supplier-orders.show', $event->supplier_order_id) : null, $event->user_id, dated: $event->happened_on !== null));
        }
        if ($suppliers) {
            $this->expenses($entries, OperationExpense::query()->whereIn('supplier_order_id', $orders->keys()->all())->whereNull('container_id')->get());
        }
        $this->attachments($entries, (new SupplierOrder)->getMorphClass(), $orders->keys()->all());
    }

    private function receipts(Collection $entries, array $lineIds, Collection $orders, User $viewer): void
    {
        $rows = DB::table('goods_receipts as gr')->join('supplier_order_lines as sol', 'sol.id', '=', 'gr.supplier_order_line_id')
            ->whereIn('sol.pi_line_id', $lineIds)
            ->groupBy('sol.supplier_order_id', 'gr.received_on')
            ->get(['sol.supplier_order_id', 'gr.received_on', DB::raw('SUM(gr.cartons) AS cartons'), DB::raw('MAX(gr.created_at) AS at'), DB::raw('MAX(gr.user_id) AS user_id')]);
        foreach ($rows as $row) {
            $entries->push($this->entry($this->onDay($row->received_on, $row->at), 'clipboard-check',
                __(':cartons cartons received at the warehouse (:order)', ['cartons' => (int) $row->cartons, 'order' => $orders->get($row->supplier_order_id)?->number]),
                null, $viewer->can('goods_receipts.view') ? route('goods-receipts.index', ['order' => $row->supplier_order_id]) : null, $row->user_id, dated: true));
        }
    }

    private function certificates(Collection $entries, array $products, array $factories, User $viewer, bool $suppliers): void
    {
        if ($products === []) {
            return;
        }
        $certificates = ProductCertificate::query()->with('product:id,code,name', 'supplier:id,name')->whereIn('product_id', $products)
            ->where(fn ($q) => $q->whereNull('supplier_id')->orWhereIn('supplier_id', $factories))->get();
        foreach ($certificates as $pc) {
            $url = $viewer->can('products.view') ? route('products.show', $pc->product_id).'#certificates' : null;
            $entries->push($this->entry($pc->created_at, 'patch-check-fill', __('PC :number recorded for :item, valid until :date', [
                'number' => $pc->number, 'item' => trim($pc->product?->code.' '.$pc->product?->name), 'date' => $pc->expires_on->toDateString(),
            ]), $suppliers ? ($pc->supplier?->name ?? __('Any factory')) : null, $url, $pc->created_by));
            if ($pc->voided_at) {
                $entries->push($this->entry($pc->voided_at, 'x-circle', __('PC :number voided', ['number' => $pc->number]), $pc->void_reason, $url, $pc->voided_by));
            }
        }
    }

    private function expenses(Collection $entries, Collection $expenses): void
    {
        foreach ($expenses as $expense) {
            $entries->push($this->entry($this->onDay($expense->incurred_on, $expense->created_at), 'receipt-cutoff',
                __('Expense: :kind, :amount :currency', ['kind' => $expense->kindLabel(), 'amount' => number_format((float) $expense->amount, 2), 'currency' => $expense->currency]),
                $expense->paid_by === 'supplier' ? __('Paid by the supplier') : __('Paid by the office'), null, $expense->created_by, dated: true));
            if ($expense->voided_at) {
                $entries->push($this->entry($expense->voided_at, 'x-circle', __('Expense voided'), $expense->void_reason, null, $expense->voided_by));
            }
        }
    }

    private function containerEvents(Collection $entries, array $containerIds, bool $withName = true): void
    {
        if ($containerIds === []) {
            return;
        }
        $names = DB::table('containers')->whereIn('id', $containerIds)->pluck('container_no', 'id');
        foreach (ContainerEvent::query()->whereIn('container_id', $containerIds)->orderBy('id')->get() as $event) {
            $status = Lookup::label('container_status', $event->status);
            $entries->push($this->entry($event->happened_at, 'signpost-2',
                $withName ? __(':container: :status', ['container' => $names[$event->container_id] ?: '#'.$event->container_id, 'status' => $status]) : $status,
                trim(($event->place ?? '').($event->note ? ' — '.$event->note : ''), ' —') ?: null,
                route('containers.show', $event->container_id), $event->user_id));
        }
    }

    private function attachments(Collection $entries, string $type, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        foreach (Attachment::query()->where('attachable_type', $type)->whereIn('attachable_id', $ids)->get() as $file) {
            $entries->push($this->entry($file->created_at, 'paperclip', __('File added: :name', ['name' => $file->title ?: $file->file_name]),
                null, route('attachments.download', $file), $file->uploaded_by));
        }
    }

    /** @param  list<array{0: string, 1: array, 2: ?array}>  $subjects  type, ids, the parties the viewer may see (null: all) */
    private function notices(Collection $entries, User $viewer, array $subjects): void
    {
        foreach ($subjects as [$type, $ids, $parties]) {
            if ($ids === []) {
                continue;
            }
            $notices = PartyNotice::query()->with('party:id,name')->where('subject_type', $type)->whereIn('subject_id', $ids)
                ->when($parties !== null, fn ($q) => $q->whereIn('party_id', $parties))->get();
            foreach ($notices as $notice) {
                $entries->push($this->entry($notice->created_at, 'chat-left-text', __('Message to :party: :event', ['party' => $notice->party?->name, 'event' => PartyNotice::eventLabel($notice->event)]),
                    $notice->sent_at ? __('Sent by :channel', ['channel' => $notice->channel]) : ($notice->cancelled_at ? __('Cancelled') : __('Not sent yet')),
                    $viewer->can('notices.view') ? route('notices.index') : null, $notice->created_by));
            }
        }
    }

    private function entry(mixed $at, string $icon, string $title, ?string $detail, ?string $url, ?int $by = null, bool $dated = false): object
    {
        return (object) ['at' => $at ? CarbonImmutable::parse($at) : null, 'dated' => $dated, 'icon' => $icon, 'title' => $title,
            'detail' => $detail, 'url' => $url, 'by' => $by];
    }

    /** A day-only event keeps its record's time when recorded that day; otherwise noon, to sort with the day's others. */
    private function onDay(mixed $day, mixed $recordedAt): ?CarbonImmutable
    {
        if (! $day) {
            return $recordedAt ? CarbonImmutable::parse($recordedAt) : null;
        }
        $date = CarbonImmutable::parse($day)->toDateString();
        $at = $recordedAt ? CarbonImmutable::parse($recordedAt) : null;

        return $at && $at->toDateString() === $date ? $at : CarbonImmutable::parse($date.' 12:00:00');
    }

    /** Oldest first; who did each, by name. */
    private function finish(Collection $entries): Collection
    {
        $entries = $entries->filter(fn ($e) => $e->at !== null)->sortBy(fn ($e) => $e->at->getTimestamp())->values();
        $names = User::query()->whereIn('id', $entries->pluck('by')->filter()->unique()->all())->pluck('name', 'id');

        return $entries->map(function ($e) use ($names) {
            $e->by = $e->by ? $names[$e->by] ?? null : null;

            return $e;
        });
    }
}
