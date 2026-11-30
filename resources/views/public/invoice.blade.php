<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pay — {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { font-family: 'Plus Jakarta Sans', sans-serif; }
        :root { --purple: #3d01bd; --cyan: #00bdff; --navy: #000026; }
        body { background: #f5f6fa; }
        .pay-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #eef0f5;
            box-shadow: 0 4px 24px rgba(0,0,38,0.08);
        }
        .gradient-bar { background: linear-gradient(90deg, var(--purple), var(--cyan)); }
        .gradient-text {
            background: linear-gradient(135deg, var(--purple), var(--cyan));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
        }
        .pay-btn {
            background: linear-gradient(135deg, #000026, #1a0050);
            color: white; font-weight: 700; border-radius: 10px; border: none;
            cursor: pointer; transition: opacity 0.15s; width: 100%;
            padding: 16px 24px; font-size: 16px; display: flex;
            align-items: center; justify-content: center; gap: 10px;
        }
        .pay-btn:hover { opacity: 0.9; }
        .pay-btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .status-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f0f1f5; }
        .status-row:last-child { border-bottom: none; }
        .badge-success { background: #ecfdf5; color: #059669; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-warning { background: #fffbeb; color: #d97706; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-danger  { background: #fef2f2; color: #dc2626; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
    
    </style>
    @include('public.partials.pay-styles')
</head>
<body>
    <div class="min-h-screen flex flex-col items-center justify-center py-10 px-4">

        {{-- Logo / Brand header --}}
        <div class="mb-6 text-center">
            <div class="gradient-bar h-1 w-16 rounded-full mx-auto mb-4"></div>
            <p class="text-xs font-semibold tracking-widest uppercase" style="color:#9ca3af;">Powered by Edfundo Pay</p>
        </div>

        <div class="pay-card w-full max-w-md overflow-hidden">

            {{-- Merchant header --}}
            <div class="px-6 pt-8 pb-6 text-center border-b border-gray-100">
                @if($invoice->merchant->logo_path)
                    <div class="mx-auto mb-4" style="width:64px;height:64px;border-radius:14px;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#f9fafb;border:1.5px solid #e5e7eb;">
                        <img src="{{ $invoice->merchant->logo_url }}" alt="{{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}" style="width:100%;height:100%;object-fit:contain;padding:6px;">
                    </div>
                @else
                    <div class="mx-auto mb-4" style="width:56px;height:56px;border-radius:14px;background:linear-gradient(135deg,#3d01bd,#00bdff);display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-store text-white text-xl"></i>
                    </div>
                @endif
                <h1 class="text-xl font-bold" style="color:#000026;">
                    {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}
                </h1>
                <p class="text-sm text-gray-400 mt-1">Payment Link</p>
            </div>

            {{-- Flash messages --}}
            @if(session('error'))
            <div class="mx-6 mt-5 p-4 rounded-xl text-sm flex items-center gap-3" style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;">
                <i class="fas fa-exclamation-circle text-red-400"></i>
                {{ session('error') }}
            </div>
            @endif
            @if(session('success'))
            <div class="mx-6 mt-5 p-4 rounded-xl text-sm flex items-center gap-3" style="background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;">
                <i class="fas fa-check-circle text-green-400"></i>
                {{ session('success') }}
            </div>
            @endif

            {{-- Invoice details --}}
            <div class="px-6 py-5">
                <div class="status-row">
                    <span class="text-sm text-gray-500">Reference</span>
                    <span class="text-xs font-mono text-gray-600">{{ substr($invoice->uuid, 0, 16) }}…</span>
                </div>
                @if($invoice->consumer)
                <div class="status-row">
                    <span class="text-sm text-gray-500">For</span>
                    <span class="text-sm font-medium text-gray-700">{{ $invoice->consumer->name }}</span>
                </div>
                @endif
                <div class="status-row">
                    <span class="text-sm text-gray-500">Status</span>
                    @if($invoice->status->value === 10)
                        <span class="badge-success">Paid</span>
                    @elseif($invoice->status->value === 20)
                        <span class="badge-danger">Failed</span>
                    @else
                        <span class="badge-warning">{{ $invoice->status->label() }}</span>
                    @endif
                </div>

                {{-- Line items --}}
                @if($invoice->invoiceDetails->count() > 0)
                <div class="mt-4 mb-2">
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-3">Order Details</p>
                    @foreach($invoice->invoiceDetails as $detail)
                    <div class="flex justify-between items-start py-2.5 border-b border-gray-50">
                        <div>
                            <p class="text-sm font-medium text-gray-800">{{ $detail->title }}</p>
                            @if($detail->product)
                            <p class="text-xs text-gray-400">{{ $detail->product->name }}</p>
                            @endif
                        </div>
                        <p class="text-sm font-semibold text-gray-800 flex-shrink-0 ml-4">AED {{ number_format($detail->fee, 2) }}</p>
                    </div>
                    @endforeach
                </div>
                @endif

                {{-- Total --}}
                <div class="flex justify-between items-center pt-4 mt-2">
                    <span class="text-base font-bold text-gray-800">Total</span>
                    <span class="text-2xl font-extrabold gradient-text">AED {{ number_format($invoice->total_fee, 2) }}</span>
                </div>
                @if($invoice->due_date)
                <p class="text-xs mt-2 text-right" style="color:{{ $invoice->isPastDue() ? '#b45309' : '#6b7280' }};">
                    {{ $invoice->isPastDue() ? 'Was due' : 'Due by' }} {{ $invoice->due_date->format('d M Y') }}
                </p>
                @endif
            </div>

            {{-- CTA --}}
            <div class="px-6 pb-8">
                @php $placesLeft = $invoice->placesLeft(); @endphp
                @if($invoice->isClosedForPayment())
                <div class="text-center py-6">
                    <div class="mx-auto mb-3" style="width:52px;height:52px;border-radius:50%;background:#fffbeb;display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-calendar-times text-amber-500 text-xl"></i>
                    </div>
                    <p class="font-bold text-gray-800">This payment is now closed</p>
                    <p class="text-sm text-gray-400 mt-1">The due date ({{ $invoice->due_date->format('d M Y') }}) has passed and this link is no longer accepting payments. Please contact {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }} if you still need to pay.</p>
                    @if($invoice->cancelReturnUrl())
                    <a href="{{ $invoice->cancelReturnUrl() }}" class="pay-btn mt-4" style="display:inline-flex;width:auto;padding:12px 24px;">
                        <i class="fas fa-arrow-left"></i> Back to {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}
                    </a>
                    @endif
                </div>

                @elseif($placesLeft === 0)
                <div class="text-center py-6">
                    <div class="mx-auto mb-3" style="width:52px;height:52px;border-radius:50%;background:#fffbeb;display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-ticket-alt text-amber-500 text-xl"></i>
                    </div>
                    <p class="font-bold text-gray-800">All places have been taken</p>
                    <p class="text-sm text-gray-400 mt-1">This payment link is no longer accepting payments. Please contact {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }} if you have any questions.</p>
                    @if($invoice->cancelReturnUrl())
                    <a href="{{ $invoice->cancelReturnUrl() }}" class="pay-btn mt-4" style="display:inline-flex;width:auto;padding:12px 24px;">
                        <i class="fas fa-arrow-left"></i> Back to {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}
                    </a>
                    @endif
                </div>

                @elseif($invoice->status->value === 0 || ($invoice->link_type ?? 'personal') === 'open')

                @if($placesLeft !== null)
                <div class="mb-4 p-3 rounded-xl text-sm text-center font-semibold" style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;">
                    <i class="fas fa-ticket-alt mr-1"></i>
                    {{ $placesLeft }} {{ $placesLeft === 1 ? 'place' : 'places' }} left &middot; first come, first served
                </div>
                @endif

                @include('public.partials.pay-top', ['merchantId' => $invoice->merchant_id, 'liveBanks' => $liveBanks, 'showReward' => $invoice->merchant->show_reward_offer ?? true])

                <form method="POST" action="{{ route('public.invoice.pay', $invoice->uuid) }}" id="paymentForm">
                    @csrf

                    {{-- Customer details fields --}}
                    <div class="mb-5 space-y-3">
                        <p class="text-xs font-semibold uppercase tracking-wide mb-3" style="color:#9ca3af;">Your Details</p>

                        @if($errors->any())
                        <div class="p-3 rounded-xl text-xs" style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;">
                            <ul class="space-y-1">
                                @foreach($errors->all() as $error)
                                    <li><i class="fas fa-exclamation-circle mr-1"></i>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                        @endif

                        <div>
                            <label style="display:block;font-size:12px;font-weight:600;color:#6b7280;margin-bottom:4px;">
                                Full Name <span style="color:#ef4444;">*</span>
                            </label>
                            <input type="text" name="customer_name" value="{{ old('customer_name', request('customer_name', $invoice->consumer->name ?? null)) }}" required
                                placeholder="e.g. Sarah Al Mansouri"
                                style="width:100%;padding:10px 14px;border-radius:10px;border:1.5px solid #e2e5ef;font-size:14px;font-family:inherit;outline:none;transition:border-color 0.15s;box-sizing:border-box;"
                                onfocus="this.style.borderColor='#3d01bd'" onblur="this.style.borderColor='#e2e5ef'">
                        </div>

                        <div>
                            <label style="display:block;font-size:12px;font-weight:600;color:#6b7280;margin-bottom:4px;">
                                Email Address <span style="color:#ef4444;">*</span>
                            </label>
                            <input type="email" name="customer_email" value="{{ old('customer_email', request('customer_email', $invoice->consumer->email ?? null)) }}" required
                                placeholder="you@example.com"
                                style="width:100%;padding:10px 14px;border-radius:10px;border:1.5px solid #e2e5ef;font-size:14px;font-family:inherit;outline:none;transition:border-color 0.15s;box-sizing:border-box;"
                                onfocus="this.style.borderColor='#3d01bd'" onblur="this.style.borderColor='#e2e5ef'">
                        </div>

                        <div>
                            <label style="display:block;font-size:12px;font-weight:600;color:#6b7280;margin-bottom:4px;">
                                Mobile Number <span style="color:#ef4444;">*</span>
                            </label>
                            <input type="tel" name="customer_mobile" value="{{ old('customer_mobile', request('customer_mobile', $invoice->consumer->mobile_number ?? '+971')) }}" required
                                placeholder="+971 50 000 0000"
                                style="width:100%;padding:10px 14px;border-radius:10px;border:1.5px solid #e2e5ef;font-size:14px;font-family:inherit;outline:none;transition:border-color 0.15s;box-sizing:border-box;"
                                onfocus="this.style.borderColor='#3d01bd'" onblur="this.style.borderColor='#e2e5ef'">
                        </div>

                        @if($invoice->custom_fields && count($invoice->custom_fields) > 0)
                            @foreach($invoice->custom_fields as $field)
                            @php $fieldKey = 'custom_field_' . \Illuminate\Support\Str::slug($field['label'], '_'); @endphp
                            <div>
                                <label style="display:block;font-size:12px;font-weight:600;color:#6b7280;margin-bottom:4px;">
                                    {{ $field['label'] }}
                                    @if(!empty($field['required']))
                                        <span style="color:#ef4444;">*</span>
                                    @else
                                        <span style="color:#9ca3af;font-weight:400;"> (optional)</span>
                                    @endif
                                </label>
                                <input type="text"
                                    name="custom_fields[{{ $field['label'] }}]"
                                    value="{{ old('custom_fields.' . $field['label'], request('custom_fields.' . $field['label'])) }}"
                                    {{ !empty($field['required']) ? 'required' : '' }}
                                    placeholder="{{ $field['label'] }}"
                                    style="width:100%;padding:10px 14px;border-radius:10px;border:1.5px solid #e2e5ef;font-size:14px;font-family:inherit;outline:none;transition:border-color 0.15s;box-sizing:border-box;"
                                    onfocus="this.style.borderColor='#3d01bd'" onblur="this.style.borderColor='#e2e5ef'">
                            </div>
                            @endforeach
                        @endif
                    </div>

                    @include('public.partials.pay-button')
                </form>
                @include('public.partials.pay-bottom', ['merchant' => $invoice->merchant, 'entity' => $invoice->merchantEntity, 'amount' => $invoice->total_fee, 'cancelUrl' => $invoice->cancelReturnUrl(), 'cardUrl' => $invoice->cardFallbackUrl()])

                @elseif($invoice->status->value === 10 && ($invoice->link_type ?? 'personal') !== 'open')
                <div class="text-center py-6">
                    <div class="mx-auto mb-3" style="width:52px;height:52px;border-radius:50%;background:#ecfdf5;display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-check-circle text-green-500 text-xl"></i>
                    </div>
                    <p class="font-bold text-gray-800">Payment Complete</p>
                    <p class="text-sm text-gray-400 mt-1">This invoice has already been paid. Thank you!</p>
                    @if($invoice->return_url)
                    @php
                        $returnUrl = $invoice->return_url . (str_contains($invoice->return_url, '?') ? '&' : '?') . 'status=paid&payment_link_id=' . $invoice->uuid;
                    @endphp
                    <a href="{{ $returnUrl }}" class="pay-btn mt-4" style="display:inline-flex;width:auto;padding:12px 24px;">
                        <i class="fas fa-arrow-left"></i> Return to {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }}
                    </a>
                    @endif
                </div>

                @elseif($invoice->status->value === 20)
                <div class="text-center py-6">
                    <div class="mx-auto mb-3" style="width:52px;height:52px;border-radius:50%;background:#fef2f2;display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-times-circle text-red-500 text-xl"></i>
                    </div>
                    <p class="font-bold text-gray-800">Payment Failed</p>
                    <p class="text-sm text-gray-400 mt-1">Please contact {{ $invoice->merchant->merchant_trading_name ?? $invoice->merchant->name }} for assistance.</p>
                </div>
                @endif
            </div>

        </div>

        <p class="mt-6 text-xs text-gray-400">
            &copy; {{ date('Y') }} Edfundo Pay. All rights reserved.
        </p>
    </div>

    <script>
        // Catch the physical browser Back button — e.g. a customer who
        // reaches this page from a Magento checkout redirect, notices their
        // bank isn't in the live list, and instinctively hits Back rather
        // than using an in-page link. Without this, that's a bare
        // client-side navigation with no server round-trip, so the order
        // placed before the redirect is never cancelled and the customer's
        // cart is never restored — they land on what looks like an empty
        // cart. Routing it through cancel_url instead hits the merchant's
        // own cancel handling (e.g. Cancel.php -> OrderCancellationHandler),
        // which cancels the order and restores the cart properly.
        // Only wired up when the merchant supplied a cancel_url — with no
        // external cart at stake (e.g. a generic open payment link), there's
        // nothing to protect and normal back navigation is fine as-is.
        @if($invoice->cancel_url)
        (function () {
            var cancelUrl = @json($invoice->cancel_url);
            history.pushState(null, '', location.href);
            window.addEventListener('popstate', function () {
                history.pushState(null, '', location.href);
                window.location.href = cancelUrl;
            });
        })();
        @endif

    </script>
    @include('public.partials.pay-scripts')
</body>
</html>
