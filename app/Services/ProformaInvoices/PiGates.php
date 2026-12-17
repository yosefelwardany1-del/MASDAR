<?php

namespace App\Services\ProformaInvoices;

use App\Models\Attachment;
use App\Models\PiLine;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\ServiceRequest;
use App\Services\Compliance\CertificateQueries;
use App\Services\Workflow\GateItem;
use App\Services\Workflow\GateResult;
use App\Support\Text;
use Illuminate\Support\Collection;

/**
 * What a PI's confirmation checks (spec §5.10, S7 2.3–2.4), read-only. A line whose item needs a
 * SABER product certificate (PC) and has none valid for its factory, or needs a design the item's
 * archive does not hold, is a warning: the order may be confirmed, and the gate offers to ask the
 * certificate agent or the designer. The PC blocks later, when the order contract is sent (slice 4).
 */
class PiGates
{
    public function __construct(private CertificateQueries $certificates) {}

    public function confirm(ProformaInvoice $pi): GateResult
    {
        $gate = GateResult::for(Text::of('Before confirming'));
        $lines = PiLine::query()->where('proforma_invoice_id', $pi->id)->with('product')->orderBy('line_no')->get();
        $open = ServiceRequest::query()->whereIn('product_id', $lines->pluck('product_id')->filter())->whereNull('closed_at')->get();

        foreach ($lines as $line) {
            $product = $line->product;
            if (! $product) {
                continue;
            }
            $item = ['line' => $line->line_no, 'item' => $product->code.' '.$product->name];
            $fix = route('products.show', $product).'#certificates';

            if ($line->needs_pc) {
                ['state' => $state, 'certificate' => $certificate] = $this->certificates->stateFor($product->id, $line->supplier_id);
                $message = match ($state) {
                    CertificateQueries::MISSING => Text::of('Line :line (:item) needs a SABER certificate (PC) and has none for its factory.', $item),
                    CertificateQueries::EXPIRED => Text::of('Line :line (:item): its SABER certificate (PC) expired on :date.', $item + ['date' => $certificate->expires_on->toDateString()]),
                    CertificateQueries::EXPIRING => Text::of('Line :line (:item): its SABER certificate (PC) expires on :date.', $item + ['date' => $certificate->expires_on->toDateString()]),
                    default => null,
                };
                if ($message) {
                    $gate->add($this->withRequest($open, 'certificate', $line, $product, $message, $fix, $pi));
                }
            }

            if ($line->needs_design && ! $this->hasDesign($product)) {
                $gate->add($this->withRequest($open, 'design', $line, $product,
                    Text::of('Line :line (:item) needs a design and the item has none in its archive.', $item),
                    route('products.show', $product).'#archive', $pi));
            }
        }

        return $gate;
    }

    /** Whether the item's archive holds a design. */
    public function hasDesign(Product $product): bool
    {
        return Attachment::query()->where('attachable_type', $product->getMorphClass())->where('attachable_id', $product->id)
            ->where('kind', 'design')->exists();
    }

    /** The warning, with the request already open, or the action that opens one. */
    /** @param Collection<int, ServiceRequest> $open */
    private function withRequest(Collection $open, string $kind, PiLine $line, Product $product, Text $message, string $fix, ProformaInvoice $pi): GateItem
    {
        $request = $open->first(fn (ServiceRequest $r) => $r->kind === $kind && $r->product_id === $product->id
            && ($r->supplier_id === null || $r->supplier_id === $line->supplier_id));
        if ($request) {
            return GateItem::warn(Text::join([$message, Text::of('A request is open since :date.', ['date' => $request->created_at->toDateString()])]), $fix);
        }

        return GateItem::warn($message, $fix)->withAction(
            $kind === 'certificate' ? Text::of('Ask the certificate agent') : Text::of('Ask the designer'),
            route('proforma-invoices.show', ['pi' => $pi, 'request' => $kind, 'line' => $line->id]).'#requests',
        );
    }
}
