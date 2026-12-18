<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Merchant Dashboard') - Edfundo Pay</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { font-family: 'Plus Jakarta Sans', sans-serif; }

        :root {
            --purple: #3d01bd;
            --cyan: #00bdff;
            --navy: #000026;
        }

        /* Sidebar */
        .sidebar {
            background-color: var(--navy);
            width: 260px;
            min-height: 100vh;
            position: fixed;
            top: 0;
            left: 0;
            display: flex;
            flex-direction: column;
            z-index: 50;
        }

        /* Gradient line under logo */
        .sidebar-logo-bar {
            height: 2px;
            background: linear-gradient(90deg, var(--purple), var(--cyan));
        }

        /* Nav links */
        .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 20px;
            color: rgba(255,255,255,0.6);
            font-size: 14px;
            font-weight: 500;
            border-radius: 8px;
            margin: 2px 12px;
            transition: all 0.15s ease;
            text-decoration: none;
        }
        .nav-link:hover {
            background: rgba(255,255,255,0.08);
            color: rgba(255,255,255,0.95);
        }
        .nav-link.active {
            background: linear-gradient(135deg, var(--purple), var(--cyan));
            color: #ffffff;
            font-weight: 600;
        }
        .nav-link i {
            width: 18px;
            text-align: center;
            font-size: 15px;
        }

        .nav-section-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: rgba(255,255,255,0.25);
            padding: 16px 32px 6px;
        }

        /* Main content */
        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            background-color: #f5f6fa;
        }

        /* Top bar */
        .topbar {
            background: #ffffff;
            border-bottom: 1px solid #eef0f5;
            padding: 0 32px;
            height: 64px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 40;
        }

        /* Gradient button */
        .btn-primary {
            background: linear-gradient(135deg, var(--purple), var(--cyan));
            color: #ffffff;
            font-weight: 600;
            padding: 8px 20px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-size: 14px;
            transition: opacity 0.15s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-primary:hover { opacity: 0.9; }

        .btn-secondary {
            background: #ffffff;
            color: var(--navy);
            font-weight: 600;
            padding: 8px 20px;
            border-radius: 8px;
            border: 1.5px solid #e2e5ef;
            cursor: pointer;
            font-size: 14px;
            transition: all 0.15s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-secondary:hover { border-color: var(--purple); color: var(--purple); }

        /* Cards */
        .card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #eef0f5;
            box-shadow: 0 1px 3px rgba(0,0,38,0.04);
        }

        /* Stat cards */
        .stat-card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #eef0f5;
            padding: 24px;
            box-shadow: 0 1px 3px rgba(0,0,38,0.04);
        }
        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, var(--purple), var(--cyan));
            color: white;
            font-size: 18px;
        }

        /* Gradient text */
        .gradient-text {
            background: linear-gradient(135deg, var(--purple), var(--cyan));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        /* Tables */
        .data-table th {
            background: #f8f9fc;
            color: #6b7280;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            padding: 12px 16px;
        }
        .data-table td {
            padding: 14px 16px;
            border-bottom: 1px solid #f0f1f5;
            font-size: 14px;
            color: #374151;
        }
        .data-table tr:last-child td { border-bottom: none; }
        .data-table tr:hover td { background: #fafbff; }

        /* Badges */
        [class^="badge-"], [class*=" badge-"] { white-space: nowrap; display: inline-block; }
        .badge-success { background: #ecfdf5; color: #059669; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-warning { background: #fffbeb; color: #d97706; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-danger  { background: #fef2f2; color: #dc2626; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-info    { background: #eff6ff; color: #2563eb; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .badge-muted   { background: #f3f4f6; color: #6b7280; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 20px; }

        /* Form inputs */
        .form-input {
            width: 100%;
            padding: 10px 14px;
            border: 1.5px solid #e2e5ef;
            border-radius: 8px;
            font-size: 14px;
            color: #111827;
            background: #ffffff;
            transition: border-color 0.15s;
            outline: none;
        }
        .form-input:focus { border-color: var(--purple); }
        .form-label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #374151;
            margin-bottom: 6px;
        }

        /* Alert messages */
        .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 14px 18px; border-radius: 10px; font-size: 14px; }
        .alert-error   { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 14px 18px; border-radius: 10px; font-size: 14px; }

        /* Logout button in sidebar */
        .sidebar-logout {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 20px;
            color: rgba(255,255,255,0.4);
            font-size: 14px;
            font-weight: 500;
            border-radius: 8px;
            margin: 2px 12px 16px;
            transition: all 0.15s ease;
            width: calc(100% - 24px);
            background: none;
            border: none;
            cursor: pointer;
            text-align: left;
        }
        .sidebar-logout:hover {
            background: rgba(255,255,255,0.06);
            color: rgba(255,255,255,0.8);
        }

        /* ---- Phones and small tablets ---- */
        .nav-toggle { display: none; background: none; border: none; font-size: 20px; color: #374151; padding: 8px 10px 8px 0; cursor: pointer; }
        .nav-overlay { display: none; }
        @media (max-width: 900px) {
            .sidebar { transform: translateX(-100%); transition: transform 0.2s ease; width: 270px; max-width: 85vw; overflow-y: auto; }
            body.nav-open .sidebar { transform: translateX(0); box-shadow: 8px 0 32px rgba(0,0,38,0.35); }
            body.nav-open .nav-overlay { display: block; position: fixed; inset: 0; background: rgba(0,0,38,0.45); z-index: 45; }
            .main-content { margin-left: 0; min-width: 0; }
            .nav-toggle { display: inline-block; }
            .topbar { padding: 0 16px; height: auto; min-height: 60px; gap: 10px; }
            .topbar > div:first-of-type { min-width: 0; flex: 1; display: flex; align-items: center; }
            .topbar > div:first-of-type > div { min-width: 0; }
            .topbar h1 { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .topbar p { display: none; }
            .topbar .btn-primary, .topbar .btn-secondary { white-space: nowrap; padding: 8px 12px; font-size: 13px; }
            .main-content .px-8 { padding-left: 16px; padding-right: 16px; }
            /* Wide tables scroll sideways instead of squashing or being cut off. */
            .main-content .card.overflow-hidden { overflow-x: auto; }
            .main-content .data-table { min-width: 640px; }
        }
    </style>
</head>
<body>

@auth('merchants')
<div class="flex">

    {{-- ===================== SIDEBAR ===================== --}}
    <div class="nav-overlay" onclick="document.body.classList.remove('nav-open')"></div>
    <aside class="sidebar" id="sidebar">

        {{-- Logo --}}
        <div class="px-6 py-5">
            <img src="/images/edfundo-logo-white.png" alt="Edfundo Pay" class="h-8 w-auto">
        </div>
        <div class="sidebar-logo-bar"></div>

        {{-- Navigation --}}
        <nav class="flex-1 pt-4 pb-2 overflow-y-auto">

            <div class="nav-section-label">Main</div>

            <a href="{{ route('merchant.dashboard') }}"
               class="nav-link {{ request()->routeIs('merchant.dashboard') ? 'active' : '' }}">
                <i class="fas fa-chart-pie"></i>
                <span>Dashboard</span>
            </a>

            <a href="{{ route('merchant.invoices.index') }}"
               class="nav-link {{ request()->routeIs('merchant.invoices*') ? 'active' : '' }}">
                <i class="fas fa-link"></i>
                <span>Payment Links</span>
            </a>

            <a href="{{ route('merchant.payments.index') }}"
               class="nav-link {{ request()->routeIs('merchant.payments*') ? 'active' : '' }}">
                <i class="fas fa-credit-card"></i>
                <span>Payments</span>
            </a>

            <div class="nav-section-label">Manage</div>

            <a href="{{ route('merchant.consumers.index') }}"
               class="nav-link {{ request()->routeIs('merchant.consumers*') ? 'active' : '' }}">
                <i class="fas fa-users"></i>
                <span>Customers</span>
            </a>

            <a href="{{ route('merchant.products.index') }}"
               class="nav-link {{ request()->routeIs('merchant.products*') ? 'active' : '' }}">
                <i class="fas fa-tag"></i>
                <span>Products</span>
            </a>

            <div class="nav-section-label">Account</div>

            <a href="{{ ($teamRole ?? 'owner') === 'owner' ? route('merchant.settings.profile') : route('merchant.settings.password') }}"
               class="nav-link {{ request()->routeIs('merchant.settings*', 'merchant.team*') ? 'active' : '' }}">
                <i class="fas fa-cog"></i>
                <span>Settings</span>
            </a>

            @if(($teamRole ?? 'owner') === 'owner')
            <a href="{{ route('merchant.billing.index') }}"
               class="nav-link {{ request()->routeIs('merchant.billing*') ? 'active' : '' }}">
                <i class="fas fa-file-invoice-dollar"></i>
                <span>Billing</span>
            </a>
            @endif

        </nav>

        {{-- User info + Logout --}}
        <div class="border-t border-white/10 pt-3">
            <div class="px-8 pb-2">
                <p class="text-white/40 text-xs font-medium">Signed in as</p>
                <p class="text-white/80 text-sm font-semibold truncate">{{ ($teamMember ?? null)?->name ?? auth('merchants')->user()->name }}</p>
                @if(($teamMember ?? null))
                <p class="text-white/40 text-xs truncate">{{ $teamMember->roleLabel() }} · {{ auth('merchants')->user()->merchant_trading_name ?: auth('merchants')->user()->name }}</p>
                @endif
            </div>
            @if(($teamRole ?? 'owner') === 'owner')
            <a href="{{ route('merchant.referrals.index') }}"
               class="nav-link {{ request()->routeIs('merchant.referrals*') ? 'active' : '' }}">
                <i class="fas fa-gift"></i>
                <span>Referrals</span>
            </a>
            @endif
            <form method="POST" action="{{ route('merchant.logout') }}">
                @csrf
                <button type="submit" class="sidebar-logout">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Sign out</span>
                </button>
            </form>
        </div>

    </aside>

    {{-- ===================== MAIN CONTENT ===================== --}}
    <div class="main-content flex-1">

        {{-- Top bar --}}
        <div class="topbar">
            <div>
                <button type="button" class="nav-toggle" aria-label="Open menu" onclick="document.body.classList.add('nav-open')"><i class="fas fa-bars"></i></button>
                <div>
                <h1 class="text-base font-700 text-gray-800 font-bold">@yield('page-title', 'Dashboard')</h1>
                <p class="text-xs text-gray-400 mt-0.5">@yield('page-subtitle', 'Welcome back')</p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                @if(($teamRole ?? 'owner') !== 'viewer')
                    @yield('topbar-actions')
                @endif
            </div>
        </div>

        {{-- Flash messages --}}
        <div class="px-8 pt-6">
            @include('merchant._onboarding-banner')
            @if(($teamRole ?? 'owner') === 'viewer')
                <div class="mb-5 flex items-center gap-3 rounded-lg px-4 py-3 text-sm" style="background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe;">
                    <i class="fas fa-eye"></i> You have view-only access. You can look around but not create or change anything.
                </div>
            @endif
            @if(session('success'))
                <div class="alert-success mb-5 flex items-center gap-3">
                    <i class="fas fa-check-circle text-green-500"></i>
                    {{ session('success') }}
                </div>
            @endif
            @if(session('error'))
                <div class="alert-error mb-5 flex items-center gap-3">
                    <i class="fas fa-exclamation-circle text-red-500"></i>
                    {{ session('error') }}
                </div>
            @endif
        </div>

        {{-- Page content --}}
        <div class="px-8 pb-10">
            @yield('content')
        </div>

    </div>

</div>
@else
    {{-- Not authenticated — just render content (login page etc.) --}}
    @yield('content')
@endauth

<script>
    // Close the mobile menu after choosing something, or with Escape.
    document.querySelectorAll('.sidebar a').forEach(function (a) {
        a.addEventListener('click', function () { document.body.classList.remove('nav-open'); });
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.body.classList.remove('nav-open'); });
</script>
@stack('scripts')
</body>
</html>
