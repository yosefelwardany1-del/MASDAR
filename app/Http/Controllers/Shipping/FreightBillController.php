<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Models\Container;
use App\Models\ContainerFreightBill;
use App\Services\Shipping\FreightBillService;
use App\Services\Shipping\ShippingQueries;
use Illuminate\Http\Request;

/** A container's freight bill from its shipping agent (S7 2.12): recorded with its document, voided. */
class FreightBillController extends Controller
{
    public function __construct(private FreightBillService $service, private ShippingQueries $queries) {}

    public function store(Request $request, Container $container)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container), 404);
        $data = $request->validate([
            'agent_id' => 'required|integer|exists:parties,id',
            'bill_no' => 'nullable|string|max:60',
            'bill_date' => 'required|date_format:Y-m-d',
            'inland_amount' => 'nullable|string|max:20',
            'inland_currency' => 'nullable|string|size:3',
            'sea_amount' => 'nullable|string|max:20',
            'sea_currency' => 'nullable|string|size:3',
            'note' => 'nullable|string|max:2000',
            'document' => 'required|file|max:'.(int) config('attachments.max_size_kb', 10240),
        ]);
        $this->service->record($container, $data, $request->user(), $request->file('document'));

        return redirect()->to(route('containers.show', $container).'#freight')->with('success', __('Freight bill recorded.'));
    }

    public function void(Request $request, ContainerFreightBill $bill)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $bill->container), 404);
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->service->void($bill, $data['reason'], $request->user());

        return redirect()->to(route('containers.show', $bill->container_id).'#freight')->with('success', __('Freight bill voided.'));
    }
}
