@extends('merchant.layout')

@section('title', 'Settings — Xero')
@section('page-title', 'Settings')
@section('page-subtitle', 'Manage your account and business details')

@section('content')

@include('merchant.settings._tabs')

{{-- Success and error messages are shown by the layout. --}}
@if($problem)
<div class="alert-error mb-5 flex items-center gap-3">
    <i class="fas fa-exclamation-circle text-red-500"></i> Xero said: {{ $problem }}
</div>
@endif

@php
    $connected = $connection && $connection->tenant_id && $connection->status !== 'disconnected';
@endphp

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
<div class="lg:col-span-2 space-y-6">

    {{-- 1. Not connected --}}
    @if(!$connection || $connection->status === 'disconnected')
    <div class="card p-6">
        <h3 class="text-base font-semibold text-gray-800 mb-2">Send your payments to Xero</h3>
        <p class="text-sm text-gray-600 mb-3">
            Connect your Xero organisation and every payment Edfundo Pay confirms is recorded in Xero for you, in the bank account you choose,
            with the payer as the contact. A payment for an invoice that Edfundo Pay created in Xero is recorded against that invoice, which Xero then shows as paid.
            Any other payment is recorded as received money. When the deposit appears in your Xero bank feed, Xero offers the entry as a match.
        </p>
        <ul class="text-sm text-gray-600 list-disc pl-5 mb-5 space-y-1">
            <li>Only payments confirmed after you finish setting this up are sent.</li>
            <li>Your Xero organisation must use {{ config('xero.currency') }}.</li>
            <li>You can disconnect at any time.</li>
        </ul>
        <a href="{{ route('merchant.integrations.xero.connect') }}" class="btn-primary"><i class="fas fa-plug"></i> Connect Xero</a>
    </div>

    {{-- 2. Signed in, several organisations to choose from --}}
    @elseif($connection->status === 'pending')
    <div class="card p-6">
        <h3 class="text-base font-semibold text-gray-800 mb-2">Which organisation?</h3>
        <p class="text-sm text-gray-600 mb-4">You shared more than one Xero organisation. Choose the one that should receive these payments.</p>
        @if($organisations)
        <form method="POST" action="{{ route('merchant.integrations.xero.organisation') }}" class="flex items-center gap-3">
            @csrf
            <select name="tenant_id" class="form-input" required>
                @foreach($organisations as $org)
                    <option value="{{ $org['tenantId'] }}">{{ $org['tenantName'] }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn-primary flex-shrink-0">Use this one</button>
        </form>
        @else
        <a href="{{ route('merchant.integrations.xero.connect') }}" class="btn-secondary">Sign in to Xero again</a>
        @endif
    </div>

    {{-- 3. Connected --}}
    @else
    @if($connection->status === 'needs_reconnect')
    <div class="card p-5" style="border-color:#fcd34d;">
        <div class="flex items-center justify-between gap-4">
            <p class="text-sm text-gray-700">
                <i class="fas fa-exclamation-triangle text-amber-500"></i>
                Xero has stopped accepting this connection. Payments are being kept and will be sent as soon as you reconnect.
            </p>
            <a href="{{ route('merchant.integrations.xero.connect') }}" class="btn-primary flex-shrink-0">Reconnect Xero</a>
        </div>
    </div>
    @endif

    @if($connection->base_currency && $connection->base_currency !== config('xero.currency'))
    <div class="card p-5" style="border-color:#fca5a5;">
        <p class="text-sm text-gray-700">
            <i class="fas fa-exclamation-circle text-red-500"></i>
            This Xero organisation uses {{ $connection->base_currency }}. Edfundo Pay takes payments in {{ config('xero.currency') }},
            so payments cannot be sent to it. Disconnect and connect an {{ config('xero.currency') }} organisation.
        </p>
    </div>
    @endif

    <div class="card p-6">
        <div class="flex items-start justify-between gap-4 mb-1">
            <div>
                <h3 class="text-base font-semibold text-gray-800">{{ $connection->tenant_name ?: 'Xero organisation' }}</h3>
                <p class="text-xs text-gray-400 mt-0.5">
                    @if($connection->last_posted_at)
                        Last payment sent {{ $connection->last_posted_at->dubai()->format('d M Y, H:i') }}
                    @else
                        No payments sent yet
                    @endif
                </p>
            </div>
            @if($connection->status === 'active')
                <span class="badge-success">Connected</span>
            @else
                <span class="badge-warning">{{ $connection->statusLabel() }}</span>
            @endif
        </div>
    </div>

    @if($accounts)
    <form method="POST" action="{{ route('merchant.integrations.xero.settings') }}" class="card p-6">
        @csrf
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-4">Where payments are recorded</h3>

        <div class="mb-5">
            <label class="form-label" for="bank_account_id">Bank account</label>
            <select name="bank_account_id" id="bank_account_id" class="form-input" required>
                <option value="">Choose a bank account…</option>
                @foreach($accounts['banks'] as $bank)
                    <option value="{{ $bank['id'] }}" {{ old('bank_account_id', $connection->bank_account_id) === $bank['id'] ? 'selected' : '' }}>
                        {{ $bank['name'] }}@if($bank['code']) ({{ $bank['code'] }})@endif
                    </option>
                @endforeach
            </select>
            <p class="text-xs text-gray-400 mt-1">The Xero bank account your Edfundo Pay money is paid into, so the bank feed can match it.</p>
            @if(empty($accounts['banks']))
                <p class="text-xs text-red-500 mt-1">No active {{ config('xero.currency') }} bank accounts were found in this Xero organisation. Add one in Xero first.</p>
            @endif
        </div>

        <div class="mb-5">
            <label class="form-label" for="default_account_code">Income account</label>
            <select name="default_account_code" id="default_account_code" class="form-input" required>
                <option value="">Choose an income account…</option>
                @foreach($accounts['income'] as $acc)
                    <option value="{{ $acc['code'] }}" {{ (string) old('default_account_code', $connection->default_account_code) === (string) $acc['code'] ? 'selected' : '' }}>
                        {{ $acc['code'] }} — {{ $acc['name'] }}
                    </option>
                @endforeach
            </select>
            <p class="text-xs text-gray-400 mt-1">Used for every payment unless a product below has its own. Payments are recorded with no VAT; check the treatment with your accountant.</p>
        </div>

        @if($products->isNotEmpty())
        <div class="mb-5">
            <p class="form-label">Different income account for a product <span class="text-gray-400 font-normal">(optional)</span></p>
            <div class="space-y-2">
                @foreach($products as $product)
                <div class="flex items-center gap-3">
                    <span class="text-sm text-gray-700 flex-1 truncate">{{ $product->name }}</span>
                    <select name="product_account[{{ $product->id }}]" class="form-input text-sm" style="max-width:260px;">
                        <option value="">Use the default</option>
                        @foreach($accounts['income'] as $acc)
                            <option value="{{ $acc['code'] }}" {{ (string) old("product_account.{$product->id}", $product->xero_account_code) === (string) $acc['code'] ? 'selected' : '' }}>
                                {{ $acc['code'] }} — {{ $acc['name'] }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        <div class="flex items-center gap-4">
            <button type="submit" class="btn-primary">Save</button>
            <a href="{{ route('merchant.integrations.xero', ['refresh' => 1]) }}" class="text-xs text-gray-400 hover:text-blue-600">Reload my Xero accounts</a>
        </div>
        @if(!$connection->isConfigured())
            <p class="text-xs text-amber-600 mt-3">Payments are not sent to Xero until a bank account and an income account are saved.</p>
        @endif
    </form>
    @endif

    {{-- Test invoice --}}
    @if($connection->isConfigured() && $connection->isActive())
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-1">Try an invoice in Xero</h3>
        <p class="text-xs text-gray-400 mb-4">
            Creates a payment link for a test payer and an invoice for it in Xero, with the link on the invoice.
            Open the invoice in Xero, send it to yourself and see how the link looks. If you pay the link, the payment is recorded against that invoice.
        </p>

        @if(!$connection->canInvoice())
            <div class="flex items-center justify-between gap-4">
                <p class="text-sm text-gray-600"><i class="fas fa-info-circle text-blue-500"></i> Reconnect Xero once so it can allow invoices. Your settings are kept.</p>
                <a href="{{ route('merchant.integrations.xero.connect') }}" class="btn-primary flex-shrink-0">Reconnect Xero</a>
            </div>
        @else
            <form method="POST" action="{{ route('merchant.integrations.xero.test-invoice') }}" class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                @csrf
                <div>
                    <label class="form-label" for="ti_name">Payer name</label>
                    <input type="text" name="name" id="ti_name" class="form-input" value="{{ old('name') }}" required>
                </div>
                <div>
                    <label class="form-label" for="ti_email">Payer email</label>
                    <input type="email" name="email" id="ti_email" class="form-input" value="{{ old('email') }}" required>
                </div>
                <div>
                    <label class="form-label" for="ti_amount">Amount (AED)</label>
                    <input type="number" step="0.01" min="1" name="amount" id="ti_amount" class="form-input" value="{{ old('amount', '100') }}" required>
                </div>
                <div class="sm:col-span-3">
                    <button type="submit" class="btn-primary">Create invoice in Xero</button>
                </div>
            </form>
        @endif

        @if($testInvoices->isNotEmpty())
        <table class="w-full mt-5">
            <thead>
                <tr class="text-left text-xs text-gray-400 uppercase tracking-wide">
                    <th class="py-2 font-semibold">Invoice</th>
                    <th class="py-2 font-semibold">Amount</th>
                    <th class="py-2 font-semibold">Pay link</th>
                </tr>
            </thead>
            <tbody>
            @foreach($testInvoices as $row)
                <tr class="border-t border-gray-100">
                    <td class="py-2 text-sm">
                        <a href="{{ $row->xeroUrl() }}" target="_blank" rel="noopener" class="font-medium text-gray-800 hover:text-blue-600">{{ $row->xero_invoice_number ?: 'Open in Xero' }}</a>
                    </td>
                    <td class="py-2 text-sm text-gray-700">AED {{ number_format($row->amount, 2) }}</td>
                    <td class="py-2 text-sm">
                        @if($row->invoice)
                            <a href="{{ route('public.invoice.show', $row->invoice->uuid) }}" target="_blank" rel="noopener" class="text-xs text-blue-600">Open the pay page</a>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
    @endif

    {{-- Pay now button --}}
    @if($connection->isConfigured() && $connection->isActive() && $connection->canInvoice())
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-1">"Pay now" button on your Xero invoices</h3>
        <p class="text-xs text-gray-400 mb-3">Add this once in Xero and each invoice gets a button that takes the payer to their own payment page.</p>
        <div class="flex items-center gap-2">
            <input type="text" readonly id="xero-pay-url" class="form-input text-xs flex-1" value="{{ $connection->payNowUrl() }}" onclick="this.select()">
            <button type="button" id="xero-pay-copy" class="btn-secondary text-sm flex-shrink-0"><i class="fas fa-copy"></i> Copy</button>
        </div>
        <ol class="text-xs text-gray-500 list-decimal pl-5 mt-3 space-y-1">
            <li>In Xero go to Settings, Sales and then Online payment services.</li>
            <li>Scroll down and click <strong>Add another online payment option</strong>.</li>
            <li>Select <strong>Custom payment URL</strong> and click Continue.</li>
            <li>Enter the account name <strong>Edfundo Pay</strong>, paste the address above exactly as it is (including the square brackets), enter <strong>Pay by Bank</strong> as the Pay now button text, and click Save.</li>
            <li>Back in Settings, Sales, Online payment services, select <strong>Connected services</strong> at the top and click <strong>Manage themes</strong>.</li>
            <li>Next to the invoice theme you use, choose <strong>Edfundo Pay</strong> from the drop-down and click Save. Until you do this the button does not appear on invoices.</li>
        </ol>
        <form method="POST" action="{{ route('merchant.integrations.xero.pay-button') }}" class="mt-4 flex items-center gap-3">
            @csrf
            @if($connection->pay_button_confirmed_at)
                <input type="hidden" name="confirmed" value="0">
                <span class="badge-success"><i class="fas fa-check"></i> Added, confirmed {{ $connection->pay_button_confirmed_at->dubai()->format('d M Y') }}</span>
                <button type="submit" class="text-xs text-gray-400 hover:text-blue-600">Undo</button>
            @else
                <input type="hidden" name="confirmed" value="1">
                <button type="submit" class="btn-secondary text-sm">I have added the button in Xero</button>
                <span class="text-xs text-gray-400">Invoices are only created in Xero once you confirm this.</span>
            @endif
        </form>
        <script>
            document.getElementById('xero-pay-copy').addEventListener('click', function () {
                var box = document.getElementById('xero-pay-url');
                var button = this;
                var done = function () {
                    button.innerHTML = '<i class="fas fa-check"></i> Copied';
                    setTimeout(function () { button.innerHTML = '<i class="fas fa-copy"></i> Copy'; }, 2000);
                };
                box.select();
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(box.value).then(done);
                } else {
                    document.execCommand('copy');
                    done();
                }
            });
        </script>
    </div>
    @endif

    {{-- Recent payments --}}
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-700">Recent payments sent to Xero</h3>
            @if($attention > 0)
                <span class="badge-warning">{{ $attention }} need attention</span>
            @endif
        </div>
        @if($postings->isEmpty())
            <p class="text-sm text-gray-400 px-6 py-8 text-center">Nothing yet. Payments appear here a minute after they are confirmed.</p>
        @else
        <table class="w-full">
            <thead>
                <tr class="text-left text-xs text-gray-400 uppercase tracking-wide">
                    <th class="px-6 py-2 font-semibold">Payment</th>
                    <th class="py-2 font-semibold">Amount</th>
                    <th class="py-2 font-semibold">Status</th>
                    <th class="py-2 pr-6"></th>
                </tr>
            </thead>
            <tbody>
            @foreach($postings as $posting)
                <tr class="border-t border-gray-100">
                    <td class="px-6 py-3 text-sm">
                        <a href="{{ route('merchant.payments.show', $posting->app_user_payment_id) }}" class="font-medium text-gray-800 hover:text-blue-600">#{{ $posting->app_user_payment_id }}</a>
                        <div class="text-xs text-gray-400">{{ $posting->payment?->customer_name }}</div>
                    </td>
                    <td class="py-3 text-sm text-gray-700">AED {{ number_format($posting->amount, 2) }}</td>
                    <td class="py-3 text-sm">
                        @if($posting->status === 'posted')
                            <span class="badge-success">{{ $posting->statusLabel() }}</span>
                        @elseif($posting->status === 'pending')
                            <span class="badge-muted">{{ $posting->statusLabel() }}</span>
                        @else
                            <span class="badge-warning">{{ $posting->statusLabel() }}</span>
                        @endif
                        @if($posting->last_error && $posting->status !== 'posted')
                            <div class="text-xs text-gray-500 mt-1">{{ $posting->last_error }}</div>
                        @endif
                    </td>
                    <td class="py-3 pr-6 text-right">
                        @if($posting->canRetry())
                        <form method="POST" action="{{ route('merchant.integrations.xero.retry', $posting->id) }}">
                            @csrf
                            <button type="submit" class="text-xs font-medium text-gray-500 hover:text-blue-600">Try again</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
    @endif

</div>

{{-- Right column --}}
<div class="space-y-6">
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-3">How it works</h3>
        <ol class="text-sm text-gray-600 list-decimal pl-5 space-y-2">
            <li>A customer pays by bank and the payment is confirmed.</li>
            <li>Within a minute it is recorded in Xero, with the customer as the contact: against their invoice if Edfundo Pay created one in Xero (Xero then shows it as paid), otherwise as received money.</li>
            <li>When your bank feed brings in the deposit, Xero offers the entry as the match for you to approve.</li>
        </ol>
        <p class="text-xs text-gray-400 mt-4">Payments still awaiting bank confirmation are not sent until they are confirmed.</p>
    </div>

    @if($connected)
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-3">Disconnect</h3>
        <p class="text-xs text-gray-500 mb-3">Stops sending payments to Xero. Entries already in Xero stay there.</p>
        <form method="POST" action="{{ route('merchant.integrations.xero.disconnect') }}"
              onsubmit="return confirm('Disconnect Xero? Payments waiting to be sent will not be sent.');">
            @csrf
            <button type="submit" class="btn-secondary text-sm">Disconnect Xero</button>
        </form>
    </div>
    @endif
</div>
</div>

@endsection
