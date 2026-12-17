<?php

namespace App\Services\Shipping;

use App\Models\Attachment;
use App\Models\Container;
use App\Models\ContainerPermission;
use App\Models\Party;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Services\Workflow\GateResult;
use App\Support\Text;

/**
 * What a load waits for (S7 2.10, spec §5.10). Read-only; ContainerTrackingService asserts it and
 * PostgreSQL holds the same rules (container_loads_s7_guard).
 *
 * - Another client's goods go into a container for a client only with management's permission and
 *   that client's agreement.
 * - An order contract from a PI with a tax refund is loaded only once its tax-inclusive invoice is
 *   filed on it (an attachment of kind tax_invoice).
 */
final class LoadingGates
{
    public function load(Container $container, SupplierOrderLine $line): GateResult
    {
        $gate = GateResult::for(Text::of('Before loading'));
        $line->loadMissing('piLine.proformaInvoice.client', 'supplierOrder');
        $pi = $line->piLine?->proformaInvoice;
        $order = $line->supplierOrder;

        $other = $this->otherClient($container, $pi?->client_id);
        if ($other) {
            $given = $this->permissionsFor($container, $other->id);
            $owner = $container->client?->name ?? '';
            $fix = route('containers.show', $container).'#sharing';
            $gate->blockIf(! in_array('management', $given, true), Text::of('The goods of :other go into :owner\'s container only with management\'s permission.', ['other' => $other->name, 'owner' => $owner]), $fix);
            $gate->blockIf(! in_array('client', $given, true), Text::of('The goods of :other go into :owner\'s container only with :owner\'s agreement.', ['other' => $other->name, 'owner' => $owner]), $fix);
        }

        if ($pi?->tax_refund && $order && ! $this->hasTaxInvoice($order)) {
            $gate->blockIf(true, Text::of('Order contract :number has a tax refund: file its tax-inclusive invoice before loading.', ['number' => $order->number]),
                route('supplier-orders.show', $order).'#attachments');
        }

        return $gate;
    }

    /** The client whose goods would share $container, or null when they are its own (or it has none). */
    public function otherClient(Container $container, ?int $clientId): ?Party
    {
        if (! $container->client_id || ! $clientId || $clientId === (int) $container->client_id) {
            return null;
        }

        return Party::query()->find($clientId);
    }

    /** @return list<string> the kinds of permission given for $clientId's goods in $container */
    public function permissionsFor(Container $container, int $clientId): array
    {
        return ContainerPermission::query()->where('container_id', $container->id)->where('client_id', $clientId)->pluck('kind')->all();
    }

    public function hasTaxInvoice(SupplierOrder $order): bool
    {
        return Attachment::query()->where('attachable_type', $order->getMorphClass())->where('attachable_id', $order->id)->where('kind', 'tax_invoice')->exists();
    }
}
