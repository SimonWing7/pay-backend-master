@extends('admin.layout')

@section('title', 'Merchant Details')
@section('page-title', 'Merchant Details')
@section('page-subtitle', 'View merchant account information')

@section('topbar-actions')
    <form method="POST" action="{{ route('admin.merchants.toggle-active', $merchant->id) }}" class="inline">
        @csrf
        <button type="submit" class="btn-secondary">
            <i class="fas fa-{{ $merchant->is_active ? 'ban' : 'check-circle' }}"></i>
            {{ $merchant->is_active ? 'Deactivate' : 'Activate' }}
        </button>
    </form>
    <a href="{{ route('admin.merchants.edit', $merchant->id) }}" class="btn-secondary">
        <i class="fas fa-edit"></i> Edit
    </a>
    <a href="{{ route('admin.merchants.index') }}" class="btn-secondary">
        <i class="fas fa-arrow-left"></i> Back
    </a>
@endsection

@section('content')

<div class="dash-compact mb-6">
<style>
    /* Scoped to this section only — matches the main dashboard's compact
       card styling without touching .card/.stat-card/.stat-icon used
       elsewhere on this same page (Account Details, API Keys, etc.). */
    .dash-compact .stat-card { padding: 12px; }
    .dash-compact .stat-icon { width: 30px; height: 30px; border-radius: 8px; font-size: 12px; }
    .dash-compact .stat-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #6b7280; }
    .dash-compact .stat-value-lg { font-size: 18px; font-weight: 800; color: #000026; margin-top: 2px; }
    .dash-compact .stat-value-md { font-size: 16px; font-weight: 800; color: #000026; margin-top: 2px; }
    .dash-compact .chart-title { font-size: 12px; font-weight: 700; color: #111827; margin-bottom: 8px; display: flex; align-items: center; gap: 6px; }
</style>

    {{-- Stats Row 1 --}}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-3">
        <div class="stat-card">
            <div class="flex items-center justify-between">
                <div>
                    <p class="stat-label">Total Edfundo Revenue</p>
                    <p class="stat-value-lg">AED {{ number_format($totalEdfundoRevenue, 2) }}</p>
                </div>
                <div class="stat-icon"><i class="fas fa-percentage"></i></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="flex items-center justify-between">
                <div>
                    <p class="stat-label">Total Payments</p>
                    <p class="stat-value-lg">{{ $paymentStats['total'] }}</p>
                </div>
                <div class="stat-icon"><i class="fas fa-credit-card"></i></div>
            </div>
        </div>
    </div>

    {{-- Stats Row 2 --}}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-4">
        <div class="stat-card">
            <div class="flex items-center justify-between">
                <div>
                    <p class="stat-label">Total Volume (All Time)</p>
                    <p class="stat-value-md">AED {{ number_format($totalAmountAllTime, 2) }}</p>
                </div>
                <div class="stat-icon"><i class="fas fa-money-bill-wave"></i></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="flex items-center justify-between">
                <div>
                    <p class="stat-label">Volume This Month</p>
                    <p class="stat-value-md">AED {{ number_format($totalAmountCurrentMonth, 2) }}</p>
                </div>
                <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
            </div>
        </div>
    </div>

    {{-- Charts --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="card">
            <h3 class="chart-title"><i class="fas fa-chart-area gradient-text"></i> Payments — Last 30 Days</h3>
            <div style="height:140px;"><canvas id="merchantPaymentsChart"></canvas></div>
        </div>
        <div class="card">
            <h3 class="chart-title"><i class="fas fa-chart-pie gradient-text"></i> Payment Status - Last 30 days</h3>
            <div style="height:140px;"><canvas id="merchantStatusChart"></canvas></div>
        </div>
        @if($merchant->entities->count() > 0)
        <div class="card lg:col-span-2">
            <h3 class="chart-title"><i class="fas fa-chart-pie gradient-text"></i> Payments by Entity</h3>
            <div style="height:150px;"><canvas id="merchantEntityChart"></canvas></div>
        </div>
        @endif
    </div>

</div>

{{-- Recent Payments — moved up here from the bottom of the page --}}
<div class="card overflow-hidden mb-6">
    <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
        <div>
            <h3 class="text-sm font-semibold text-gray-700">Recent Payments</h3>
            <p class="text-xs text-gray-400 mt-0.5">{{ $recentPayments->total() }} total {{ Str::plural('payment', $recentPayments->total()) }} for this merchant</p>
        </div>
        <a href="{{ route('admin.payments.index', ['merchant_id' => $merchant->id]) }}" class="text-xs text-indigo-600 hover:underline font-medium">
            View All Payments
        </a>
    </div>

    @if($recentPayments->isEmpty())
    <div class="px-6 py-10 text-center">
        <div class="stat-icon mx-auto mb-3" style="width:40px;height:40px;font-size:16px;">
            <i class="fas fa-credit-card"></i>
        </div>
        <p class="text-sm text-gray-500">No payments yet</p>
    </div>
    @else
    <table class="data-table w-full">
        <thead>
            <tr>
                <th class="text-left">Payment</th>
                <th class="text-left">Payment Link</th>
                <th class="text-left">Status</th>
                <th class="text-left">Date</th>
            </tr>
        </thead>
        <tbody>
            @foreach($recentPayments as $payment)
            <tr class="cursor-pointer" onclick="window.location.href='{{ route('admin.payments.show', $payment->id) }}'">
                <td class="text-sm font-semibold text-gray-800">#{{ $payment->id }}</td>
                <td class="text-xs font-mono text-gray-400">{{ substr($payment->invoice->uuid ?? '', 0, 12) }}…</td>
                <td>
                    @if($payment->status->value === 10)
                        <span class="badge-success">{{ $payment->status->label() }}</span>
                    @elseif($payment->status->value === 20)
                        <span class="badge-danger">{{ $payment->status->label() }}</span>
                    @elseif($payment->status->value === 30)
                        <span class="badge-muted">{{ $payment->status->label() }}</span>
                    @else
                        <span class="badge-warning">{{ $payment->status->label() }}</span>
                    @endif
                </td>
                <td class="text-sm text-gray-500">{{ $payment->created_at->dubai()->format('d M Y, H:i') }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif
</div>

<div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">

    {{-- Account Details --}}
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-4">Account Details</h3>
        <div class="space-y-4">
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Name</p>
                <p class="text-base font-bold text-gray-800">{{ $merchant->name }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Trading Name</p>
                <p class="text-sm text-gray-700">{{ $merchant->merchant_trading_name ?? $merchant->name }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Login Email</p>
                <p class="text-sm text-gray-700">{{ $merchant->email }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Status</p>
                @if($merchant->is_active)
                    <span class="badge-success">Active</span>
                @else
                    <span class="badge-danger">Inactive</span>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Joined</p>
                <p class="text-sm text-gray-700">{{ $merchant->created_at->dubai()->format('d M Y, H:i') }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Last Updated</p>
                <p class="text-sm text-gray-700">{{ $merchant->updated_at->dubai()->format('d M Y, H:i') }}</p>
            </div>
        </div>
    </div>

    {{-- Payment Configuration --}}
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-4">Payment Configuration</h3>
        <div class="space-y-4">
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">IBAN</p>
                @if($merchant->iban)
                    <p class="text-sm font-mono text-gray-700">{{ $merchant->iban }}</p>
                @else
                    <span class="badge-warning">Not configured</span>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Bank Name</p>
                @if($merchant->bank_name)
                    <p class="text-sm text-gray-700">{{ $merchant->bank_name }}</p>
                @else
                    <span class="badge-warning">Not configured</span>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Account Holder Name</p>
                @if($merchant->account_holder_name)
                    <p class="text-sm text-gray-700">{{ $merchant->account_holder_name }}</p>
                @else
                    <span class="badge-warning">Not configured</span>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Lean Payment Destination ID</p>
                @if($merchant->lean_destination_id)
                    <p class="text-sm font-mono text-gray-700">{{ $merchant->lean_destination_id }}</p>
                @else
                    <span class="badge-warning">Not configured — payments fall back to the platform default</span>
                @endif
            </div>
        </div>
    </div>

    {{-- Business Profile --}}
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-4">Business Profile</h3>
        <div class="space-y-4">
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Support Email</p>
                @if($merchant->support_email)
                    <a href="mailto:{{ $merchant->support_email }}" class="text-sm text-indigo-600 hover:underline">{{ $merchant->support_email }}</a>
                @else
                    <p class="text-sm text-gray-400 italic">Not set</p>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Support Phone</p>
                <p class="text-sm text-gray-700">{{ $merchant->support_phone ?? '—' }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Website</p>
                @if($merchant->website)
                    <a href="{{ $merchant->website }}" target="_blank" rel="noopener" class="text-sm text-indigo-600 hover:underline">{{ $merchant->website }}</a>
                @else
                    <p class="text-sm text-gray-400 italic">Not set</p>
                @endif
            </div>
        </div>
    </div>

    {{-- Webhook Configuration --}}
    <div class="card p-6">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-4">Webhook Configuration</h3>
        <div class="space-y-4">
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Webhook URL</p>
                @if($merchant->webhook_url)
                    <p class="text-sm font-mono text-gray-700 break-all">{{ $merchant->webhook_url }}</p>
                @else
                    <p class="text-sm text-gray-400 italic">Not configured</p>
                @endif
            </div>
            <div>
                <p class="text-xs text-gray-400 font-medium mb-1">Webhook Secret</p>
                @if($merchant->webhook_secret)
                    <span class="badge-success"><i class="fas fa-check-circle mr-1"></i>Generated</span>
                @else
                    <span class="badge-warning">Not generated</span>
                @endif
            </div>
        </div>
    </div>

</div>

@include('admin.merchants._onboarding')

@include('admin.merchants._two-factor')

@if($xero)
{{-- Xero --}}
<div class="card p-6 mb-6">
    <h3 class="text-sm font-semibold text-gray-700 mb-3">Xero</h3>
    <div class="flex flex-wrap items-center gap-x-8 gap-y-2 text-sm">
        <span class="font-semibold text-gray-800">{{ $xero->tenant_name ?: 'Not connected' }}</span>
        @if($xero->status === 'active')
            <span class="badge-success">Connected</span>
        @else
            <span class="badge-warning">{{ $xero->statusLabel() }}</span>
        @endif
        <span class="text-xs text-gray-500">{{ $xero->isConfigured() ? 'Sending to ' . $xero->bank_account_name : 'Setup not finished' }}</span>
        @if($xero->last_posted_at)
            <span class="text-xs text-gray-500">Last sent {{ $xero->last_posted_at->dubai()->format('d M Y, H:i') }}</span>
        @endif
        @if($xeroAttention > 0)
            <span class="badge-warning">{{ $xeroAttention }} need attention</span>
        @endif
    </div>
    @if($xero->last_error)
        <p class="text-xs text-gray-500 mt-2">{{ $xero->last_error }}</p>
    @endif
</div>
@endif

{{-- Billing --}}
<div class="card p-6 mb-6">
    <div class="flex items-center justify-between mb-4">
        <h3 class="text-sm font-semibold text-gray-700">Edfundo fee billing</h3>
        <a href="{{ route('admin.billing.index', ['merchant_id' => $merchant->id]) }}" class="text-xs font-medium" style="color:#3d01bd;">All statements &rarr;</a>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
        <div>
            <p class="text-xs text-gray-400 font-medium mb-1">Rate / status</p>
            <p class="text-sm font-semibold text-gray-800">{{ rtrim(rtrim(number_format($merchant->fee_percentage, 2), '0'), '.') }}%
                @if($merchant->billing_enabled)
                    <span class="badge-success ml-1">Billing on</span>
                @else
                    <span class="badge-muted ml-1">Billing off</span>
                @endif
            </p>
            <p class="text-xs text-gray-500 mt-1">Pays by {{ $merchant->billedByInvoice() ? 'invoice (bank transfer)' : 'card (automatic)' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-400 font-medium mb-1">Billing emails go to</p>
            <p class="text-sm font-semibold text-gray-800 mb-3" style="word-break:break-all;">{{ $merchant->billingRecipient() }}</p>
            @unless($merchant->billedByInvoice())
            <p class="text-xs text-gray-400 font-medium mb-1">Card on file</p>
            <p class="text-sm font-semibold {{ $billingCard ? 'text-gray-800' : 'text-red-600' }}">{{ $billingCard ? $billingCard->label() : 'No card registered' }}</p>
            @endunless
        </div>
        <div>
            <p class="text-xs text-gray-400 font-medium mb-1">{{ $billingUpcoming['period_label'] }} so far</p>
            <p class="text-sm font-semibold text-gray-800">AED {{ number_format($billingUpcoming['fee'], 2) }}
                <span class="text-xs font-normal text-gray-400">on AED {{ number_format($billingUpcoming['volume'], 2) }}</span></p>
        </div>
    </div>
    @if($merchant->billedByInvoice())
    @php $lastFinished = now(config('billing.timezone', 'Asia/Dubai'))->startOfMonth()->subMonthNoOverflow()->format('Y-m'); @endphp
    <details class="mb-4 p-4 rounded-lg bg-gray-50 border border-gray-200" {{ $errors->has('from_month') || $errors->has('to_month') ? 'open' : '' }}>
        <summary class="text-sm font-medium cursor-pointer" style="color:#3d01bd;">Issue statements for past months</summary>
        <p class="text-xs text-gray-500 mt-2 mb-3">One statement per finished month with completed payments, at this merchant's current rate ({{ rtrim(rtrim(number_format($merchant->fee_percentage, 2), '0'), '.') }}%). Months that already have a statement are left alone. Use it to catch up, then raise the invoice in Zoho.</p>
        <form method="POST" action="{{ route('admin.billing.past', $merchant->id) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div><label class="form-label">From</label><input type="month" name="from_month" value="{{ old('from_month') }}" max="{{ $lastFinished }}" required class="form-input text-sm"></div>
            <div><label class="form-label">To</label><input type="month" name="to_month" value="{{ old('to_month', $lastFinished) }}" max="{{ $lastFinished }}" required class="form-input text-sm"></div>
            <label class="flex items-center gap-2 text-xs text-gray-600 cursor-pointer mb-2"><input type="checkbox" name="email" value="1" style="accent-color:#3d01bd;"> Email them to the merchant</label>
            <button type="submit" class="btn-primary py-2 text-sm mb-1"><i class="fas fa-file-invoice"></i> Issue statements</button>
        </form>
        @error('from_month')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
        @error('to_month')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </details>
    @endif
    @if($billingStatements->count() > 0)
    <table class="data-table w-full">
        <thead><tr>
            <th class="text-left">Statement</th><th class="text-left">Period</th>
            <th class="text-right">Fee (AED)</th><th class="text-left">Status</th>
        </tr></thead>
        <tbody>
            @foreach($billingStatements as $statement)
            <tr>
                <td class="text-sm font-mono text-gray-700">{{ $statement->number }}</td>
                <td class="text-sm text-gray-600">{{ $statement->periodLabel() }}</td>
                <td class="text-sm font-semibold text-gray-800 text-right">{{ number_format($statement->fee_amount, 2) }}</td>
                <td class="text-sm text-gray-600">{{ $statement->statusLabel() }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="text-sm text-gray-400">No statements issued yet.</p>
    @endif
</div>

{{-- API Keys --}}
<div class="card overflow-hidden">
    <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
        <div>
            <h3 class="text-sm font-semibold text-gray-700">API Keys</h3>
            <p class="text-xs text-gray-400 mt-0.5">{{ $apiKeys->count() }} active {{ Str::plural('key', $apiKeys->count()) }}</p>
        </div>
        <a href="{{ route('admin.merchants.edit', $merchant->id) }}" class="text-xs text-indigo-600 hover:underline font-medium">
            Manage via edit page
        </a>
    </div>

    @if($apiKeys->isEmpty())
    <div class="px-6 py-10 text-center">
        <div class="stat-icon mx-auto mb-3" style="width:40px;height:40px;font-size:16px;">
            <i class="fas fa-key"></i>
        </div>
        <p class="text-sm text-gray-500">No API keys created yet</p>
        <p class="text-xs text-gray-400 mt-1">The merchant can create keys from Settings → API Keys in their dashboard</p>
    </div>
    @else
    <table class="data-table w-full">
        <thead>
            <tr>
                <th class="text-left">Key Name</th>
                <th class="text-left">Prefix</th>
                <th class="text-left">Last Used</th>
                <th class="text-left">Created</th>
            </tr>
        </thead>
        <tbody>
            @foreach($apiKeys as $key)
            <tr>
                <td class="text-sm font-medium text-gray-800">{{ $key->name }}</td>
                <td class="text-xs font-mono text-gray-500">{{ $key->key_prefix }}</td>
                <td class="text-sm text-gray-600">
                    {{ $key->last_used_at ? $key->last_used_at->diffForHumans() : 'Never' }}
                </td>
                <td class="text-sm text-gray-600">{{ $key->created_at->dubai()->format('d M Y') }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif
</div>

@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>
<script>
    Chart.register(ChartDataLabels);

    function merchantPctLabel(value, ctx) {
        const total = ctx.chart.data.datasets[0].data.reduce((a, b) => a + b, 0);
        if (!total || value === 0) return '';
        return (value / total * 100).toFixed(0) + '%';
    }

    new Chart(document.getElementById('merchantPaymentsChart').getContext('2d'), {
        type: 'line',
        data: {
            labels: @json($paymentStats['labels']),
            datasets: [{
                label: 'Payments',
                data: @json($paymentStats['data']),
                borderColor: '#00bdff',
                backgroundColor: 'rgba(0, 189, 255, 0.08)',
                borderWidth: 2,
                tension: 0.4,
                fill: true,
                pointBackgroundColor: '#00bdff',
                pointRadius: 3
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false }, datalabels: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: '#f0f1f5' } },
                x: { ticks: { maxTicksLimit: 10 }, grid: { display: false } }
            }
        }
    });

    new Chart(document.getElementById('merchantStatusChart').getContext('2d'), {
        type: 'doughnut',
        data: {
            labels: @json($statusBreakdown['labels']),
            datasets: [{
                data: @json($statusBreakdown['data']),
                backgroundColor: ['#059669', '#d97706', '#dc2626', '#9ca3af'],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { padding: 16, usePointStyle: true } },
                datalabels: { color: '#fff', font: { weight: 'bold', size: 11 }, formatter: merchantPctLabel }
            }
        }
    });

    @if($merchant->entities->count() > 0)
    (function () {
        const labels = @json($entityBreakdown['labels']);
        const palette = ['#3d01bd', '#00bdff', '#7c3aed', '#0ea5e9', '#a855f7', '#06b6d4'];
        const colors = labels.map((label, i) => label === 'Unassigned' ? '#9ca3af' : palette[i % palette.length]);

        new Chart(document.getElementById('merchantEntityChart').getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: @json($entityBreakdown['data']),
                    backgroundColor: colors,
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'bottom', labels: { padding: 16, usePointStyle: true } },
                    datalabels: { color: '#fff', font: { weight: 'bold', size: 11 }, formatter: merchantPctLabel }
                }
            }
        });
    })();
    @endif
</script>
@endpush
