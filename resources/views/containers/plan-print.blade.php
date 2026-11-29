{{-- The container loading plan (S5 1.6), before loading. A standalone printable page, always English
     and left-to-right, like the packing list. --}}
@php
    $num = fn ($v) => \App\Services\Shipping\Num::show($v);
    $containerNo = $container->container_no ?: '#'.$container->id;
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Loading Plan {{ $containerNo }} · {{ $company->company_name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #111; margin: 24px; }
        .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; border-bottom: 2px solid #111; padding-bottom: 10px; }
        .company { font-size: 18px; font-weight: bold; }
        .muted { color: #555; }
        h1 { text-align: center; font-size: 20px; letter-spacing: 2px; margin: 16px 0; }
        .info { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px 16px; margin-bottom: 16px; }
        .info div span { display: block; color: #555; font-size: 10px; text-transform: uppercase; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 5px 6px; vertical-align: top; }
        th { background: #eee; text-align: left; font-size: 11px; }
        td.n, th.n { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        tfoot td { font-weight: bold; background: #f6f6f6; }
        .actions { margin-bottom: 16px; }
        .actions button { padding: 6px 14px; font-size: 13px; cursor: pointer; }
        @media print { body { margin: 0; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="actions"><button type="button" onclick="window.print()">Print</button></div>
<div class="head">
    <div><div class="company">{{ $company->company_name }}</div></div>
    <div class="muted">Printed {{ now()->format('Y-m-d') }}</div>
</div>
<h1>CONTAINER LOADING PLAN</h1>
<div class="info">
    <div><span>Container</span>{{ $containerNo }}</div>
    <div><span>Type</span>{{ $type ?: '—' }}</div>
    <div><span>Shipment</span>{{ $shipment->number }}</div>
    <div><span>ETD / ETA</span>{{ $shipment->etd?->format('Y-m-d') ?? '—' }} / {{ $shipment->eta?->format('Y-m-d') ?? '—' }}</div>
</div>
<table>
    <thead>
    <tr>
        <th class="n">No.</th><th>Order contract</th><th>Client</th><th>PI No.</th><th>Item</th>
        <th class="n">CTN</th><th class="n">QTY</th><th>Unit</th><th class="n">CBM</th><th class="n">KG</th>
    </tr>
    </thead>
    <tbody>
    @forelse($lines as $i => $line)
        <tr>
            <td class="n">{{ $i + 1 }}</td>
            <td>{{ $line->supplier_order_number }}</td>
            <td>{{ $line->client_name }}</td>
            <td>{{ $line->pi_number }}</td>
            <td>{{ strtok((string) $line->description, "\n") }}</td>
            <td class="n">{{ $num($line->planned) }}</td>
            <td class="n">{{ $num(bcmul((string) $line->planned, (string) ($line->qty_per_carton ?? 0), 4)) }}</td>
            <td>{{ strtoupper((string) $line->unit) }}</td>
            <td class="n">{{ $num(round((float) $line->planned * (float) ($line->cbm_per_carton ?? 0), 3)) }}</td>
            <td class="n">{{ $num(round((float) $line->planned * (float) ($line->kg_per_carton ?? 0), 2)) }}</td>
        </tr>
    @empty
        <tr><td colspan="10" style="text-align:center; padding:20px" class="muted">Nothing is planned for this container yet.</td></tr>
    @endforelse
    </tbody>
    <tfoot>
    <tr>
        <td colspan="5">TOTAL @if($totals['capacity_cbm'] !== null)<span class="muted">— {{ $totals['fill_cbm'] }}% of {{ $num($totals['capacity_cbm']) }} CBM</span>@endif</td>
        <td class="n">{{ $num($totals['cartons']) }}</td>
        <td></td><td></td>
        <td class="n">{{ $num(round((float) $totals['cbm'], 3)) }}</td>
        <td class="n">{{ $num(round((float) $totals['kg'], 2)) }}</td>
    </tr>
    </tfoot>
</table>
</body>
</html>
