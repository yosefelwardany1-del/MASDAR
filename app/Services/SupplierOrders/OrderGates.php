<?php

namespace App\Services\SupplierOrders;

use App\Models\BusinessSetting;
use App\Models\OrderStepDefinition;
use App\Models\Sample;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Services\Compliance\CertificateQueries;
use App\Services\Workflow\GateResult;
use App\Support\Text;
use Illuminate\Support\Collection;

/**
 * What an order contract checks before it moves on (spec §5.10, S7 2.4–2.5), read-only.
 *
 * - Sending the contract, and its "confirmation & stamp" step: each item needing a SABER
 *   certificate (PC) has a valid one for this factory. A block, or a warning when Lists &
 *   options says so (`oc_pc_blocks`); one expiring soon is a warning.
 * - The initial and final sample steps: every item needing a sample before (after) production
 *   has one approved for this order. Approving the last of them completes the step
 *   (SampleService); a person cannot mark it done before.
 */
class OrderGates
{
    /** The steps that wait for samples, and the sample stage each waits for. */
    public const SAMPLE_STEPS = ['initial_sample' => 'before', 'final_sample' => 'after'];

    /** The line flag that asks for each sample stage. */
    public const STAGE_FLAGS = ['before' => 'sample_before', 'after' => 'sample_after'];

    public function __construct(private CertificateQueries $certificates) {}

    public function send(SupplierOrder $order): GateResult
    {
        return $this->certificatesGate($order, GateResult::for(Text::of('Before sending the contract')));
    }

    public function step(SupplierOrder $order, OrderStepDefinition $step): GateResult
    {
        $gate = GateResult::for(Text::of('Before marking this step done'));
        if ($step->code === 'contract_stamped') {
            return $this->certificatesGate($order, $gate);
        }
        if ($stage = self::SAMPLE_STEPS[$step->code] ?? null) {
            foreach ($this->samplesNeeded($order, $stage) as $row) {
                $gate->blockIf($row['approved'] === null, $stage === 'before'
                    ? Text::of(':item needs a sample before production, approved, and has none yet.', ['item' => $row['item']])
                    : Text::of(':item needs a sample after production, approved, and has none yet.', ['item' => $row['item']]),
                    route('supplier-orders.show', $order).'#samples');
            }
        }

        return $gate;
    }

    /**
     * The order's live lines whose item needs a sample at $stage, one per item, each with its
     * latest sample for this order at that stage and the approved one, if any.
     *
     * @return Collection<int, array{product_id: int, item: string, latest: ?Sample, approved: ?Sample}>
     */
    public function samplesNeeded(SupplierOrder $order, string $stage): Collection
    {
        $flag = self::STAGE_FLAGS[$stage];
        $lines = $this->liveLines($order)->filter(fn (SupplierOrderLine $l) => $l->piLine?->{$flag} && $l->piLine->product_id);
        $samples = Sample::query()->where('supplier_order_id', $order->id)->where('stage', $stage)->with('latestEvent')->orderByDesc('id')->get();

        return $lines->unique(fn ($l) => $l->piLine->product_id)->map(function (SupplierOrderLine $l) use ($samples) {
            $product = $l->piLine->product;
            $mine = $samples->where('product_id', $product->id);

            return [
                'product_id' => $product->id,
                'item' => $product->code.' '.$product->name,
                'latest' => $mine->first(),
                'approved' => $mine->first(fn (Sample $s) => $s->status() === 'approved'),
            ];
        })->values();
    }

    private function certificatesGate(SupplierOrder $order, GateResult $gate): GateResult
    {
        $blocks = (bool) BusinessSetting::current()->oc_pc_blocks;
        $seen = [];
        foreach ($this->liveLines($order) as $line) {
            $pi = $line->piLine;
            if (! $pi?->needs_pc || ! $pi->product_id || isset($seen[$pi->product_id])) {
                continue;
            }
            $seen[$pi->product_id] = true;
            $product = $pi->product;
            $item = $product->code.' '.$product->name;
            ['state' => $state, 'certificate' => $certificate] = $this->certificates->stateFor($product->id, $order->supplier_id);
            $fix = route('products.show', $product).'#certificates';
            match ($state) {
                CertificateQueries::MISSING => $gate->checkIf(true, $blocks, Text::of(':item has no SABER certificate (PC) for this factory.', ['item' => $item]), $fix),
                CertificateQueries::EXPIRED => $gate->checkIf(true, $blocks, Text::of('The SABER certificate (PC) of :item expired on :date.', ['item' => $item, 'date' => $certificate->expires_on->toDateString()]), $fix),
                CertificateQueries::EXPIRING => $gate->warnIf(true, Text::of('The SABER certificate (PC) of :item expires on :date.', ['item' => $item, 'date' => $certificate->expires_on->toDateString()]), $fix),
                default => null,
            };
        }

        return $gate;
    }

    /** @return Collection<int, SupplierOrderLine> */
    private function liveLines(SupplierOrder $order): Collection
    {
        return SupplierOrderLine::query()->where('supplier_order_id', $order->id)->whereNull('released_at')
            ->with('piLine.product')->orderBy('id')->get();
    }
}
