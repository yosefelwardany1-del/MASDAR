@extends('layouts.app')

@section('title', __('Supplier payments due'))

@php
    use App\Services\Accounting\Decimal;
    use App\Services\Finance\MoneyFormat;
    use Illuminate\Support\Facades\Route;
    use Illuminate\Support\HtmlString;

    $fig = fn ($v, ?string $unit = null) => new HtmlString(
        '<span class="app-num app-fig">'.e(MoneyFormat::amount($v)).'</span>'.($unit ? '<span class="app-unit">'.e($unit).'</span>' : '')
    );
    $today = now()->toDateString();
    $refusedPay = $errors->has('orders') || $errors->has('money_account_id') || $errors->has('paid_on') || collect($errors->keys())->contains(fn ($k) => str_starts_with($k, 'amounts.'));
    $chosen = collect(old('orders', []))->map(fn ($id) => (int) $id)->all();
@endphp

@section('content')
<x-page-header :title="__('Supplier payments due')" :subtitle="__('What each order contract owes its factory: the goods received, due their payment term after the receipt, and the expenses the supplier paid. What is paid settles the oldest first.')" />

@include('payments._nav', ['active' => 'due'])

<form method="GET" class="app-filterbar" role="search" aria-label="{{ __('Filter the payments due') }}">
    <div class="app-filterbar__field app-filterbar__field--wide">
        <label class="form-label" for="f-supplier">{{ __('Supplier') }}</label>
        <select name="supplier_id" id="f-supplier" class="form-select form-select-sm">
            <option value="">{{ __('All suppliers') }}</option>
            @foreach($suppliers as $s)
                <option value="{{ $s->id }}" @selected($filters['supplier_id'] === $s->id)>{{ $s->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="app-filterbar__field app-filterbar__field--narrow">
        <label class="form-label" for="f-currency">{{ __('Currency') }}</label>
        <select name="currency" id="f-currency" class="form-select form-select-sm">
            <option value="">{{ __('All') }}</option>
            @foreach($currencies as $code => $name)
                <option value="{{ $code }}" @selected($filters['currency'] === $code)>{{ $code }}</option>
            @endforeach
        </select>
    </div>
    <div class="app-filterbar__field app-filterbar__field--narrow">
        <label class="form-label" for="f-by">{{ __('Due by') }}</label>
        <input type="date" name="by" id="f-by" value="{{ $filters['by'] }}" class="form-control form-control-sm">
    </div>
    <div class="app-filterbar__check">
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="all" value="1" id="f-all" @checked($filters['all'])>
            <label class="form-check-label small" for="f-all">{{ __('Also what falls due later') }}</label>
        </div>
    </div>
    <div class="app-filterbar__actions">
        <button class="btn btn-sm btn-primary"><i class="bi bi-funnel" aria-hidden="true"></i>{{ __('Filter') }}</button>
        <a href="{{ route('payments.due') }}" class="btn btn-sm btn-light">{{ __('Clear') }}</a>
    </div>
</form>

@if($totals->isNotEmpty())
    <div class="row g-3 mb-3 app-kpis">
        @foreach($totals as $currency => $t)
            <div class="col-sm-6 col-xl-4">
                <x-kpi :label="__('Due by :date', ['date' => $filters['by']]).' ('.$currency.')'" :value="$fig($t['due'])" icon="calendar2-check" tone="gold"
                       :hint="__('Not paid in all: :amount', ['amount' => MoneyFormat::amount($t['outstanding']).' '.$currency])" />
            </div>
        @endforeach
    </div>
@endif

<form method="POST" action="{{ route('payments.due.pay') }}" enctype="multipart/form-data" id="pay-due">
    @csrf
    <input type="hidden" name="supplier_id" value="{{ $filters['supplier_id'] }}">
    <input type="hidden" name="currency" value="{{ $filters['currency'] }}">

    <x-section :title="__('Order contracts with payments due')" icon="list-check" flush
               :subtitle="trans_choice('{0} none|{1} one order contract|[2,*] :count order contracts', $rows->count(), ['count' => $rows->count()])">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    @if($mayPay)<th scope="col"><span class="visually-hidden">{{ __('Pay') }}</span></th>@endif
                    <th scope="col">{{ __('Order contract') }} <span class="fw-normal">· {{ __('Supplier') }}</span></th>
                    <th scope="col" class="text-end">{{ __('Goods received') }}</th>
                    <th scope="col" class="text-end">{{ __('Their expenses') }}</th>
                    <th scope="col" class="text-end">{{ __('Paid and credited') }}</th>
                    <th scope="col" class="text-end">{{ __('Due by the date') }}</th>
                    <th scope="col" class="text-end">{{ __('Due later') }}</th>
                    <th scope="col">{{ __('First due') }}</th>
                    @if($mayPay)<th scope="col" class="text-end">{{ __('Pay now') }}</th>@endif
                </tr></thead>
                <tbody>
                @forelse($rows as $row)
                    @php $id = $row->order->id; $field = 'amounts.'.$id; @endphp
                    <tr>
                        @if($mayPay)
                            <td>
                                <input class="form-check-input" type="checkbox" name="orders[]" value="{{ $id }}" id="pay-{{ $id }}"
                                       @checked(in_array($id, $chosen, true)) aria-label="{{ __('Pay order contract :number', ['number' => $row->order->number]) }}">
                            </td>
                        @endif
                        <td>
                            @if(Route::has('supplier-orders.show'))<a href="{{ route('supplier-orders.show', $row->order) }}" class="app-ltr fw-semibold">{{ $row->order->number }}</a>@else<span class="app-ltr fw-semibold">{{ $row->order->number }}</span>@endif
                            <div class="small text-muted">{{ $row->supplier?->name }} · {{ trans_choice('{0} paid on receipt|{1} paid one day after receipt|[2,*] paid :count days after receipt', (int) ($row->order->payment_days ?? 0), ['count' => (int) ($row->order->payment_days ?? 0)]) }}</div>
                        </td>
                        <td class="text-end text-nowrap">{{ $fig($row->received, $row->currency) }}</td>
                        <td class="text-end text-nowrap">{{ Decimal::isPositive($row->expenses) ? $fig($row->expenses, $row->currency) : '—' }}</td>
                        <td class="text-end text-nowrap">{{ $fig($row->settled, $row->currency) }}</td>
                        <td class="text-end text-nowrap fw-semibold">{{ $fig($row->due, $row->currency) }}</td>
                        <td class="text-end text-nowrap">{{ Decimal::isPositive($row->later) ? $fig($row->later, $row->currency) : '—' }}</td>
                        <td class="text-nowrap">
                            <span class="app-num">{{ $row->first_due_on }}</span>
                            @if($row->days_late > 0)
                                <div><x-status tone="late">{{ trans_choice('{1} one day late|[2,*] :count days late', $row->days_late, ['count' => $row->days_late]) }}</x-status></div>
                            @elseif($row->first_due_on === $today)
                                <div><x-status tone="due">{{ __('Due today') }}</x-status></div>
                            @endif
                        </td>
                        @if($mayPay)
                            <td class="text-end" style="min-inline-size: 9rem">
                                <label class="visually-hidden" for="amount-{{ $id }}">{{ __('Amount to pay on :number', ['number' => $row->order->number]) }}</label>
                                <div class="input-group input-group-sm">
                                    <input type="text" inputmode="decimal" name="amounts[{{ $id }}]" id="amount-{{ $id }}"
                                           value="{{ old($field, Decimal::isPositive($row->due) ? bcadd($row->due, '0', 2) : '') }}"
                                           class="form-control text-end app-num @error($field) is-invalid @enderror" @error($field) aria-describedby="amount-{{ $id }}-error" @enderror>
                                    <span class="input-group-text">{{ $row->currency }}</span>
                                    @error($field)<div class="invalid-feedback text-start" id="amount-{{ $id }}-error">{{ $message }}</div>@enderror
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $mayPay ? 9 : 7 }}" class="p-0">
                        <x-empty icon="calendar2-check" :title="__('Nothing is due to suppliers.')" :text="$filters['all'] ? __('Every order contract with goods received is paid in full.') : __('Nothing falls due by this date. Tick “Also what falls due later” to see the rest.')" />
                    </td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-section>

    @if($mayPay && $rows->isNotEmpty())
        <x-section :title="__('Pay the ticked order contracts')" icon="cash-coin" class="mt-4">
            <p class="app-note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>{{ __('One payment per order contract, from one account, with the same date, reference and proof. Each supplier is told what was paid in one notice.') }}@if($approvalRequired) {{ __('They count, and the suppliers are told, once a manager approves them.') }}@endif</span></p>
            @error('orders')<div class="alert alert-danger py-2" role="alert">{{ $message }}</div>@enderror
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="pay-account">{{ __('Paid from') }}</label>
                    <select name="money_account_id" id="pay-account" class="form-select @error('money_account_id') is-invalid @enderror" required>
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach($accounts as $account)
                            <option value="{{ $account->id }}" @selected((int) old('money_account_id') === $account->id)>{{ $account->label() }}</option>
                        @endforeach
                    </select>
                    @error('money_account_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="pay-date">{{ __('Paid on') }}</label>
                    <input type="date" name="paid_on" id="pay-date" value="{{ old('paid_on', $today) }}" max="{{ $today }}" class="form-control @error('paid_on') is-invalid @enderror" required>
                    @error('paid_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="pay-reference">{{ __('Reference') }}</label>
                    <input type="text" name="reference" id="pay-reference" value="{{ old('reference') }}" maxlength="120" class="form-control @error('reference') is-invalid @enderror">
                    @error('reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-7">
                    <label class="form-label" for="pay-note">{{ __('Note') }}</label>
                    <input type="text" name="note" id="pay-note" value="{{ old('note') }}" maxlength="2000" class="form-control @error('note') is-invalid @enderror">
                    @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="pay-files">{{ __('Proof of payment') }}</label>
                    <input type="file" name="files[]" id="pay-files" multiple class="form-control @error('files') is-invalid @enderror @error('files.*') is-invalid @enderror">
                    @error('files')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @error('files.*')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="mt-3">
                <button class="btn btn-primary"><i class="bi bi-check2" aria-hidden="true"></i>{{ __('Pay the ticked order contracts') }}</button>
            </div>
        </x-section>
    @endif
</form>
@endsection
