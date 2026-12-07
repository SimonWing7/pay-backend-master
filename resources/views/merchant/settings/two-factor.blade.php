@extends('merchant.layout')

@section('title', 'Settings — Two-Factor Sign-in')
@section('page-title', 'Settings')
@section('page-subtitle', 'Manage your account and business details')

@section('content')

@include('merchant.settings._tabs')

<div class="max-w-lg space-y-4">
    @error('password')
        <div class="alert-error">{{ $message }}</div>
    @enderror

    @if($person->hasTwoFactorEnabled())
        <div class="card p-6">
            <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-3">Two-factor sign-in is on</h3>
            <p class="text-sm text-gray-600">Set up {{ $person->two_factor_confirmed_at->timezone('Asia/Dubai')->format('j M Y') }} for {{ $person->email }}. You have {{ $codesLeft }} unused recovery {{ \Illuminate\Support\Str::plural('code', $codesLeft) }}.</p>
        </div>

        <form method="POST" action="{{ route('merchant.settings.two-factor.codes') }}" class="card p-6">
            @csrf
            <h3 class="text-sm font-semibold text-gray-700 mb-1">New recovery codes</h3>
            <p class="text-xs text-gray-500 mb-3">Your old codes stop working.</p>
            <input type="password" name="password" required placeholder="Your password" class="form-input mb-3">
            <button type="submit" class="btn-secondary">Generate new codes</button>
        </form>

        <form method="POST" action="{{ route('merchant.settings.two-factor.change') }}" class="card p-6">
            @csrf
            <h3 class="text-sm font-semibold text-gray-700 mb-1">Moving to a new phone</h3>
            <p class="text-xs text-gray-500 mb-3">Removes your current authenticator, then shows a new QR code to scan.</p>
            <input type="password" name="password" required placeholder="Your password" class="form-input mb-3">
            <button type="submit" class="btn-secondary">Set up a new phone</button>
        </form>
    @else
        <div class="card p-6"><p class="text-sm text-gray-600">Two-factor sign-in is not set up on this login.</p></div>
    @endif
</div>

@endsection
