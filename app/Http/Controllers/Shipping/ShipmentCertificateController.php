<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Models\Container;
use App\Models\Party;
use App\Models\ShipmentCertificate;
use App\Services\Shipping\ShipmentCertificateService;
use App\Services\Shipping\ShippingQueries;
use App\Support\Access\Visibility;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A container's SABER shipment certificate (S7 2.11): asked for, recorded with its scan, voided. */
class ShipmentCertificateController extends Controller
{
    public function __construct(private ShipmentCertificateService $service, private ShippingQueries $queries) {}

    public function request(Request $request, Container $container)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container) && Visibility::canSeeSupplierPrices($request->user()), 404);
        $data = $request->validate([
            'agent_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('is_certificate_agent', true)->where('active', true)],
            'warnings_seen' => 'nullable|boolean',
        ]);
        $this->service->request($container, Party::query()->findOrFail($data['agent_id']), $request->user(), (bool) ($data['warnings_seen'] ?? false));

        return redirect()->to(route('containers.show', $container).'#sc')->with('success', __('The SC is asked for. Send the request from Notices to send.'));
    }

    public function store(Request $request, Container $container)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container), 404);
        $data = $request->validate([
            'number' => 'required|string|max:60',
            'issued_on' => 'required|date_format:Y-m-d',
            'agent_id' => ['nullable', 'integer', Rule::exists('parties', 'id')->where('is_certificate_agent', true)],
            'note' => 'nullable|string|max:2000',
            'scan' => 'required|file|max:'.(int) config('attachments.max_size_kb', 10240),
        ]);
        $this->service->record($container, $data, $request->user(), $request->file('scan'));

        return redirect()->to(route('containers.show', $container).'#sc')->with('success', __('SC recorded.'));
    }

    public function void(Request $request, ShipmentCertificate $sc)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $sc->container), 404);
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->service->void($sc, $data['reason'], $request->user());

        return redirect()->to(route('containers.show', $sc->container_id).'#sc')->with('success', __('SC voided.'));
    }
}
