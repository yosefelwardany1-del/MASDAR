@extends('layouts.app')

@section('title', __('Home'))

@php
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Route;

    $user = auth()->user();
    $today = now()->locale(app()->getLocale());
    $go = fn (string $name, $param = null) => Route::has($name) ? route($name, $param) : null;

    // What each person most often starts from here, in the order the work happens.
    $actions = array_filter([
        ['proforma_invoices.edit', 'proforma-invoices.create', 'bi-receipt', __('New PI')],
        ['goods_receipts.edit', 'goods-receipts.index', 'bi-clipboard-check', __('Receive goods')],
        ['containers.edit', 'shipments.create', 'bi-truck', __('New shipment')],
        ['payments.edit', 'payments.create', 'bi-cash-coin', __('Record a payment')],
        ['clients.edit', 'clients.create', 'bi-person-plus', __('New client')],
    ], fn ($a) => $user->can($a[0]) && Route::has($a[1]));

    $tiles = [
        ['open_pis', __('Open proforma invoices'), 'orders.board', 'proforma_invoices.view', 'bi-receipt', ''],
        ['open_orders', __('Open order contracts'), 'supplier-orders.index', 'supplier_orders.view', 'bi-kanban', ''],
        ['late_steps', __('Late order steps'), 'supplier-orders.index', 'supplier_orders.view', 'bi-exclamation-triangle', 'alert'],
        ['containers_moving', __('Containers on the way'), 'containers.index', 'containers.view', 'bi-boxes', 'gold'],
        ['awaiting_approval', __('Payments awaiting approval'), 'payments.index', 'payments.approve', 'bi-hourglass-split', 'alert'],
        ['supplier_dues', __('Supplier payments due'), 'payments.due', 'payments.view', 'bi-calendar2-check', 'alert'],
    ];
@endphp

@section('content')
    <div class="app-hello">
        <div>
            <div class="app-hello__date">{{ $today->translatedFormat(['ar' => 'l، j F Y', 'zh_CN' => 'Y年n月j日 l'][app()->getLocale()] ?? 'l, j F Y') }}</div>
            <h1 class="h4 mb-0">{{ __('Welcome, :name', ['name' => $user->name]) }}</h1>
        </div>
        @if($actions)
            <div class="d-flex flex-wrap gap-2">
                @foreach($actions as $i => [$permission, $route, $icon, $label])
                    <a href="{{ route($route) }}" class="btn {{ $i === array_key_first($actions) ? 'btn-primary' : 'btn-light' }}"><i class="bi {{ $icon }}" aria-hidden="true"></i>{{ $label }}</a>
                @endforeach
            </div>
        @endif
    </div>

    {{-- S5 section 0: business performance, in the book currency. --}}
    @if($performance)
        @php
            $pf = $performance;
            $money = fn ($v) => \App\Services\Accounting\Decimal::format($v, 0).' '.$pf['book'];
            $changeHint = $pf['change'] === null ? __('Nothing confirmed in the same days of last month.')
                : ($pf['change'] >= 0 ? __(':percent% more than the same days of last month', ['percent' => $pf['change']]) : __(':percent% less than the same days of last month', ['percent' => abs($pf['change'])]));
        @endphp
        <h2 class="visually-hidden">{{ __('Business performance') }}</h2>
        <div class="row g-3 mb-3 app-kpis">
            <div class="col-sm-6 col-xl-4"><x-kpi :label="trans_choice('{0} Confirmed this month|{1} Confirmed this month: one PI|[2,*] Confirmed this month: :count PIs', $pf['month_count'], ['count' => $pf['month_count']])" :value="$money($pf['month'])" icon="graph-up-arrow" tone="gold" :hint="$changeHint" :href="$go('analytics.index')" /></div>
            <div class="col-sm-6 col-xl-4"><x-kpi :label="__('Confirmed this financial year')" :value="$money($pf['year'])" icon="calendar3" :hint="__('Since :date', ['date' => $pf['year_from']])" :href="$go('analytics.index')" /></div>
            @if($pf['received'] !== null)
                <div class="col-sm-6 col-xl-4"><x-kpi :label="__('Received from clients this month')" :value="$money($pf['received'])" icon="cash-coin" :href="$go('payments.index')" /></div>
            @endif
        </div>
    @endif

    @if($counts)
        <div class="row g-3 mb-4">
            @foreach($tiles as [$key, $label, $route, $permission, $icon, $tone])
                @if(array_key_exists($key, $counts) && $user->can($permission))
                    @php $alert = $tone === 'alert' && $counts[$key] > 0; @endphp
                    <div class="col-6 col-lg">
                        <a href="{{ $go($route) ?? '#' }}" class="app-card app-stat text-decoration-none h-100 {{ $alert ? 'app-stat--alert' : ($tone === 'gold' ? 'app-stat--gold' : '') }}">
                            <span class="app-stat__top">
                                <span class="app-stat__icon"><i class="bi {{ $icon }}" aria-hidden="true"></i></span>
                                <i class="bi bi-arrow-right app-stat__go" aria-hidden="true"></i>
                            </span>
                            <span class="app-stat__value">{{ $counts[$key] }}</span>
                            <span class="app-stat__label">{{ $label }}</span>
                        </a>
                    </div>
                @endif
            @endforeach
        </div>
    @endif

    {{-- S7 section 6: what is waiting on this person today. --}}
    @php
        $dayLinks = array_filter([
            $myDay['notices'] ? [route('notices.index'), 'bi-send', trans_choice('{1} One message to send|[2,*] :count messages to send', $myDay['notices'], ['count' => $myDay['notices']])] : null,
            $myDay['to_post'] ? [route('accounting.to-post.index'), 'bi-journal-check', trans_choice('{1} One item waiting to be posted|[2,*] :count items waiting to be posted', $myDay['to_post'], ['count' => $myDay['to_post']])] : null,
        ]);
    @endphp
    <section class="app-card mb-4" aria-labelledby="day-head">
        <div class="app-card__head border-bottom" id="day-head">
            <i class="bi bi-sun" aria-hidden="true"></i><span>{{ __('Your day') }}</span>
            <a href="{{ route('exceptions.index') }}" class="ms-auto small"><i class="bi bi-shield-exclamation" aria-hidden="true"></i> {{ __('Exceptions report') }}</a>
        </div>
        @if(! $dayLinks && $myDay['requests']->isEmpty())
            <p class="text-secondary small p-3 mb-0">{{ __('Nothing is waiting on you.') }}</p>
        @else
            <ul class="list-group list-group-flush">
                @foreach($dayLinks as [$href, $icon, $text])
                    <li class="list-group-item"><a href="{{ $href }}"><i class="bi {{ $icon }}" aria-hidden="true"></i> {{ $text }}</a></li>
                @endforeach
                @foreach($myDay['requests'] as $request)
                    <li class="list-group-item">
                        @php $what = __('Requested of you: :what for :item', ['what' => __(\App\Models\ServiceRequest::KINDS[$request->kind] ?? $request->kind), 'item' => trim(($request->product?->code ?? '').' '.($request->product?->name ?? ''))]); @endphp
                        @can('products.view')
                            <a href="{{ route('products.show', $request->product_id) }}#requests"><i class="bi bi-send-check" aria-hidden="true"></i> {{ $what }}</a>
                        @else
                            <i class="bi bi-send-check" aria-hidden="true"></i> {{ $what }}
                        @endcan
                        <span class="small text-secondary app-num ms-1">{{ $request->created_at?->toDateString() }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="row g-3">
        @if($seesOrders)
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="steps-head">
                    <div class="app-card__head border-bottom" id="steps-head">
                        <i class="bi bi-kanban" aria-hidden="true"></i>{{ __('Order steps due or late') }}
                        @if($go('supplier-orders.index'))<a href="{{ $go('supplier-orders.index') }}" class="ms-auto small fw-medium">{{ __('Open the board') }}</a>@endif
                    </div>
                    @if($steps->isEmpty())
                        <div class="app-panel-empty"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('Nothing is due. Every order is on track.') }}</div>
                    @else
                        <ul class="app-list">
                            @foreach($steps as $row)
                                <li class="app-list__row">
                                    <div class="app-list__main">
                                        <a href="{{ $go('supplier-orders.show', $row->order_id) ?? '#' }}" class="app-list__title app-ltr">{{ $row->order_number }}</a>
                                        <div class="app-list__sub">{{ $row->step_label }}</div>
                                    </div>
                                    <span class="app-pill {{ $row->late ? 'app-pill--late' : 'app-pill--due' }}">
                                        <i class="bi {{ $row->late ? 'bi-exclamation-triangle' : 'bi-clock' }}" aria-hidden="true"></i>
                                        {{ $row->late ? __('Late') : __('Due') }} · <span class="app-num">{{ Carbon::parse($row->due_on)->format('Y-m-d') }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        @endif

        @if($seesContainers)
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="containers-head">
                    <div class="app-card__head border-bottom" id="containers-head">
                        <i class="bi bi-boxes" aria-hidden="true"></i>{{ __('Containers arriving soon or late') }}
                        @if($go('containers.index'))<a href="{{ $go('containers.index') }}" class="ms-auto small fw-medium">{{ __('Open the board') }}</a>@endif
                    </div>
                    @if($containers->isEmpty())
                        <div class="app-panel-empty"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('No container is late or arriving soon.') }}</div>
                    @else
                        <ul class="app-list">
                            @foreach($containers as $row)
                                <li class="app-list__row">
                                    <div class="app-list__main">
                                        <a href="{{ $go('containers.show', $row->container_id) ?? '#' }}" class="app-list__title app-ltr">{{ $row->container_no ?: $row->shipment_number }}</a>
                                        <div class="app-list__sub">{{ $row->status ? \App\Models\Lookup::label('container_status', $row->status) : __('No status yet') }}</div>
                                    </div>
                                    <span class="app-pill {{ $row->late ? 'app-pill--late' : 'app-pill--info' }}">
                                        <i class="bi {{ $row->late ? 'bi-exclamation-triangle' : 'bi-geo-alt' }}" aria-hidden="true"></i>
                                        {{ $row->late ? trans_choice('{1} ETA passed yesterday|[2,*] ETA passed :days days ago', abs($row->days), ['days' => abs($row->days)]) : trans_choice('{0} Arriving today|{1} Arriving tomorrow|[2,*] Arriving in :days days', $row->days, ['days' => $row->days]) }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        @endif

        @can('crm.view')
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="tasks-head">
                    <div class="app-card__head border-bottom" id="tasks-head">
                        <i class="bi bi-check2-square" aria-hidden="true"></i>{{ __('My tasks for today') }}
                        @if($go('crm.tasks.index'))<a href="{{ $go('crm.tasks.index') }}" class="ms-auto small fw-medium">{{ __('All my tasks') }}</a>@endif
                    </div>
                    @if($tasks->isEmpty())
                        <div class="app-panel-empty"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('No tasks due today.') }}</div>
                    @else
                        <ul class="app-list">
                            @foreach($tasks as $task)
                                @php $due = Carbon::parse($task->due_on); $overdue = $due->isPast() && ! $due->isToday(); @endphp
                                <li class="app-list__row">
                                    <div class="app-list__main">
                                        <span class="app-list__title">{{ $task->title }}</span>
                                        @if($task->party_name)<div class="app-list__sub">{{ $task->party_name }}</div>@endif
                                    </div>
                                    <span class="app-pill {{ $overdue ? 'app-pill--late' : 'app-pill--due' }}">
                                        <i class="bi {{ $overdue ? 'bi-exclamation-triangle' : 'bi-calendar-event' }}" aria-hidden="true"></i>
                                        <span class="app-num">{{ $due->format('Y-m-d') }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        @endcan

        @if($releaseDocuments->isNotEmpty() || $freightBillsMissing->isNotEmpty())
            {{-- S7 2.12, 2.13: release documents to prepare before a container arrives; freight bills to record. --}}
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="container-docs-head">
                    <div class="app-card__head border-bottom" id="container-docs-head">
                        <i class="bi bi-file-earmark-text" aria-hidden="true"></i>{{ __('Container documents to prepare') }}
                    </div>
                    <ul class="app-list">
                        @foreach($releaseDocuments as $row)
                            <li class="app-list__row">
                                <div class="app-list__main">
                                    <a href="{{ route('containers.show', $row->container_id) }}#documents" class="app-list__title app-ltr">{{ $row->container_no ?: $row->shipment_number }}</a>
                                    <div class="app-list__sub">{{ __('Release documents not filed') }}</div>
                                </div>
                                <span class="app-pill {{ $row->late ? 'app-pill--late' : 'app-pill--due' }}">
                                    <i class="bi {{ $row->late ? 'bi-exclamation-triangle' : 'bi-geo-alt' }}" aria-hidden="true"></i>
                                    {{ $row->late ? trans_choice('{1} ETA passed yesterday|[2,*] ETA passed :days days ago', abs($row->days), ['days' => abs($row->days)]) : trans_choice('{0} Arriving today|{1} Arriving tomorrow|[2,*] Arriving in :days days', $row->days, ['days' => $row->days]) }}
                                </span>
                            </li>
                        @endforeach
                        @foreach($freightBillsMissing as $row)
                            <li class="app-list__row">
                                <div class="app-list__main">
                                    <a href="{{ route('containers.show', $row->container_id) }}#freight" class="app-list__title app-ltr">{{ $row->container_no ?: $row->shipment_number }}</a>
                                    <div class="app-list__sub">{{ __('The shipping agent\'s freight bill is not recorded.') }}</div>
                                </div>
                                <span class="app-pill app-pill--info">{{ \App\Models\Lookup::label('container_status', $row->status) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            </div>
        @endif

        @if($certificates->isNotEmpty())
            {{-- S7 (spec §5.10): SABER product certificates expired or expiring. --}}
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="pc-head">
                    <div class="app-card__head border-bottom" id="pc-head">
                        <i class="bi bi-patch-exclamation" aria-hidden="true"></i>{{ __('Product certificates (PC) expiring') }}
                    </div>
                    <ul class="app-list">
                        @foreach($certificates as $pc)
                            @php $expired = $pc->days_left < 0; @endphp
                            <li class="app-list__row">
                                <div class="app-list__main">
                                    <a href="{{ route('products.show', $pc->product_id) }}#certificates" class="app-list__title">{{ $pc->name }}</a>
                                    <div class="app-list__sub"><span class="app-ltr">{{ $pc->code }} · {{ $pc->number }}</span>@if($pc->client_ids) · {{ trans_choice('{1} on one client\'s open order|[2,*] on :count clients\' open orders', count($pc->client_ids), ['count' => count($pc->client_ids)]) }}@endif</div>
                                </div>
                                <span class="app-pill {{ $expired ? 'app-pill--late' : 'app-pill--due' }}">
                                    <i class="bi {{ $expired ? 'bi-exclamation-triangle' : 'bi-hourglass-split' }}" aria-hidden="true"></i>
                                    {{ $expired ? __('Expired') : trans_choice('{0} Expires today|{1} Expires tomorrow|[2,*] Expires in :count days', $pc->days_left, ['count' => $pc->days_left]) }}
                                    · <span class="app-num">{{ substr($pc->expires_on, 0, 10) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            </div>
        @endif

        @can('employees.edit')
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="docs-head">
                    <div class="app-card__head border-bottom" id="docs-head">
                        <i class="bi bi-passport" aria-hidden="true"></i>{{ __('Employee documents expiring') }}
                        <a href="{{ route('employees.index', ['documents' => 'expiring']) }}" class="ms-auto small fw-medium">{{ __('Open the employee file') }}</a>
                    </div>
                    @if($documents->isEmpty())
                        <div class="app-panel-empty"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('No residence permit, visa, passport or contract needs renewing soon.') }}</div>
                    @else
                        <ul class="app-list">
                            @foreach($documents as $doc)
                                @php $expired = $doc->days_left < 0; @endphp
                                <li class="app-list__row">
                                    <div class="app-list__main">
                                        <a href="{{ route('employees.show', $doc->employee_id) }}#documents" class="app-list__title">{{ $doc->name }}</a>
                                        <div class="app-list__sub">{{ \App\Models\Lookup::label('employee_document', $doc->kind) }}@if($doc->number) · <span class="app-ltr">{{ $doc->number }}</span>@endif</div>
                                    </div>
                                    <span class="app-pill {{ $expired ? 'app-pill--late' : 'app-pill--due' }}">
                                        <i class="bi {{ $expired ? 'bi-exclamation-triangle' : 'bi-hourglass-split' }}" aria-hidden="true"></i>
                                        {{ $expired ? __('Expired') : trans_choice('{0} Expires today|{1} Expires tomorrow|[2,*] Expires in :count days', $doc->days_left, ['count' => $doc->days_left]) }}
                                        · <span class="app-num">{{ substr($doc->expires_on, 0, 10) }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        @endcan

        @can('leave.approve')
            <div class="col-xl-6">
                <section class="app-card h-100" aria-labelledby="leave-head">
                    <div class="app-card__head border-bottom" id="leave-head">
                        <i class="bi bi-calendar-check" aria-hidden="true"></i>{{ __('Leave to decide') }}
                        <a href="{{ route('leave.index', ['tab' => 'requests']) }}" class="ms-auto small fw-medium">{{ __('All leave requests') }}</a>
                    </div>
                    @if($pendingLeave->isEmpty())
                        <div class="app-panel-empty"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('No leave request is waiting for you.') }}</div>
                    @else
                        <ul class="app-list">
                            @foreach($pendingLeave as $request)
                                <li class="app-list__row">
                                    <div class="app-list__main">
                                        <span class="app-list__title">{{ $request->employee?->name }}</span>
                                        <div class="app-list__sub">{{ \App\Models\Lookup::label('leave_type', $request->leave_type) }} · <span class="app-num">{{ $request->starts_on->format('Y-m-d') }}</span> → <span class="app-num">{{ $request->ends_on->format('Y-m-d') }}</span></div>
                                    </div>
                                    <span class="app-pill app-pill--due"><span class="app-num">{{ rtrim(rtrim((string) $request->days, '0'), '.') }}</span>&nbsp;{{ __('days') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        @endcan
    </div>

    @if(! $counts && ! $seesOrders && ! $seesContainers && ! $user->can('crm.view') && ! $user->can('employees.edit') && ! $user->can('leave.approve'))
        <div class="app-card app-empty">
            <i class="bi bi-person-lock" aria-hidden="true"></i>
            <p class="mb-0">{{ __('Nothing here yet. Ask a manager to give you a role, and your screens will appear in the menu.') }}</p>
        </div>
    @endif
@endsection
