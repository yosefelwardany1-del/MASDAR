{{-- Expenses at receipt (spec §5.10, S7 2.6) or at loading (S7 2.10): delivery, packing, labels,
     labour, with who paid. Params: $expenses, and either $fixedOrder (the order page) or $orderOptions
     (the goods received screen); for a loading, $fixedContainer and $orderOptions (the orders booked on
     its shipment, optional unless the supplier paid); plus OperationExpenseController::formData().
     The form's errors show only when it was the one sent (_form = expense). --}}
@php
    $loading = isset($fixedContainer);
    $mine = old('_form') === 'expense';
    $err = fn (string $f) => $mine && $errors->has($f) ? 'is-invalid' : '';
    $kinds = \App\Models\Lookup::options('operation_expense');
    $currencies = array_keys(\App\Models\Lookup::options('currency'));
    $paidBy = $mine ? old('paid_by', 'supplier') : 'supplier';
@endphp
<x-section :title="$loading ? __('Expenses at loading') : __('Expenses at receipt')" icon="truck-flatbed" flush class="mt-3" id="expenses"
           :subtitle="$loading ? __('Labour and other costs of the loading, with who paid. A factory loading an FOB order may pay them: they are owed to it.') : __('Delivery, packing, labels and labour, with who paid. The supplier\'s are owed to them; the office\'s are payments with their proof.')">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th>{{ __('Date') }}</th>@if(! isset($fixedOrder))<th>{{ __('Order contract') }}</th>@endif<th>{{ __('For') }}</th>
                <th class="text-end">{{ __('Amount') }}</th><th>{{ __('Paid by') }}</th><th>{{ __('By') }}</th><th><span class="visually-hidden">{{ __('Actions') }}</span></th>
            </tr></thead>
            <tbody>
            @forelse($expenses as $expense)
                <tr @class(['text-muted' => $expense->isVoid()])>
                    <td class="app-num">{{ $expense->incurred_on?->format('Y-m-d') }}</td>
                    @if(! isset($fixedOrder))<td class="app-ltr">{{ $expense->supplierOrder?->number }}</td>@endif
                    <td>{{ $expense->kindLabel() }}@if($expense->description)<div class="small text-muted">{{ $expense->description }}</div>@endif</td>
                    <td class="app-num text-end">{{ \App\Services\SupplierOrders\Quantity::money($expense->amount) }} <span class="app-ltr">{{ $expense->currency }}</span></td>
                    <td>
                        {{ $expense->paidByLabel() }}
                        @if($expense->payment)
                            <div class="small">@can('payments.view')<a href="{{ route('payments.show', $expense->payment) }}" class="app-ltr">{{ $expense->payment->number }}</a>@else<span class="app-ltr">{{ $expense->payment->number }}</span>@endcan</div>
                        @endif
                    </td>
                    <td class="small">{{ $expense->creator?->name }}</td>
                    <td class="text-end">
                        @if($expense->isVoid())
                            <x-status tone="neutral" icon="slash-circle">{{ __('Voided') }}</x-status>
                            <div class="small text-muted">{{ $expense->void_reason }}</div>
                        @elseif($mayRecordExpense)
                            <details class="app-fu-disclosure">
                                <summary class="btn btn-sm btn-link">{{ __('Void') }}</summary>
                                <form method="POST" action="{{ route('operation-expenses.void', $expense) }}" class="d-flex gap-1 mt-1">
                                    @csrf
                                    <label class="visually-hidden" for="void-{{ $expense->id }}">{{ __('Reason') }}</label>
                                    <input id="void-{{ $expense->id }}" name="reason" required maxlength="2000" class="form-control form-control-sm" placeholder="{{ __('Why it is voided') }}">
                                    <button class="btn btn-sm btn-outline-danger">{{ __('Void') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="p-0"><div class="app-panel-empty"><i class="bi bi-inbox" aria-hidden="true"></i>{{ __('No expense recorded yet.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($mayRecordExpense)
        <details class="app-section__body border-top" @if($mine) open @endif>
            <summary class="btn btn-sm btn-outline-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Record an expense') }}</summary>
            <form method="POST" action="{{ route('operation-expenses.store') }}" enctype="multipart/form-data" class="row g-2 mt-2">
                @csrf
                <input type="hidden" name="_form" value="expense">
                @if($loading)
                    <input type="hidden" name="stage" value="loading">
                    <input type="hidden" name="container_id" value="{{ $fixedContainer->id }}">
                    @if($mine)@error('container_id')<div class="col-12 text-danger small">{{ $message }}</div>@enderror @endif
                @endif
                @if(isset($fixedOrder))
                    <input type="hidden" name="supplier_order_id" value="{{ $fixedOrder->id }}">
                @else
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="ex-order">{{ __('Order contract') }} @unless($loading)<span class="app-fu-req" aria-hidden="true">*</span>@endunless</label>
                        <select id="ex-order" name="supplier_order_id" @unless($loading) required @endunless class="form-select form-select-sm {{ $err('supplier_order_id') }}" @if($loading) aria-describedby="ex-order-help" @endif>
                            <option value="">{{ $loading ? __('The whole container') : __('Choose…') }}</option>
                            @foreach($orderOptions as $o)
                                <option value="{{ $o->id }}" @selected($mine && (int) old('supplier_order_id') === $o->id)>{{ $o->number }}</option>
                            @endforeach
                        </select>
                        @if($loading)<div class="form-text" id="ex-order-help">{{ __('When the factory paid, choose its order contract.') }}</div>@endif
                        @if($mine)@error('supplier_order_id')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                    </div>
                @endif
                <div class="col-6 col-md-4">
                    <label class="form-label" for="ex-kind">{{ __('For') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                    <select id="ex-kind" name="kind" required class="form-select form-select-sm {{ $err('kind') }}">
                        @foreach($kinds as $code => $label)
                            <option value="{{ $code }}" @selected($mine && old('kind') === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @if($mine)@error('kind')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="ex-date">{{ __('Date') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                    <input id="ex-date" type="date" name="incurred_on" required max="{{ now()->toDateString() }}" class="form-control form-control-sm {{ $err('incurred_on') }}" value="{{ $mine ? old('incurred_on') : now()->toDateString() }}">
                    @if($mine)@error('incurred_on')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                </div>
                <div class="col-12 col-md-8">
                    <label class="form-label" for="ex-desc">{{ __('Description') }}</label>
                    <input id="ex-desc" name="description" maxlength="255" class="form-control form-control-sm {{ $err('description') }}" value="{{ $mine ? old('description') : '' }}">
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="ex-amount">{{ __('Amount') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                    <input id="ex-amount" type="number" name="amount" required step="0.01" min="0.01" class="form-control form-control-sm {{ $err('amount') }}" dir="ltr" value="{{ $mine ? old('amount') : '' }}">
                    @if($mine)@error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                </div>
                <fieldset class="col-12">
                    <legend class="form-label mb-1">{{ __('Paid by') }} <span class="app-fu-req" aria-hidden="true">*</span></legend>
                    @foreach(\App\Models\OperationExpense::PAID_BY as $code => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input {{ $err('paid_by') }}" type="radio" name="paid_by" value="{{ $code }}" id="ex-paid-{{ $code }}" @checked($paidBy === $code) @disabled($code === 'office' && ! $mayPayExpense)>
                            <label class="form-check-label" for="ex-paid-{{ $code }}">{{ __($label) }}</label>
                        </div>
                    @endforeach
                    @if($mine)@error('paid_by')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                    @unless($mayPayExpense)<div class="form-text">{{ __('An expense the office paid is a payment: someone who records payments enters it.') }}</div>@endunless
                </fieldset>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="ex-currency">{{ __('Currency (when the supplier paid)') }}</label>
                    <select id="ex-currency" name="currency" class="form-select form-select-sm {{ $err('currency') }}">
                        @foreach($currencies as $code)
                            <option value="{{ $code }}" @selected(($mine ? old('currency') : ($fixedOrder->currency ?? 'CNY')) === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                    @if($mine)@error('currency')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                </div>
                @if($mayPayExpense)
                    <div class="col-12"><div class="app-fu-panel-title mt-2">{{ __('When the office paid: the payment and its proof') }}</div></div>
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="ex-account">{{ __('Paid from') }}</label>
                        <select id="ex-account" name="money_account_id" class="form-select form-select-sm {{ $err('money_account_id') }}">
                            <option value="">{{ __('Choose…') }}</option>
                            @foreach($expenseAccounts as $account)
                                <option value="{{ $account->id }}" @selected($mine && (int) old('money_account_id') === $account->id)>{{ $account->label() }}</option>
                            @endforeach
                        </select>
                        @if($mine)@error('money_account_id')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="ex-counter">{{ __('Booked to') }}</label>
                        <select id="ex-counter" name="counter_account_id" class="form-select form-select-sm {{ $err('counter_account_id') }}">
                            @foreach($expenseCounters as $account)
                                <option value="{{ $account->id }}" @selected(($mine ? (int) old('counter_account_id') : (int) $expenseCounterDefault) === $account->id)>{{ $account->label() }}</option>
                            @endforeach
                        </select>
                        @if($mine)@error('counter_account_id')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="ex-ref">{{ __('How it was paid, and its reference') }}</label>
                        <input id="ex-ref" name="reference" maxlength="120" class="form-control form-control-sm {{ $err('reference') }}" value="{{ $mine ? old('reference') : '' }}">
                        @if($mine)@error('reference')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="ex-proof">{{ __('Proof of payment') }}</label>
                        <input id="ex-proof" type="file" name="proof" class="form-control form-control-sm {{ $err('proof') }}">
                        @if($mine)@error('proof')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                    </div>
                @endif
                <div class="col-12"><button class="btn btn-sm btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i>{{ __('Record the expense') }}</button></div>
            </form>
        </details>
    @endif
</x-section>
