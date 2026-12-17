<?php

namespace App\Services\SupplierOrders;

use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Services\Workflow\GateResult;
use App\Support\Text;
use Illuminate\Support\Collection;

/**
 * What a receipt in the warehouse checks first (spec §5.10, S7 2.6), read-only: an item that needs
 * them is received only once the factory has sent its packing photos and shipping marks (filed on
 * the order contract under those kinds). The payment term is asked for in the receipt form itself.
 */
class ReceiptGates
{
    /** The attachment kinds a line that needs shipping marks waits for. */
    public const MARK_KINDS = ['packing_photos', 'shipping_marks'];

    public function receive(SupplierOrderLine $line): GateResult
    {
        $gate = GateResult::for(Text::of('Before receiving the goods'));
        $line->loadMissing('piLine.product', 'supplierOrder');
        if (! $line->piLine?->needs_marks) {
            return $gate;
        }
        $order = $line->supplierOrder;
        $item = $this->item($line);
        $missing = $this->missingMarks($order);
        $fix = route('supplier-orders.show', $order).'#marks';
        $gate->blockIf(in_array('packing_photos', $missing, true), Text::of('The factory has not sent the packing photos of :item yet.', ['item' => $item]), $fix);
        $gate->blockIf(in_array('shipping_marks', $missing, true), Text::of('The factory has not sent the shipping marks of :item yet.', ['item' => $item]), $fix);

        return $gate;
    }

    /** Whether any live line of the order needs packing photos and shipping marks. */
    public function needsMarks(SupplierOrder $order): bool
    {
        return $this->linesNeedingMarks($order)->isNotEmpty();
    }

    /** @return Collection<int, SupplierOrderLine> the live lines whose item needs them */
    public function linesNeedingMarks(SupplierOrder $order): Collection
    {
        return SupplierOrderLine::query()->where('supplier_order_id', $order->id)->whereNull('released_at')
            ->whereHas('piLine', fn ($q) => $q->where('needs_marks', true))->with('piLine.product')->orderBy('id')->get();
    }

    /** @return list<string> the mark kinds not yet filed on the order */
    public function missingMarks(SupplierOrder $order): array
    {
        $filed = $order->attachments()->reorder()->whereIn('kind', self::MARK_KINDS)->distinct()->pluck('kind')->all();

        return array_values(array_diff(self::MARK_KINDS, $filed));
    }

    private function item(SupplierOrderLine $line): string
    {
        $product = $line->piLine?->product;

        return $product ? $product->code.' '.$product->name : (string) $line->piLine?->description;
    }
}
